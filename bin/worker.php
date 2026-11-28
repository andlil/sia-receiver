#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Background worker:
 *  - sends queued notifications (with retries)
 *  - checks transmitter supervision (missing polls / events)
 *  - purges old events
 */
require dirname(__DIR__) . '/lib/bootstrap.php';

$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
    pcntl_signal(SIGINT, function () use (&$running) { $running = false; });
    // SIGWINCH: the php:apache image's STOPSIGNAL, used by `docker stop`.
    pcntl_signal(SIGWINCH, function () use (&$running) { $running = false; });
}

function wlog(string $msg): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] worker: $msg\n");
}

function sendPending(): void
{
    $rows = Db::all("SELECT * FROM notifications WHERE status = 'pending' AND next_try_at <= ? ORDER BY id LIMIT 20", [time()]);
    foreach ($rows as $n) {
        $ok = Notifier::process($n);
        wlog(sprintf('notification %d (%s) %s', $n['id'], $n['action_type'], $ok ? 'sent' : 'failed'));
    }
}

function checkSupervision(): void
{
    $now = time();
    $rows = Db::all(
        "SELECT * FROM transmitters WHERE enabled = 1 AND supervision_seconds > 0 AND supervision_state != 'lost'
         AND last_seen IS NOT NULL AND last_seen < ? - supervision_seconds",
        [$now]
    );
    foreach ($rows as $tx) {
        Db::q("UPDATE transmitters SET supervision_state = 'lost' WHERE id = ?", [$tx['id']]);
        $silent = $now - (int) $tx['last_seen'];
        Events::internal($tx, 'SUPV_LOST', sprintf('Nothing received for %d s (expected within %d s)', $silent, $tx['supervision_seconds']));
        wlog('supervision lost for ' . $tx['name']);
    }
}

function purge(): void
{
    $days = Settings::int('retention_days');
    if ($days > 0) {
        Db::q('DELETE FROM events WHERE received_at < ?', [time() - $days * 86400]);
    }
}

wlog('started');
$last = ['supervision' => 0, 'purge' => 0, 'heartbeat' => 0];
while ($running) {
    $now = time();
    try {
        Settings::reload();
        sendPending();
        if ($now - $last['supervision'] >= 10) {
            $last['supervision'] = $now;
            checkSupervision();
        }
        if ($now - $last['purge'] >= 3600) {
            $last['purge'] = $now;
            purge();
        }
        if ($now - $last['heartbeat'] >= 10) {
            $last['heartbeat'] = $now;
            Settings::set('worker_status', json_encode(['time' => $now, 'pid' => getmypid()]));
        }
    } catch (Throwable $e) {
        wlog('error: ' . $e->getMessage());
    }
    sleep(1);
}
wlog('stopped');
