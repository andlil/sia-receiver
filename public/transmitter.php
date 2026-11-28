<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

const KINDS = ['area' => 'Areas (partitions)', 'zone' => 'Zones (sections)', 'user' => 'Users'];

$id = (int) ($_GET['id'] ?? 0);
$t = $id > 0 ? Db::one('SELECT * FROM transmitters WHERE id = ?', [$id]) : null;
if ($id > 0 && $t === null) {
    http_response_code(404);
    exit('Transmitter not found');
}
$t ??= [
    'id' => 0, 'name' => '', 'account' => strtoupper((string) ($_GET['account'] ?? '')), 'enabled' => 1,
    'key_format' => 'none', 'enc_key' => '', 'require_encryption' => 0, 'supervision_seconds' => 0, 'notes' => '',
    'profile' => Codes::defaultProfile(), 'code_overrides' => '',
];
$sections = [];
foreach (Db::all('SELECT * FROM sections WHERE transmitter_id = ? ORDER BY number', [$id]) as $s) {
    $sections[$s['kind']][] = $s;
}
$errors = [];

if (Web::isPost()) {
    Web::checkCsrf();
    if (isset($_POST['delete']) && $id > 0) {
        Db::q('DELETE FROM transmitters WHERE id = ?', [$id]);
        Web::flash('Transmitter "' . $t['name'] . '" deleted.');
        Web::redirect('transmitters.php');
    }
    $in = [
        'name'                => trim((string) $_POST['name']),
        'account'             => strtoupper(trim((string) $_POST['account'])),
        'enabled'             => isset($_POST['enabled']) ? 1 : 0,
        'key_format'          => in_array($_POST['key_format'] ?? '', ['none', 'hex', 'ascii'], true) ? $_POST['key_format'] : 'none',
        'enc_key'             => (string) ($_POST['enc_key'] ?? ''),
        'require_encryption'  => isset($_POST['require_encryption']) ? 1 : 0,
        'supervision_seconds' => max(0, (int) $_POST['supervision_seconds']),
        'notes'               => trim((string) ($_POST['notes'] ?? '')),
        'profile'             => array_key_exists($_POST['profile'] ?? '', Codes::profiles()) ? $_POST['profile'] : 'generic',
        'code_overrides'      => trim(str_replace("\r", '', (string) ($_POST['code_overrides'] ?? ''))),
    ];
    foreach (Codes::parseOverrides($in['code_overrides'])['errors'] as $err) {
        $errors[] = 'Custom codes: ' . $err;
    }
    if ($in['key_format'] === 'hex') {
        $in['enc_key'] = strtoupper(preg_replace('/\s+/', '', $in['enc_key']));
    }
    if ($in['key_format'] === 'none') {
        $in['enc_key'] = '';
        $in['require_encryption'] = 0;
    }
    if ($in['name'] === '') {
        $errors[] = 'Name is required.';
    }
    if (!preg_match('/^[0-9A-F]{3,16}$/', $in['account'])) {
        $errors[] = 'The account number must be 3–16 hexadecimal characters (0-9, A-F).';
    } elseif (Db::val('SELECT id FROM transmitters WHERE account = ? AND id != ?', [$in['account'], $id]) !== null) {
        $errors[] = 'Another transmitter already uses account #' . $in['account'] . '.';
    }
    if ($in['key_format'] !== 'none') {
        try {
            Sia::keyBytes($in['key_format'], $in['enc_key']);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
    // Sections from the editable tables
    $newSections = [];
    foreach (array_keys(KINDS) as $kind) {
        $nums = $_POST['sec'][$kind]['number'] ?? [];
        $names = $_POST['sec'][$kind]['name'] ?? [];
        foreach ($nums as $i => $num) {
            $num = trim((string) $num);
            $name = trim((string) ($names[$i] ?? ''));
            if ($num === '' && $name === '') {
                continue;
            }
            if (!ctype_digit($num)) {
                $errors[] = KINDS[$kind] . ': "' . $num . '" is not a valid number.';
                continue;
            }
            $newSections[$kind][(int) $num] = $name;
        }
    }

    if ($errors === []) {
        $pdo = Db::get();
        $pdo->beginTransaction();
        if ($id > 0) {
            Db::update('transmitters', $id, $in);
        } else {
            $id = Db::insert('transmitters', $in + ['created_at' => time()]);
        }
        Db::q('DELETE FROM sections WHERE transmitter_id = ?', [$id]);
        foreach ($newSections as $kind => $list) {
            ksort($list);
            foreach ($list as $num => $name) {
                if ($name !== '') {
                    Db::insert('sections', ['transmitter_id' => $id, 'kind' => $kind, 'number' => $num, 'name' => $name]);
                }
            }
        }
        $pdo->commit();
        Web::flash('Transmitter saved.');
        Web::redirect('transmitter.php?id=' . $id);
    }
    $t = $in + ['id' => $id];
    $sections = [];
    foreach ($newSections as $kind => $list) {
        foreach ($list as $num => $name) {
            $sections[$kind][] = ['number' => $num, 'name' => $name];
        }
    }
}

Web::header($t['id'] ? $t['name'] : 'New transmitter', 'transmitters.php');
?>
<div class="toolbar"><h1><?= $t['id'] ? Web::h($t['name']) : 'New transmitter' ?></h1><a href="transmitters.php">← All transmitters</a></div>
<?php foreach ($errors as $err): ?><div class="flash error"><?= Web::h($err) ?></div><?php endforeach; ?>

<form method="post" class="card" autocomplete="off">
    <?= Web::csrfField() ?>
    <div class="cols">
        <label>Name <input name="name" required value="<?= Web::h($t['name']) ?>" placeholder="e.g. Summer house"></label>
        <label>Account number <input name="account" required pattern="[0-9A-Fa-f]{3,16}" value="<?= Web::h($t['account']) ?>" placeholder="e.g. 1234">
            <small>The account (#acct) the transmitter reports with, 3–16 hex characters.</small></label>
    </div>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= $t['enabled'] ? ' checked' : '' ?>> Enabled (messages from disabled transmitters are rejected with DUH)</label>
    <label>Code list
        <select name="profile">
            <?php foreach (array_keys(Codes::profiles()) as $k): ?><option value="<?= $k ?>"<?= $t['profile'] === $k ? ' selected' : '' ?>><?= Web::h(Codes::profileLabel($k)) ?></option><?php endforeach; ?>
        </select>
        <small>Which event code list to interpret this transmitter's messages with. Choose Ajax Hub for Ajax hubs and Standard SIA for other panels.</small></label>

    <fieldset><legend>Encryption (AES)</legend>
        <div class="cols">
            <label>Key format
                <select name="key_format" id="key_format">
                    <option value="none"<?= $t['key_format'] === 'none' ? ' selected' : '' ?>>No encryption</option>
                    <option value="hex"<?= $t['key_format'] === 'hex' ? ' selected' : '' ?>>HEX (32/48/64 characters)</option>
                    <option value="ascii"<?= $t['key_format'] === 'ascii' ? ' selected' : '' ?>>ASCII (16/24/32 characters)</option>
                </select></label>
            <label>Key
                <span class="keyrow"><input name="enc_key" id="enc_key" type="password" value="<?= Web::h($t['enc_key']) ?>" spellcheck="false" class="mono">
                <button type="button" id="key_toggle" title="Show/hide">👁</button></span>
                <small id="key_info"></small></label>
        </div>
        <div class="keygen" id="keygen">
            Generate random key:
            <button type="button" data-gen="hex" data-bits="128">HEX AES-128</button>
            <button type="button" data-gen="hex" data-bits="192">HEX AES-192</button>
            <button type="button" data-gen="hex" data-bits="256">HEX AES-256</button>
            <button type="button" data-gen="ascii" data-bits="128">ASCII AES-128</button>
            <button type="button" data-gen="ascii" data-bits="256">ASCII AES-256</button>
        </div>
        <label class="check"><input type="checkbox" name="require_encryption" value="1"<?= $t['require_encryption'] ? ' checked' : '' ?>> Reject unencrypted messages from this transmitter</label>
    </fieldset>

    <fieldset><legend>Supervision</legend>
        <?php $observed = $t['id'] ? Events::observedTestInterval((int) $t['id']) : null; ?>
        <label>Expected time between periodic tests (seconds)
            <input type="number" name="supervision_seconds" min="0" step="1" value="<?= (int) $t['supervision_seconds'] ?>">
            <small>Periodic tests (<code>RP</code>) are hidden in the log. If nothing at all is received from the transmitter within this time,
                a <em>Periodic test missing</em> event (<code>SUPV_LOST</code>) is shown and can trigger rules. 0 = off.
                Set it somewhat longer than the transmitter's test/ping interval, e.g. 2.5 × the interval.</small>
            <?php if ($observed !== null): ?><small>Observed interval between the latest periodic tests: about <strong><?= $observed ?> s</strong>
                (suggested setting: <?= (int) ceil($observed * 2.5) ?> s).</small><?php endif; ?></label>
    </fieldset>

    <?php foreach (KINDS as $kind => $label): ?>
    <fieldset><legend><?= $label ?></legend>
        <table class="sections" data-kind="<?= $kind ?>">
            <thead><tr><th>Number</th><th>Name</th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_merge($sections[$kind] ?? [], [['number' => '', 'name' => '']]) as $s): ?>
                <tr><td><input name="sec[<?= $kind ?>][number][]" inputmode="numeric" value="<?= Web::h($s['number']) ?>" class="num"></td>
                    <td><input name="sec[<?= $kind ?>][name][]" value="<?= Web::h($s['name']) ?>"></td>
                    <td><button type="button" class="rm" title="Remove">✕</button></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <button type="button" class="add-row" data-kind="<?= $kind ?>">+ Add row</button>
    </fieldset>
    <?php endforeach; ?>

    <fieldset><legend>Event codes</legend>
        <?php foreach (Codes::profiles() as $k => $prof): if ($prof['sia'] === []) { continue; } ?>
        <details class="profile-codes" data-profile="<?= $k ?>"><summary><?= count($prof['sia']) ?> codes in the <?= Web::h(Codes::profileLabel($k)) ?> code list</summary>
            <input type="search" class="code-filter" placeholder="Filter codes…">
            <div class="code-scroll"><table class="compact"><tbody>
            <?php foreach ($prof['sia'] as $code => [$d, $cat, $addr]): ?>
                <tr><td><code><?= Web::h($code) ?></code></td><td><?= Web::h($d) ?></td><td><?= Web::categoryBadge($cat) ?></td><td class="muted"><?= Web::h($addr ?: 'none') ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        </details>
        <?php endforeach; ?>
        <label>Custom codes for this transmitter
            <textarea name="code_overrides" rows="5" class="mono" spellcheck="false" placeholder="# CODE | Description | category | address type
NL | Night mode on | openclose | user
XL | Device lost connection | trouble | zone"><?= Web::h($t['code_overrides']) ?></textarea>
            <small>Override or add codes when the transmitter uses them differently. One SIA code (two letters) per line.
                Categories: <?= Web::h(implode(', ', array_diff(array_keys(Codes::CATEGORIES), ['error']))) ?>. Address type: zone, user, area or none.
                Custom codes take precedence over the code list, which takes precedence over the standard SIA table. Changes apply to new events.</small></label>
    </fieldset>

    <label>Notes <textarea name="notes" rows="3"><?= Web::h($t['notes']) ?></textarea></label>
    <div class="actions">
        <button class="primary">Save</button>
        <?php if ($t['id']): ?>
            <a class="button" href="rules.php?tx=<?= (int) $t['id'] ?>">Rules for this transmitter</a>
            <a class="button" href="rule.php?tx=<?= (int) $t['id'] ?>">+ New rule</a>
            <button name="delete" value="1" class="danger" formnovalidate onclick="return confirm('Delete this transmitter and its sections and rules? Events are kept.')">Delete</button>
        <?php endif; ?>
    </div>
</form>
<?php if ($t['id']):
    $tx = Db::one('SELECT last_seen, last_ip FROM transmitters WHERE id = ?', [$t['id']]); ?>
<p class="muted">Last heard: <?= Web::ago($tx['last_seen'] ? (int) $tx['last_seen'] : null) ?><?= $tx['last_ip'] ? ' from ' . Web::h($tx['last_ip']) : '' ?>.</p>
<?php endif; ?>
<?php Web::footer();
