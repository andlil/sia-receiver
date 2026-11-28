<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

$id = (int) ($_GET['id'] ?? 0);
$r = $id > 0 ? Db::one('SELECT * FROM rules WHERE id = ?', [$id]) : null;
if ($id > 0 && $r === null) {
    http_response_code(404);
    exit('Rule not found');
}
$r ??= [
    'id' => 0, 'name' => '', 'transmitter_id' => isset($_GET['tx']) ? (int) $_GET['tx'] : null, 'enabled' => 1,
    'codes' => 'BA,FA,PA,HA,TA', 'areas' => '', 'zones' => '', 'action_type' => 'pushover',
    'params' => '{"priority":"1"}', 'title_tpl' => '', 'body_tpl' => '',
];
$p = json_decode($r['params'], true) ?: [];
$errors = [];

const PARAM_FIELDS = [
    'pushover' => ['user', 'device', 'priority', 'sound', 'retry', 'expire', 'token'],
    'email'    => ['to'],
    'ntfy'     => ['server', 'topic', 'priority', 'tags', 'auth_token'],
    'webhook'  => ['url', 'secret'],
];

if (Web::isPost()) {
    Web::checkCsrf();
    if (isset($_POST['delete']) && $id > 0) {
        Db::q('DELETE FROM rules WHERE id = ?', [$id]);
        Web::flash('Rule deleted.');
        Web::redirect('rules.php');
    }
    $type = array_key_exists($_POST['action_type'] ?? '', Rules::ACTIONS) ? $_POST['action_type'] : 'pushover';
    $p = [];
    foreach (PARAM_FIELDS[$type] as $f) {
        $v = trim((string) ($_POST['p'][$type][$f] ?? ''));
        if ($v !== '') {
            $p[$f] = $v;
        }
    }
    $in = [
        'name'           => trim((string) $_POST['name']),
        'transmitter_id' => ($_POST['transmitter_id'] ?? '') !== '' ? (int) $_POST['transmitter_id'] : null,
        'enabled'        => isset($_POST['enabled']) ? 1 : 0,
        'codes'          => strtoupper(trim(preg_replace('/[\s;]+/', ',', (string) $_POST['codes']), ', ')),
        'areas'          => trim((string) $_POST['areas']),
        'zones'          => trim((string) $_POST['zones']),
        'action_type'    => $type,
        'params'         => json_encode($p, JSON_UNESCAPED_UNICODE),
        'title_tpl'      => trim((string) $_POST['title_tpl']),
        'body_tpl'       => trim(str_replace("\r", '', (string) $_POST['body_tpl'])),
    ];
    if ($in['name'] === '') {
        $errors[] = 'Name is required.';
    }
    if ($in['codes'] === '') {
        $in['codes'] = '*';
    }
    foreach (['areas', 'zones'] as $f) {
        if ($in[$f] !== '' && !preg_match('/^[\d\s,\-]+$/', $in[$f])) {
            $errors[] = ucfirst($f) . ' must be numbers and ranges, e.g. 1,3,5-8.';
        }
    }
    $need = ['email' => 'to', 'ntfy' => 'topic', 'webhook' => 'url'][$type] ?? null;
    if ($need !== null && empty($p[$need])) {
        $errors[] = 'Field "' . $need . '" is required for ' . Rules::ACTIONS[$type] . '.';
    }
    if ($type === 'pushover' && empty($p['user']) && Settings::get('pushover_user') === '') {
        $errors[] = 'Enter a Pushover user/group key here or a default one under Settings.';
    }
    if ($type === 'pushover' && empty($p['token']) && Settings::get('pushover_token') === '') {
        $errors[] = 'No Pushover application token is set under Settings.';
    }
    if ($errors === []) {
        if ($id > 0) {
            Db::update('rules', $id, $in);
        } else {
            $id = Db::insert('rules', $in + ['created_at' => time()]);
        }
        if (isset($_POST['test'])) {
            $tx = $in['transmitter_id'] !== null ? Db::one('SELECT * FROM transmitters WHERE id = ?', [$in['transmitter_id']]) : null;
            $c = Codes::internal('TEST');
            $eid = Events::store([
                'transmitter_id' => $tx['id'] ?? null, 'account' => $tx['account'] ?? '', 'protocol' => 'INTERNAL',
                'code' => 'TEST', 'description' => $c['description'], 'category' => 'test',
                'text' => 'Sent from rule "' . $in['name'] . '"',
            ]);
            Rules::dispatch($eid, $id);
            $n = Db::one('SELECT * FROM notifications WHERE event_id = ? ORDER BY id DESC LIMIT 1', [$eid]);
            $ok = Notifier::process($n);
            $n = Db::one('SELECT * FROM notifications WHERE id = ?', [$n['id']]);
            Web::flash(($ok ? 'Test sent: ' : 'Test failed: ') . $n['response'], $ok ? 'ok' : 'error');
            if (!$ok) {
                Db::q("UPDATE notifications SET status = 'failed' WHERE id = ?", [$n['id']]);
            }
        } else {
            Web::flash('Rule saved.');
        }
        Web::redirect('rule.php?id=' . $id);
    }
    $r = $in + ['id' => $id];
}

$transmitters = Db::all('SELECT id, name, account FROM transmitters ORDER BY name');
$pv = static fn(string $type, string $f, string $def = '') => Web::h($r['action_type'] === $type ? ($p[$f] ?? $def) : $def);

Web::header($r['id'] ? 'Rule: ' . $r['name'] : 'New rule', 'rules.php');
?>
<div class="toolbar"><h1><?= $r['id'] ? 'Rule: ' . Web::h($r['name']) : 'New rule' ?></h1><a href="rules.php">← All rules</a></div>
<?php foreach ($errors as $err): ?><div class="flash error"><?= Web::h($err) ?></div><?php endforeach; ?>

<form method="post" class="card" autocomplete="off">
    <?= Web::csrfField() ?>
    <div class="cols">
        <label>Name <input name="name" required value="<?= Web::h($r['name']) ?>" placeholder="e.g. Burglary to phone"></label>
        <label>Transmitter
            <select name="transmitter_id">
                <option value="">All transmitters</option>
                <?php foreach ($transmitters as $t): ?><option value="<?= $t['id'] ?>"<?= (int) $r['transmitter_id'] === (int) $t['id'] && $r['transmitter_id'] !== null ? ' selected' : '' ?>><?= Web::h($t['name']) ?> (#<?= Web::h($t['account']) ?>)</option><?php endforeach; ?>
            </select></label>
    </div>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= $r['enabled'] ? ' checked' : '' ?>> Enabled</label>

    <fieldset><legend>Which events?</legend>
        <div class="presets" id="presets">
            <?php foreach (Codes::PRESETS as $label => $codes): ?>
                <label class="chip"><input type="checkbox" data-codes="<?= Web::h($codes) ?>"> <?= Web::h($label) ?></label>
            <?php endforeach; ?>
        </div>
        <label>Event codes
            <input name="codes" id="codes" class="mono" value="<?= Web::h($r['codes']) ?>">
            <small>Comma separated SIA codes, e.g. <code>BA,FA</code>. Wildcards <code>*</code> and <code>?</code> work, <code>!</code> excludes: <code>*,!RP</code> = everything except periodic tests.</small></label>
        <div class="cols">
            <label>Only areas <input name="areas" value="<?= Web::h($r['areas']) ?>" placeholder="all"><small>e.g. 1,2 – empty = all</small></label>
            <label>Only zones <input name="zones" value="<?= Web::h($r['zones']) ?>" placeholder="all"><small>e.g. 1-8,12 – empty = all</small></label>
        </div>
        <details><summary>Code reference</summary>
            <div class="coderef">
                <div><h4>SIA</h4><?php foreach (Codes::SIA as $k => [$d]): ?><div><code><?= $k ?></code> <?= Web::h($d) ?></div><?php endforeach; ?></div>
                <?php foreach (Codes::profiles() as $prof): if ($prof['sia'] === []) { continue; } ?>
                <div><h4><?= Web::h($prof['label']) ?></h4><?php foreach ($prof['sia'] as $k => $e): ?><div><code><?= $k ?></code> <?= Web::h($e[0]) ?></div><?php endforeach; ?></div>
                <?php endforeach; ?>
                <div><h4>Internal</h4><?php foreach (Codes::INTERNAL as $k => [$d]): ?><div><code><?= $k ?></code> <?= Web::h($d) ?></div><?php endforeach; ?></div>
            </div>
        </details>
    </fieldset>

    <fieldset><legend>Action</legend>
        <label>Type
            <select name="action_type" id="action_type">
                <?php foreach (Rules::ACTIONS as $k => $v): ?><option value="<?= $k ?>"<?= $r['action_type'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
            </select></label>

        <div class="action-fields" data-type="pushover">
            <div class="cols">
                <label>User or group key <input name="p[pushover][user]" class="mono" value="<?= $pv('pushover', 'user') ?>" placeholder="default from Settings"></label>
                <label>Device(s) <input name="p[pushover][device]" value="<?= $pv('pushover', 'device') ?>" placeholder="all devices"></label>
            </div>
            <div class="cols">
                <label>Priority
                    <select name="p[pushover][priority]" id="po_priority">
                        <?php foreach (Notifier::PUSHOVER_PRIORITIES as $k => $v): ?><option value="<?= $k ?>"<?= (string) ($r['action_type'] === 'pushover' ? ($p['priority'] ?? '0') : '1') === (string) $k ? ' selected' : '' ?>><?= Web::h($v) ?></option><?php endforeach; ?>
                    </select></label>
                <label>Sound <input name="p[pushover][sound]" value="<?= $pv('pushover', 'sound') ?>" placeholder="e.g. siren, persistent"></label>
            </div>
            <div class="cols emergency">
                <label>Repeat every (s) <input type="number" min="30" name="p[pushover][retry]" value="<?= $pv('pushover', 'retry', '60') ?>"></label>
                <label>Stop repeating after (s) <input type="number" min="60" max="10800" name="p[pushover][expire]" value="<?= $pv('pushover', 'expire', '3600') ?>"></label>
            </div>
            <p class="muted small emergency">Emergency priority repeats the alert until someone acknowledges it in the Pushover app, or until the time above has passed.</p>
            <label>Application token (optional) <input name="p[pushover][token]" class="mono" value="<?= $pv('pushover', 'token') ?>" placeholder="default from Settings"></label>
        </div>

        <div class="action-fields" data-type="email">
            <label>Recipients <input name="p[email][to]" value="<?= $pv('email', 'to') ?>" placeholder="name@example.com, other@example.com"></label>
            <p class="muted small">SMTP server is configured under Settings.</p>
        </div>

        <div class="action-fields" data-type="ntfy">
            <div class="cols">
                <label>Server <input name="p[ntfy][server]" value="<?= $pv('ntfy', 'server') ?>" placeholder="<?= Web::h(Settings::get('ntfy_server')) ?>"></label>
                <label>Topic <input name="p[ntfy][topic]" value="<?= $pv('ntfy', 'topic') ?>" placeholder="a long, hard-to-guess name"></label>
            </div>
            <div class="cols">
                <label>Priority
                    <select name="p[ntfy][priority]">
                        <?php foreach (Notifier::NTFY_PRIORITIES as $k => $v): ?><option value="<?= $k ?>"<?= (string) ($r['action_type'] === 'ntfy' ? ($p['priority'] ?? '3') : '4') === (string) $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
                    </select></label>
                <label>Tags <input name="p[ntfy][tags]" value="<?= $pv('ntfy', 'tags') ?>" placeholder="e.g. rotating_light"></label>
            </div>
            <label>Access token (optional) <input name="p[ntfy][auth_token]" class="mono" value="<?= $pv('ntfy', 'auth_token') ?>"></label>
        </div>

        <div class="action-fields" data-type="webhook">
            <label>URL <input name="p[webhook][url]" value="<?= $pv('webhook', 'url') ?>" placeholder="https://…"></label>
            <label>HMAC secret (optional) <input name="p[webhook][secret]" class="mono" value="<?= $pv('webhook', 'secret') ?>">
                <small>When set, the JSON body is signed in the <code>X-Signature: sha256=…</code> header.</small></label>
        </div>
    </fieldset>

    <fieldset><legend>Message</legend>
        <label>Title <input name="title_tpl" value="<?= Web::h($r['title_tpl']) ?>" placeholder="<?= Web::h(Rules::DEFAULT_TITLE) ?>"></label>
        <label>Text <textarea name="body_tpl" rows="4" placeholder="<?= Web::h(Rules::DEFAULT_BODY) ?>"><?= Web::h($r['body_tpl']) ?></textarea>
            <small>Placeholders: <code>{transmitter}</code> <code>{account}</code> <code>{code}</code> <code>{description}</code> <code>{category}</code>
                <code>{location}</code> <code>{area}</code> <code>{area_name}</code> <code>{zone}</code> <code>{zone_name}</code> <code>{user}</code>
                <code>{text}</code> <code>{time}</code> <code>{ip}</code> <code>{map_url}</code> <code>{event_id}</code>. <code>{map_url}</code> is a Google Maps link when the event has a position. Empty lines are removed.</small></label>
    </fieldset>

    <div class="actions">
        <button class="primary">Save</button>
        <button name="test" value="1">Save and send test</button>
        <?php if ($r['id']): ?><button name="delete" value="1" class="danger" formnovalidate onclick="return confirm('Delete this rule?')">Delete</button><?php endif; ?>
    </div>
</form>
<?php Web::footer();
