<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

if (Web::isPost()) {
    Web::checkCsrf();
    if (isset($_POST['retry'])) {
        Db::q("UPDATE notifications SET status = 'pending', attempts = 0, next_try_at = ? WHERE id = ? AND status = 'failed'", [time(), (int) $_POST['retry']]);
        Web::flash('Notification queued again.');
    }
    Web::redirect('notifications.php');
}

$rows = Db::all(
    'SELECT n.*, e.description, e.received_at, t.name AS transmitter_name FROM notifications n
     JOIN events e ON e.id = n.event_id LEFT JOIN transmitters t ON t.id = e.transmitter_id
     ORDER BY n.id DESC LIMIT 200'
);
$worker = Web::processStatus('worker_status');

Web::header('Notifications', 'notifications.php');
?>
<div class="toolbar"><h1>Notifications</h1></div>
<?php if (!$worker['alive']): ?><div class="flash error">The worker is not running – queued notifications will not be sent. Start <code>bin/worker.php</code>.</div><?php endif; ?>
<div class="table-wrap"><table>
<thead><tr><th>Created</th><th>Event</th><th>Rule</th><th>Action</th><th>Status</th><th>Attempts</th><th>Response</th></tr></thead><tbody>
<?php if ($rows === []): ?><tr><td colspan="7" class="empty">No notifications yet.</td></tr><?php endif; ?>
<?php foreach ($rows as $n): ?>
<tr>
    <td class="nowrap"><?= Web::time((int) $n['created_at']) ?></td>
    <td><a href="event.php?id=<?= $n['event_id'] ?>"><?= Web::h(($n['transmitter_name'] ?? '?') . ': ' . $n['description']) ?></a></td>
    <td><?= $n['rule_id'] ? '<a href="rule.php?id=' . $n['rule_id'] . '">' . Web::h($n['rule_name']) . '</a>' : Web::h($n['rule_name']) ?></td>
    <td><?= Web::h(Rules::ACTIONS[$n['action_type']] ?? $n['action_type']) ?></td>
    <td><span class="status st-<?= Web::h($n['status']) ?>"><?= Web::h($n['status']) ?></span>
        <?php if ($n['status'] === 'failed'): ?><form method="post" class="inline"><?= Web::csrfField() ?><button name="retry" value="<?= $n['id'] ?>" class="small">Retry</button></form><?php endif; ?></td>
    <td><?= (int) $n['attempts'] ?></td>
    <td class="small"><?= Web::h($n['response']) ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php Web::footer();
