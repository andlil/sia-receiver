<?php
declare(strict_types=1);

// Self-contained test suite: php tests/run.php
$db = sys_get_temp_dir() . '/sia-test-' . getmypid() . '.sqlite';
putenv('SIA_DB=' . $db);
require dirname(__DIR__) . '/lib/bootstrap.php';
register_shutdown_function(static function () use ($db) {
    foreach ([$db, "$db-wal", "$db-shm"] as $f) {
        @unlink($f);
    }
});

$fails = 0;
$count = 0;
function check(string $name, bool $ok, string $info = ''): void
{
    global $fails, $count;
    $count++;
    if (!$ok) {
        $fails++;
    }
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok || $info === '' ? '' : " -- $info") . "\n";
}

echo "Protocol\n";
check('CRC-16/ARC check value', Sia::crc16('123456789') === 0xBB3D);

$frame = Sia::frame('"SIA-DCS"0001R0L0#1234[#1234|Nri1/BA05]');
check('frame starts with LF and ends with CR', $frame[0] === "\n" && substr($frame, -1) === "\r");
$h = Sia::parseFrame($frame);
check('parse header', $h['type'] === 'SIA-DCS' && $h['seq'] === '0001' && $h['account'] === '1234' && !$h['encrypted']);

$bad = substr_replace($frame, '0000', 1, 4);
try { Sia::parseFrame($bad); check('CRC error detected', false); } catch (SiaException $e) { check('CRC error detected', $e->reply === 'NAK'); }

$c = Sia::parseContent('#1234|Nri1/BA05][X018E04.12][Y59N19.55]_12:30:00,11-28-2026');
check('content: data and account', $c['data'] === 'Nri1/BA05' && $c['data_account'] === '1234');
check('content: extended data', count($c['ext']) === 2 && $c['ext'][0]['id'] === 'X');
check('content: timestamp', $c['timestamp'] === gmmktime(12, 30, 0, 11, 28, 2026));

$ev = Sia::parseSiaEvents('Nri1/BA05/BA06');
check('SIA: two events, area carried over', count($ev) === 2 && $ev[1]['code'] === 'BA' && $ev[1]['address'] === 6 && $ev[1]['area'] === 1);
$ev = Sia::parseSiaEvents('Nid12ri2OP');
check('SIA: modifiers without slashes', count($ev) === 1 && $ev[0]['code'] === 'OP' && $ev[0]['user'] === 12 && $ev[0]['area'] === 2);
$ev = Sia::parseSiaEvents('NRP');
check('SIA: code without address', count($ev) === 1 && $ev[0]['code'] === 'RP' && $ev[0]['address'] === null);
$ev = Sia::parseSiaEvents('NBA01^Kitchen window^');
check('SIA: text block', $ev[0]['text'] === 'Kitchen window' && $ev[0]['address'] === 1);

foreach (['hex' => '00112233445566778899AABBCCDDEEFF', 'ascii' => 'abcdefghijklmnopqrstuvwxyz012345'] as $fmt => $k) {
    $key = Sia::keyBytes($fmt, $k);
    $enc = Sia::encrypt('|#1234|Nri1/BA05]_12:00:00,01-01-2026', $key);
    check("AES-" . strlen($key) * 8 . " round trip ($fmt)", Sia::decrypt($enc, $key) === '#1234|Nri1/BA05]_12:00:00,01-01-2026');
}
try { Sia::keyBytes('hex', 'ABC'); check('invalid key rejected', false); } catch (InvalidArgumentException) { check('invalid key rejected', true); }

echo "Receiver\n";
$hexKey = '000102030405060708090A0B0C0D0E0F';
$tx = Db::insert('transmitters', ['name' => 'Home', 'account' => '1234', 'key_format' => 'hex', 'enc_key' => $hexKey, 'created_at' => time()]);
Db::insert('sections', ['transmitter_id' => $tx, 'kind' => 'zone', 'number' => 5, 'name' => 'Hallway']);
Db::insert('sections', ['transmitter_id' => $tx, 'kind' => 'area', 'number' => 1, 'name' => 'House']);
$rule = Db::insert('rules', ['name' => 'Burglary', 'transmitter_id' => $tx, 'codes' => 'BA', 'action_type' => 'pushover', 'params' => '{"priority":2}', 'created_at' => time()]);
Db::insert('rules', ['name' => 'All but tests', 'codes' => '*,!RP,!E602', 'zones' => '1-10', 'action_type' => 'email', 'params' => '{"to":"a@example.com"}', 'created_at' => time()]);

$r = new Receiver();
$key = Sia::keyBytes('hex', $hexKey);

$resp = $r->handle(Sia::buildMessage('SIA-DCS', 1, '1234', 'Nri1/BA05', $key), '10.0.0.2', 'tcp');
$h = Sia::parseFrame($resp);
check('encrypted message -> encrypted ACK', $h['type'] === 'ACK' && $h['encrypted'] && $h['seq'] === '0001');
check('ACK decrypts with timestamp', (bool) preg_match('/^\]_\d\d:\d\d:\d\d,\d\d-\d\d-\d{4}$/', Sia::decrypt($h['payload'], $key)));
$e = Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1');
check('event stored', $e['code'] === 'BA' && (int) $e['address'] === 5 && (int) $e['area'] === 1 && $e['encrypted'] == 1);
check('location uses section names', Events::location($e)['location'] === 'Area 1 (House), Zone 5 (Hallway)');
check('two rules matched', (int) Db::val('SELECT COUNT(*) FROM notifications WHERE event_id = ?', [$e['id']]) === 2);
$n = Db::one('SELECT * FROM notifications WHERE event_id = ? AND action_type = ?', [$e['id'], 'pushover']);
check('notification rendered', $n['title'] === 'Home: Burglary alarm' && str_contains($n['body'], 'Zone 5 (Hallway)'), $n['title'] . ' / ' . $n['body']);

$before = (int) Db::val('SELECT COUNT(*) FROM events');
$resp = $r->handle(Sia::buildMessage('SIA-DCS', 1, '1234', 'Nri1/BA05', $key), '10.0.0.2', 'tcp');
check('retransmission ACKed but not stored twice', Sia::parseFrame($resp)['type'] === 'ACK' && (int) Db::val('SELECT COUNT(*) FROM events') === $before);

$resp = $r->handle(Sia::buildMessage('ADM-CID', 2, '1234', '1130 01 005', $key), '10.0.0.2', 'udp');
$e = Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1');
check('Contact ID not supported -> DUH', Sia::parseFrame($resp)['type'] === 'DUH' && $e['category'] === 'error' && str_contains($e['error'], 'ADM-CID'));
check('codes table has no Contact ID', !defined('Codes::CID') && !method_exists('Codes', 'cid') && !method_exists('Sia', 'parseCid'));

$r->handle(Sia::buildMessage('SIA-DCS', 3, '1234', 'NRP', $key), '10.0.0.2', 'tcp');
$e = Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1');
check('exclusion pattern !RP', $e['code'] === 'RP' && (int) Db::val('SELECT COUNT(*) FROM notifications WHERE event_id = ?', [$e['id']]) === 0);

$resp = $r->handle(Sia::buildMessage('SIA-DCS', 4, '1234', 'Nri1/BA05', $key, [], time() - 300), '10.0.0.2', 'tcp');
check('old timestamp -> NAK', Sia::parseFrame($resp)['type'] === 'NAK');

$resp = $r->handle(Sia::buildMessage('SIA-DCS', 5, '1234', 'Nri1/BA05', Sia::keyBytes('hex', str_repeat('F', 32))), '10.0.0.2', 'tcp');
check('wrong key -> DUH', Sia::parseFrame($resp)['type'] === 'DUH');

$resp = $r->handle(Sia::buildMessage('SIA-DCS', 6, '9999', 'Nri1/BA05'), '10.0.0.3', 'tcp');
check('unknown account -> DUH', Sia::parseFrame($resp)['type'] === 'DUH');
check('rejected message logged as error', Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1')['category'] === 'error');

Settings::set('allow_unknown', '1');
$resp = $r->handle(Sia::buildMessage('SIA-DCS', 7, '9999', 'Nri1/FA02'), '10.0.0.3', 'tcp');
check('unknown account accepted when allowed', Sia::parseFrame($resp)['type'] === 'ACK');
Settings::set('allow_unknown', '0');

$resp = $r->handle(Sia::buildMessage('NULL', 8, '1234', '', $key), '10.0.0.2', 'tcp');
check('encrypted NULL -> *ACK', ($h = Sia::parseFrame($resp))['type'] === 'ACK' && $h['encrypted']);

Db::q('UPDATE transmitters SET require_encryption = 1 WHERE id = ?', [$tx]);
$resp = $r->handle(Sia::buildMessage('SIA-DCS', 9, '1234', 'Nri1/BA05'), '10.0.0.2', 'tcp');
check('plain message rejected when encryption required', Sia::parseFrame($resp)['type'] === 'DUH');

$resp = $r->handle("garbage", '10.0.0.2', 'tcp');
check('garbage -> NAK', Sia::parseFrame($resp)['type'] === 'NAK');

echo "Supervision\n";
Db::q("UPDATE transmitters SET supervision_seconds = 60, last_seen = ?, supervision_state = 'lost' WHERE id = ?", [time() - 120, $tx]);
$r->handle(Sia::buildMessage('NULL', 10, '1234', '', $key), '10.0.0.2', 'tcp');
check('supervision restored event', Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1')['code'] === 'SUPV_OK');
check('number list', Rules::numberList('1, 3-5,9') === [1, 3, 4, 5, 9]);

echo "Profiles and custom codes\n";
check('generic table knows NL', Codes::sia('NL')['description'] === 'Armed night/perimeter');
$ajax = Db::insert('transmitters', ['name' => 'Ajax', 'account' => 'A1A5', 'profile' => 'ajax', 'created_at' => time()]);
$r->handle(Sia::buildMessage('SIA-DCS', 20, 'A1A5', 'Nri1/id3/NL'), '10.0.0.9', 'tcp');
$e = Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1');
check('Ajax night mode', $e['code'] === 'NL' && $e['description'] === 'Night mode on' && $e['category'] === 'openclose' && (int) $e['user_no'] === 3);
$axTx = Db::one('SELECT * FROM transmitters WHERE id = ?', [$ajax]);
check('Ajax code list loaded', count(Codes::profiles()['ajax']['sia']) > 100 && str_contains(Codes::profiles()['ajax']['source'], 'Malevich'));
check('Ajax tamper is trouble (per Ajax list)', Codes::sia('TA', $axTx)['category'] === 'trouble' && Codes::sia('TA')['category'] === 'alarm');
check('Ajax-only code XL', Codes::sia('XL', $axTx)['description'] === 'Device connection lost');
check('Ajax list has short texts only', Codes::sia('BA', $axTx)['description'] === 'Intrusion alarm' && Codes::sia('TA', $axTx)['description'] === 'Tamper');
check('Ajax list entries have three fields', array_filter(Codes::profiles()['ajax']['sia'], static fn($e) => count($e) !== 3) === [] && !isset(Codes::profiles()['ajax']['cid']));
check('Ajax camera code', Codes::sia('VH', $axTx)['description'] === 'Camera: human detected');
Db::q('UPDATE transmitters SET code_overrides = ? WHERE id = ?', ["# own codes\nNL | Night mode ON | openclose | area\nXL | Device lost | trouble", $ajax]);
$r->handle(Sia::buildMessage('SIA-DCS', 22, 'A1A5', 'Nri1/NL/XL07'), '10.0.0.9', 'tcp');
$rows = Db::all('SELECT * FROM events ORDER BY id DESC LIMIT 2');
check('override beats profile', $rows[1]['description'] === 'Night mode ON' && $rows[1]['addr_type'] === 'area');
check('override adds new code', $rows[0]['code'] === 'XL' && $rows[0]['category'] === 'trouble' && (int) $rows[0]['address'] === 7);
$p = Codes::parseOverrides("BAD | x\nNL\nZZ | Text | nonsense\nAB | Ok\nE130 | Own | alarm");
check('override errors reported (Contact ID rejected)', count($p['errors']) === 4 && isset($p['codes']['AB']), implode(' / ', $p['errors']));
check('night mode preset matches', Rules::matches(['codes' => Codes::PRESETS['Night mode'], 'areas' => '', 'zones' => ''], ['protocol' => 'SIA-DCS', 'code' => 'NP', 'category' => 'openclose', 'area' => 1, 'address' => null]));

echo "Choosing code list\n";
$std = Db::insert('transmitters', ['name' => 'Std', 'account' => 'B0B0', 'profile' => 'generic', 'created_at' => time()]);
$r->handle(Sia::buildMessage('SIA-DCS', 30, 'B0B0', 'Nri1/TA03'), '10.0.0.7', 'tcp');
$r->handle(Sia::buildMessage('SIA-DCS', 31, 'A1A5', 'Nri1/TA03'), '10.0.0.9', 'tcp');
$rows = Db::all("SELECT * FROM events WHERE code = 'TA' ORDER BY id DESC LIMIT 2");
check('same code, list per transmitter', $rows[1]['category'] === 'alarm' && $rows[0]['category'] === 'trouble');
Settings::set('allow_unknown', '1');
$r->handle(Sia::buildMessage('SIA-DCS', 32, 'C0C0', 'Nri1/XL04'), '10.0.0.8', 'tcp');
check('unknown account uses standard list by default', Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1')['description'] === 'Unknown SIA code XL');
Settings::set('default_profile', 'ajax');
$r->handle(Sia::buildMessage('SIA-DCS', 33, 'C0C0', 'Nri1/XL05'), '10.0.0.8', 'tcp');
check('unknown account uses default code list', Db::one('SELECT * FROM events ORDER BY id DESC LIMIT 1')['description'] === 'Device connection lost');
Settings::set('default_profile', 'nonexistent');
check('invalid default falls back to standard', Codes::defaultProfile() === 'generic');
check('profile label includes source', Codes::profileLabel('ajax') === 'Ajax Hub (OS Malevich 2.43)' && Codes::profileLabel('generic') === 'Standard SIA');
Settings::set('allow_unknown', '0');

echo "Log filtering\n";
$rpTx = Db::insert('transmitters', ['name' => 'Pinger', 'account' => 'D0D0', 'created_at' => time()]);
foreach ([1000, 1060, 1120, 1185, 1240] as $i => $t) {
    Events::store(['received_at' => $t, 'transmitter_id' => $rpTx, 'protocol' => 'SIA-DCS', 'code' => 'RP', 'category' => 'test']);
}
check('observed periodic test interval', Events::observedTestInterval($rpTx) === 60);
check('no interval without tests', Events::observedTestInterval($std) === null);
$visible = (int) Db::val('SELECT COUNT(*) FROM events e WHERE transmitter_id = ? AND ' . Events::notKeepaliveSql(), [$rpTx]);
check('periodic tests hidden by default filter', $visible === 0);

echo "Positions and map links\n";
$cases = [
    ['N59.3293', true, 59.3293], ['59.3293N', true, 59.3293], ['S33.8688', true, -33.8688], ['-33.8688', true, -33.8688],
    ['E018.0686', false, 18.0686], ['W0.1276', false, -0.1276], ['18.0686', false, 18.0686],
    ['N59 19.758', true, 59.3293], ['N59.19.45', true, 59.329167], ['5919.758', true, 59.3293], ['01804.116', false, 18.0686],
    ['N59°19.758\'', true, 59.3293],
    ['59N19.7580000', true, 59.3293], ['018E04.1160000', false, 18.0686], ['33S52.1280', true, -33.8688], ['000W07.6560', false, -0.1276],
];
$bad = 0;
foreach ($cases as [$in, $isLat, $want]) {
    $got = Events::parseCoordinate($in, $isLat);
    if ($got === null || abs($got - $want) > 0.0001) {
        $bad++;
        echo "    $in -> " . var_export($got, true) . " (expected $want)\n";
    }
}
check('coordinate formats', $bad === 0);
check('invalid coordinates rejected', Events::parseCoordinate('N95.0', true) === null && Events::parseCoordinate('E59.1', true) === null
    && Events::parseCoordinate('abc', false) === null && Events::parseCoordinate('N59.1', false) === null
    && Events::parseCoordinate('59N75.0', true) === null && Events::parseCoordinate('018E04.1', true) === null
    && Events::parseCoordinate('N59 61.0', true) === null && Events::parseCoordinate('5975.0', true) === null);
$r->handle(Sia::buildMessage('SIA-DCS', 41, '1234', 'Nri1/PA05', $key, ['X' => '018E04.1160000', 'Y' => '59N19.7580000']), '10.0.0.2', 'tcp');
$pa = Events::get((int) Db::val("SELECT MAX(id) FROM events WHERE code = 'PA'"));
check('Ajax-style position gives map link', (Events::position($pa)['url'] ?? '') === 'https://www.google.com/maps/search/?api=1&query=59.329300,18.068600');
$r->handle(Sia::buildMessage('SIA-DCS', 40, '1234', 'Nri1/BA05', $key, ['X' => 'E018.0686', 'Y' => 'N59.3293']), '10.0.0.2', 'tcp');
$e = Events::get((int) Db::val("SELECT MAX(id) FROM events WHERE code = 'BA'"));
$pos = Events::position($e);
check('position from extended data', $pos !== null && abs($pos['lat'] - 59.3293) < 1e-6 && abs($pos['lon'] - 18.0686) < 1e-6);
check('Google Maps link', $pos['url'] === 'https://www.google.com/maps/search/?api=1&query=59.329300,18.068600', $pos['url'] ?? '');
check('map link in notification text', str_contains((string) Db::val('SELECT body FROM notifications WHERE event_id = ? LIMIT 1', [$e['id']]), $pos['url']));
check('no position without X and Y', Events::position(['extended' => '[{"id":"X","value":"E018.0686"}]']) === null && Events::position(['extended' => '[]']) === null);
check('no map line without position', !str_contains(Rules::render(Rules::DEFAULT_BODY, Rules::vars(Events::get($eid = (int) Db::val("SELECT MIN(id) FROM events WHERE code = 'BA'")))), 'google'));

echo "Database\n";
check('baseline schema version 1', (int) Db::val('PRAGMA user_version') === 1);
$expected = [
    'settings'      => ['key', 'value'],
    'transmitters'  => ['id', 'name', 'account', 'enabled', 'profile', 'key_format', 'enc_key', 'require_encryption',
                        'supervision_seconds', 'supervision_state', 'last_seen', 'last_ip', 'last_seq', 'last_hash',
                        'code_overrides', 'notes', 'created_at'],
    'sections'      => ['id', 'transmitter_id', 'kind', 'number', 'name'],
    'rules'         => ['id', 'name', 'transmitter_id', 'enabled', 'codes', 'areas', 'zones', 'action_type', 'params',
                        'title_tpl', 'body_tpl', 'created_at'],
    'events'        => ['id', 'received_at', 'transmitter_id', 'account', 'protocol', 'encrypted', 'seq', 'receiver_no',
                        'line_no', 'code', 'area', 'address', 'addr_type', 'user_no', 'text', 'description', 'category',
                        'extended', 'event_time', 'raw', 'remote_ip', 'transport', 'response', 'error'],
    'notifications' => ['id', 'event_id', 'rule_id', 'rule_name', 'action_type', 'params', 'title', 'body', 'status',
                        'attempts', 'next_try_at', 'response', 'created_at', 'sent_at'],
];
$tables = array_column(Db::all("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"), 'name');
$want = array_keys($expected);
sort($want);
check('exactly the baseline tables', $tables === $want, implode(',', $tables));
$diff = [];
foreach ($expected as $table => $cols) {
    $have = array_column(Db::all("PRAGMA table_info($table)"), 'name');
    if ($have !== $cols) {
        $diff[] = "$table: " . implode(',', $have);
    }
}
check('baseline columns', $diff === [], implode(' | ', $diff));
$indexes = array_column(Db::all("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
check('baseline indexes', $indexes === ['events_received', 'events_tx', 'notif_event', 'notif_status'], implode(',', $indexes));
check('foreign keys consistent', Db::all('PRAGMA foreign_key_check') === []);
$before = (int) Db::val('SELECT COUNT(*) FROM events');
Db::reset();
check('reopening keeps the data', (int) Db::val('PRAGMA user_version') === 1 && (int) Db::val('SELECT COUNT(*) FROM events') === $before);
check('no acknowledge or login code left', !method_exists('Events', 'acknowledge') && !method_exists('Web', 'requireLogin') && !method_exists('Rules', 'ackUrl'));

echo "\n$count tests, $fails failed\n";
exit($fails > 0 ? 1 : 0);
