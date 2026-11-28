<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

const BOOLS = ['enable_tcp', 'enable_udp', 'allow_unknown', 'log_null', 'ts_check_unencrypted'];
const FIELDS = [
    'listen_address', 'listen_port', 'tcp_idle_timeout', 'ts_past', 'ts_future',
    'pushover_token', 'pushover_user',
    'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_from',
    'ntfy_server', 'retention_days', 'default_profile',
];

$errors = [];
if (Web::isPost()) {
    Web::checkCsrf();
    $port = (int) $_POST['listen_port'];
    if ($port < 1 || $port > 65535) {
        $errors[] = 'The port must be between 1 and 65535.';
    }
    if (filter_var(trim((string) $_POST['listen_address']), FILTER_VALIDATE_IP) === false) {
        $errors[] = 'The listen address must be an IP address, e.g. 0.0.0.0 (all IPv4) or :: (all IPv6).';
    }
    if (empty($_POST['enable_tcp']) && empty($_POST['enable_udp'])) {
        $errors[] = 'Enable at least one of TCP and UDP.';
    }
    if (!isset(Codes::profiles()[$_POST['default_profile'] ?? ''])) {
        $errors[] = 'Unknown code list.';
    }
    if ($errors === []) {
        foreach (FIELDS as $f) {
            if (Settings::lockedBy($f) !== null) {
                continue;
            }
            Settings::set($f, trim((string) ($_POST[$f] ?? '')));
        }
        foreach (BOOLS as $f) {
            Settings::set($f, isset($_POST[$f]) ? '1' : '0');
        }
        if (($_POST['smtp_pass'] ?? '') !== '') {
            Settings::set('smtp_pass', (string) $_POST['smtp_pass']);
        }
        if (isset($_POST['smtp_pass_clear'])) {
            Settings::set('smtp_pass', '');
        }
        Settings::set('config_version', (string) (Settings::int('config_version') + 1));
        Web::flash('Settings saved. The receiver applies new listen settings within a few seconds.');
        Web::redirect('settings.php');
    }
}

$s = Settings::all();
if (Web::isPost()) {
    foreach (FIELDS as $f) {
        $s[$f] = (string) ($_POST[$f] ?? '');
    }
    foreach (BOOLS as $f) {
        $s[$f] = isset($_POST[$f]) ? '1' : '0';
    }
}
$rx = Web::processStatus('receiver_status');
$wk = Web::processStatus('worker_status');
$v = static fn(string $k) => Web::h($s[$k]);
// Read-only attribute and note for settings fixed by environment variables.
$lock = static fn(string $k) => Settings::lockedBy($k) !== null ? ' readonly class="locked"' : '';
$lockNote = static fn(string $k) => Settings::lockedBy($k) !== null ? '<small>Set by the environment variable <code>' . Settings::lockedBy($k) . '</code>.</small>' : '';
$c = static fn(string $k) => $s[$k] === '1' ? ' checked' : '';

Web::header('Settings', 'settings.php');
?>
<div class="toolbar"><h1>Settings</h1></div>
<?php foreach ($errors as $err): ?><div class="flash error"><?= Web::h($err) ?></div><?php endforeach; ?>

<div class="card status-card">
    <div><strong>Receiver</strong> <?= $rx['alive'] ? '<span class="status st-sent">running</span>' : '<span class="status st-failed">not running</span>' ?>
        <?php if ($rx['alive']): ?><span class="muted small">pid <?= (int) $rx['pid'] ?>, <?= Web::h($rx['listen'] ?? '') ?>, <?= (int) $rx['clients'] ?> TCP connection(s)</span><?php endif; ?>
        <?php if (!empty($rx['error'])): ?><div class="err small"><?= Web::h($rx['error']) ?></div><?php endif; ?></div>
    <div><strong>Worker</strong> <?= $wk['alive'] ? '<span class="status st-sent">running</span> <span class="muted small">pid ' . (int) $wk['pid'] . '</span>' : '<span class="status st-failed">not running</span>' ?></div>
</div>

<form method="post" class="card" autocomplete="off">
    <?= Web::csrfField() ?>
    <fieldset><legend>Receiver (SIA DC-09)</legend>
        <div class="cols">
            <label>Listen address <input name="listen_address" value="<?= $v('listen_address') ?>"<?= $lock('listen_address') ?>><small>0.0.0.0 = all IPv4 interfaces, :: = all IPv6</small><?= $lockNote('listen_address') ?></label>
            <label>Port <input type="number" name="listen_port" min="1" max="65535" value="<?= $v('listen_port') ?>"<?= $lock('listen_port') ?>><small>Ports below 1024 need root privileges.</small><?= $lockNote('listen_port') ?></label>
        </div>
        <label class="check"><input type="checkbox" name="enable_tcp" value="1"<?= $c('enable_tcp') ?>> TCP</label>
        <label class="check"><input type="checkbox" name="enable_udp" value="1"<?= $c('enable_udp') ?>> UDP</label>
        <label>TCP idle timeout (s) <input type="number" name="tcp_idle_timeout" min="10" value="<?= $v('tcp_idle_timeout') ?>"></label>
        <label class="check"><input type="checkbox" name="allow_unknown" value="1"<?= $c('allow_unknown') ?>> Accept unencrypted messages from unknown accounts (otherwise they are logged and answered with DUH)</label>
        <label class="check"><input type="checkbox" name="log_null" value="1"<?= $c('log_null') ?>> Log NULL messages (link tests) in the event log</label>
        <div class="cols">
            <label>Timestamp may lag (s) <input type="number" name="ts_past" min="0" value="<?= $v('ts_past') ?>"></label>
            <label>Timestamp may lead (s) <input type="number" name="ts_future" min="0" value="<?= $v('ts_future') ?>"></label>
        </div>
        <small class="muted">DC-09 requires a timestamp in encrypted messages; messages outside the window are answered with NAK (with the receiver's time) to protect against replay.</small>
        <label class="check"><input type="checkbox" name="ts_check_unencrypted" value="1"<?= $c('ts_check_unencrypted') ?>> Also check timestamps of unencrypted messages</label>
    </fieldset>

    <fieldset><legend>Event codes</legend>
        <label>Default code list
            <select name="default_profile">
                <?php foreach (array_keys(Codes::profiles()) as $k): ?><option value="<?= $k ?>"<?= $s['default_profile'] === $k ? ' selected' : '' ?>><?= Web::h(Codes::profileLabel($k)) ?></option><?php endforeach; ?>
            </select>
            <small>Preselected for new transmitters and used for messages from unknown accounts. Each transmitter can use its own list.</small></label>
    </fieldset>

    <fieldset><legend>Pushover</legend>
        <div class="cols">
            <label>Application token <input name="pushover_token" class="mono" value="<?= $v('pushover_token') ?>"><small>Create an application at pushover.net/apps</small></label>
            <label>Default user/group key <input name="pushover_user" class="mono" value="<?= $v('pushover_user') ?>"></label>
        </div>
    </fieldset>

    <fieldset><legend>E-mail (SMTP)</legend>
        <div class="cols">
            <label>SMTP server <input name="smtp_host" value="<?= $v('smtp_host') ?>" placeholder="empty = use PHP mail()"></label>
            <label>Port <input type="number" name="smtp_port" value="<?= $v('smtp_port') ?>"></label>
            <label>Security
                <select name="smtp_secure">
                    <?php foreach (['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'None (25)'] as $k => $l): ?><option value="<?= $k ?>"<?= $s['smtp_secure'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
                </select></label>
        </div>
        <div class="cols">
            <label>Username <input name="smtp_user" value="<?= $v('smtp_user') ?>" autocomplete="off"></label>
            <label>Password <input type="password" name="smtp_pass" placeholder="<?= $s['smtp_pass'] !== '' ? '(saved – leave empty to keep)' : '' ?>" autocomplete="new-password">
                <?php if ($s['smtp_pass'] !== ''): ?><small><label class="check"><input type="checkbox" name="smtp_pass_clear" value="1"> Remove saved password</label></small><?php endif; ?></label>
            <label>Sender address <input name="smtp_from" value="<?= $v('smtp_from') ?>" placeholder="alarm@example.com"></label>
        </div>
    </fieldset>

    <fieldset><legend>ntfy</legend>
        <label>Default server <input name="ntfy_server" value="<?= $v('ntfy_server') ?>"><small>https://ntfy.sh or your own ntfy server</small></label>
    </fieldset>

    <fieldset><legend>General</legend>
        <label>Keep events (days) <input type="number" name="retention_days" min="0" value="<?= $v('retention_days') ?>"><small>0 = keep forever</small></label>
    </fieldset>
    <div class="actions"><button class="primary">Save settings</button></div>
</form>

<?php Web::footer();
