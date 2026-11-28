<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

$id = (int) ($_GET['id'] ?? 0);
if (Web::isPost()) {
    Web::checkCsrf();
    if (isset($_POST['rerun'])) {
        $n = Rules::dispatch($id);
        Web::flash($n . ' notification(s) queued.');
    }
    Web::redirect('event.php?id=' . $id);
}
$e = Events::get($id);
if ($e === null) {
    http_response_code(404);
    exit('Event not found');
}
$loc = Events::location($e);
$ext = json_decode($e['extended'], true) ?: [];
$notifs = Db::all('SELECT * FROM notifications WHERE event_id = ? ORDER BY id', [$id]);

Web::header('Event #' . $id, 'index.php');
?>
<div class="toolbar"><h1>Event #<?= $id ?></h1><a href="index.php">← Back to log</a></div>
<div class="card">
<dl class="grid">
    <dt>Received</dt><dd><?= Web::h(date('Y-m-d H:i:s', (int) $e['received_at'])) ?></dd>
    <dt>Transmitter time</dt><dd><?= $e['event_time'] ? Web::h(date('Y-m-d H:i:s', (int) $e['event_time'])) . ' (' . sprintf('%+d s', (int) $e['event_time'] - (int) $e['received_at']) . ')' : '–' ?></dd>
    <dt>Transmitter</dt><dd><?= $e['transmitter_id'] ? '<a href="transmitter.php?id=' . (int) $e['transmitter_id'] . '">' . Web::h($e['transmitter_name']) . '</a>' : 'Unknown' ?> · account #<?= Web::h($e['account']) ?></dd>
    <dt>Event</dt><dd><?= Web::categoryBadge($e['category']) ?> <code><?= Web::h(Rules::eventKeys($e)[0] ?? '') ?></code> <?= Web::h($e['description']) ?></dd>
    <dt>Location</dt><dd><?= Web::h($loc['location'] ?: '–') ?></dd>
    <?php if ($e['text'] !== ''): ?><dt>Text</dt><dd><?= Web::h($e['text']) ?></dd><?php endif; ?>
    <?php if ($e['error'] !== ''): ?><dt>Error</dt><dd class="err"><?= Web::h($e['error']) ?></dd><?php endif; ?>
    <?php $pos = Events::position($e); if ($pos !== null): ?><dt>Position</dt><dd><a class="map-link" href="<?= Web::h($pos['url']) ?>" target="_blank" rel="noopener noreferrer">📍 Show on Google Maps</a>
        <span class="muted small"><?= Web::h(sprintf('%.6F, %.6F', $pos['lat'], $pos['lon'])) ?></span></dd><?php endif; ?>
    <?php foreach ($ext as $x): ?><dt><?= Web::h(Sia::EXT_LABELS[$x['id']] ?? 'Extended ' . $x['id']) ?></dt><dd><code><?= Web::h($x['value']) ?></code></dd><?php endforeach; ?>
    <dt>Protocol</dt><dd><?= Web::h($e['protocol']) ?><?= $e['encrypted'] ? ' (encrypted)' : '' ?> · seq <?= Web::h($e['seq']) ?> <?= Web::h($e['receiver_no']) ?> <?= Web::h($e['line_no']) ?> · <?= Web::h(strtoupper($e['transport'])) ?> from <?= Web::h($e['remote_ip']) ?> · reply <?= Web::h($e['response']) ?></dd>
    <dt>Raw message</dt><dd><code class="raw"><?= Web::h($e['raw']) ?></code></dd>
</dl>
<form method="post" class="actions"><?= Web::csrfField() ?>
    <?php if ($e['category'] !== 'error'): ?><button name="rerun" value="1">Run rules again</button><?php endif; ?>
</form>
</div>

<h2>Notifications</h2>
<?php if ($notifs === []): ?><p class="muted">No rule matched this event.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Rule</th><th>Action</th><th>Status</th><th>Attempts</th><th>Sent</th><th>Response</th></tr></thead><tbody>
<?php foreach ($notifs as $n): ?>
<tr><td><?= Web::h($n['rule_name']) ?></td><td><?= Web::h(Rules::ACTIONS[$n['action_type']] ?? $n['action_type']) ?></td>
    <td><span class="status st-<?= Web::h($n['status']) ?>"><?= Web::h($n['status']) ?></span></td><td><?= (int) $n['attempts'] ?></td>
    <td><?= Web::time($n['sent_at'] ? (int) $n['sent_at'] : null) ?></td>
    <td class="small"><?= Web::h($n['response']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php Web::footer();
