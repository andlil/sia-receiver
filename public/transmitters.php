<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
Web::page();

$rows = Db::all(
    "SELECT t.*, (SELECT COUNT(*) FROM events e WHERE e.transmitter_id = t.id) AS event_count,
            (SELECT COUNT(*) FROM rules r WHERE r.transmitter_id = t.id) AS rule_count
     FROM transmitters t ORDER BY t.name"
);
$unknown = Db::all(
    "SELECT account, MAX(received_at) AS last, COUNT(*) AS n, MAX(remote_ip) AS ip FROM events
     WHERE transmitter_id IS NULL AND account != '' GROUP BY account ORDER BY last DESC LIMIT 20"
);

Web::header('Transmitters', 'transmitters.php');
?>
<div class="toolbar"><h1>Transmitters</h1><a class="button primary" href="transmitter.php">+ New transmitter</a></div>
<div class="table-wrap"><table>
<thead><tr><th>Name</th><th>Account</th><th>Code list</th><th>Encryption</th><th>Supervision</th><th>Last heard</th><th>Events</th><th>Rules</th></tr></thead><tbody>
<?php if ($rows === []): ?><tr><td colspan="8" class="empty">No transmitters yet.</td></tr><?php endif; ?>
<?php foreach ($rows as $t):
    $sup = (int) $t['supervision_seconds'] > 0
        ? ['ok' => '<span class="status st-sent">OK</span>', 'lost' => '<span class="status st-failed">LOST</span>', 'unknown' => '<span class="status">waiting</span>'][$t['supervision_state']] . ' <span class="muted small">' . (int) $t['supervision_seconds'] . ' s</span>'
        : '<span class="muted">off</span>';
?>
<tr<?= $t['enabled'] ? '' : ' class="disabled"' ?>>
    <td><a href="transmitter.php?id=<?= $t['id'] ?>"><?= Web::h($t['name']) ?></a><?= $t['enabled'] ? '' : ' <span class="muted">(disabled)</span>' ?></td>
    <td><code>#<?= Web::h($t['account']) ?></code></td>
    <td><?= Web::h(Codes::profiles()[$t['profile']]['label'] ?? $t['profile']) ?></td>
    <td><?= $t['key_format'] !== 'none' && $t['enc_key'] !== '' ? '🔒 AES-' . (strlen(Sia::keyBytes($t['key_format'], $t['enc_key'])) * 8) . ($t['require_encryption'] ? ' <span class="muted small">required</span>' : '') : '<span class="muted">none</span>' ?></td>
    <td><?= $sup ?></td>
    <td title="<?= Web::h($t['last_ip'] ?? '') ?>"><?= Web::ago($t['last_seen'] ? (int) $t['last_seen'] : null) ?></td>
    <td><a href="index.php?tx=<?= $t['id'] ?>"><?= (int) $t['event_count'] ?></a></td>
    <td><a href="rules.php?tx=<?= $t['id'] ?>"><?= (int) $t['rule_count'] ?></a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>

<?php if ($unknown !== []): ?>
<h2>Unknown accounts</h2>
<p class="muted">Messages from these accounts were received but do not belong to any transmitter.</p>
<div class="table-wrap"><table><thead><tr><th>Account</th><th>Last message</th><th>IP</th><th>Messages</th><th></th></tr></thead><tbody>
<?php foreach ($unknown as $u): ?>
<tr><td><code>#<?= Web::h($u['account']) ?></code></td><td><?= Web::ago((int) $u['last']) ?></td><td><?= Web::h($u['ip']) ?></td><td><?= (int) $u['n'] ?></td>
    <td><a href="transmitter.php?account=<?= urlencode($u['account']) ?>">Create transmitter</a></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php Web::footer();
