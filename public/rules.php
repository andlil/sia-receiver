<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

if (Web::isPost()) {
    Web::checkCsrf();
    if (isset($_POST['toggle'])) {
        Db::q('UPDATE rules SET enabled = 1 - enabled WHERE id = ?', [(int) $_POST['toggle']]);
    }
    Web::redirect('rules.php' . (isset($_GET['tx']) ? '?tx=' . (int) $_GET['tx'] : ''));
}

$tx = isset($_GET['tx']) ? (int) $_GET['tx'] : null;
$rules = Db::all(
    'SELECT r.*, t.name AS transmitter_name FROM rules r LEFT JOIN transmitters t ON t.id = r.transmitter_id '
    . ($tx !== null ? 'WHERE r.transmitter_id = ? OR r.transmitter_id IS NULL ' : '')
    . 'ORDER BY r.transmitter_id IS NOT NULL, t.name, r.name',
    $tx !== null ? [$tx] : []
);
$txName = $tx !== null ? Db::val('SELECT name FROM transmitters WHERE id = ?', [$tx]) : null;

Web::header('Rules', 'rules.php');
?>
<div class="toolbar">
    <h1>Rules<?= $txName ? ' – ' . Web::h($txName) : '' ?></h1>
    <?php if ($tx !== null): ?><a href="rules.php">Show all</a><?php endif; ?>
    <a class="button primary" href="rule.php<?= $tx !== null ? '?tx=' . $tx : '' ?>">+ New rule</a>
</div>
<p class="muted">A rule decides which events trigger an action. Every matching rule runs, so one event can notify several recipients.
    <?= $tx !== null ? 'Rules that apply to all transmitters are shown too.' : '' ?></p>
<div class="table-wrap"><table>
<thead><tr><th>Name</th><th>Transmitter</th><th>Codes</th><th>Areas / zones</th><th>Action</th><th>Status</th></tr></thead><tbody>
<?php if ($rules === []): ?><tr><td colspan="6" class="empty">No rules yet.</td></tr><?php endif; ?>
<?php foreach ($rules as $r):
    $p = json_decode($r['params'], true) ?: [];
    $detail = match ($r['action_type']) {
        'pushover' => 'priority ' . ($p['priority'] ?? 0),
        'email'    => $p['to'] ?? '',
        'ntfy'     => $p['topic'] ?? '',
        'webhook'  => parse_url((string) ($p['url'] ?? ''), PHP_URL_HOST) ?: '',
        default    => '',
    };
?>
<tr<?= $r['enabled'] ? '' : ' class="disabled"' ?>>
    <td><a href="rule.php?id=<?= $r['id'] ?>"><?= Web::h($r['name']) ?></a></td>
    <td><?= $r['transmitter_id'] ? Web::h($r['transmitter_name']) : '<em>All transmitters</em>' ?></td>
    <td><code class="wrap"><?= Web::h($r['codes']) ?></code></td>
    <td class="small"><?= $r['areas'] !== '' ? 'Areas ' . Web::h($r['areas']) . '<br>' : '' ?><?= $r['zones'] !== '' ? 'Zones ' . Web::h($r['zones']) : '' ?><?= $r['areas'] === '' && $r['zones'] === '' ? '<span class="muted">all</span>' : '' ?></td>
    <td><?= Web::h(Rules::ACTIONS[$r['action_type']] ?? $r['action_type']) ?> <span class="muted small"><?= Web::h($detail) ?></span></td>
    <td><form method="post" class="inline"><?= Web::csrfField() ?><button name="toggle" value="<?= $r['id'] ?>" class="small"><?= $r['enabled'] ? 'Enabled' : 'Disabled' ?></button></form></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php Web::footer();
