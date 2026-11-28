<?php
declare(strict_types=1);

/** Sends queued notifications via Pushover, e-mail, ntfy or webhook. */
final class Notifier
{
    private const PUSHOVER_API = 'https://api.pushover.net/1';
    private const MAX_ATTEMPTS = 6;

    public const PUSHOVER_PRIORITIES = [
        '-2' => 'Lowest (no alert)',
        '-1' => 'Low (quiet)',
        '0'  => 'Normal',
        '1'  => 'High (bypasses quiet hours)',
        '2'  => 'Emergency (repeats until acknowledged in the Pushover app)',
    ];

    public const NTFY_PRIORITIES = ['1' => 'Min', '2' => 'Low', '3' => 'Default', '4' => 'High', '5' => 'Urgent'];

    /** Sends one notification row and updates its status. Returns true on success. */
    public static function process(array $n): bool
    {
        $now = time();
        try {
            $res = self::send($n);
            Db::update('notifications', (int) $n['id'], [
                'status'   => 'sent',
                'attempts' => $n['attempts'] + 1,
                'sent_at'  => $now,
                'response' => mb_substr($res['response'], 0, 2000),
            ]);
            return true;
        } catch (Throwable $e) {
            $attempts = $n['attempts'] + 1;
            Db::update('notifications', (int) $n['id'], [
                'status'      => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                'attempts'    => $attempts,
                'next_try_at' => $now + min(600, 15 * (2 ** $attempts)),
                'response'    => mb_substr($e->getMessage(), 0, 2000),
            ]);
            return false;
        }
    }

    /** @return array{response:string} */
    public static function send(array $n): array
    {
        $p = json_decode($n['params'] ?: '{}', true) ?: [];
        $ev = Events::get((int) $n['event_id']);
        $pos = $ev !== null ? Events::position($ev) : null;
        $mapUrl = $pos['url'] ?? '';
        return match ($n['action_type']) {
            'pushover' => self::pushover($n, $p, $mapUrl),
            'email'    => self::email($n, $p),
            'ntfy'     => self::ntfy($n, $p, $mapUrl),
            'webhook'  => self::webhook($n, $p, $ev, $pos),
            default    => throw new RuntimeException('Unknown action type ' . $n['action_type']),
        };
    }

    private static function pushover(array $n, array $p, string $mapUrl): array
    {
        $token = trim((string) ($p['token'] ?? '')) ?: Settings::get('pushover_token');
        $user = trim((string) ($p['user'] ?? '')) ?: Settings::get('pushover_user');
        if ($token === '' || $user === '') {
            throw new RuntimeException('Pushover application token or user key is missing');
        }
        $priority = (int) ($p['priority'] ?? 0);
        $fields = [
            'token'     => $token,
            'user'      => $user,
            'title'     => mb_substr($n['title'], 0, 250),
            'message'   => mb_substr($n['body'] !== '' ? $n['body'] : $n['title'], 0, 1024),
            'priority'  => (string) $priority,
            'timestamp' => (string) $n['created_at'],
        ];
        foreach (['sound', 'device'] as $k) {
            if (!empty($p[$k])) {
                $fields[$k] = (string) $p[$k];
            }
        }
        if ($priority === 2) {
            $fields['retry'] = (string) max(30, (int) ($p['retry'] ?? 60));
            $fields['expire'] = (string) min(10800, max(60, (int) ($p['expire'] ?? 3600)));
        }
        if ($mapUrl !== '') {
            $fields['url'] = $mapUrl;
            $fields['url_title'] = 'Show on map';
        }
        $r = Http::request('POST', self::PUSHOVER_API . '/messages.json', $fields);
        $j = json_decode($r['body'], true);
        if (($j['status'] ?? 0) !== 1) {
            throw new RuntimeException('Pushover: ' . implode('; ', $j['errors'] ?? [$r['body']]));
        }
        return ['response' => 'Pushover OK, request ' . ($j['request'] ?? '')];
    }

    private static function email(array $n, array $p): array
    {
        return ['response' => Smtp::send((string) ($p['to'] ?? ''), $n['title'], $n['body'])];
    }

    private static function ntfy(array $n, array $p, string $mapUrl): array
    {
        $server = rtrim(trim((string) ($p['server'] ?? '')) ?: Settings::get('ntfy_server'), '/');
        $topic = trim((string) ($p['topic'] ?? ''));
        if ($topic === '') {
            throw new RuntimeException('ntfy topic is missing');
        }
        $msg = [
            'topic'    => $topic,
            'title'    => $n['title'],
            'message'  => $n['body'] !== '' ? $n['body'] : $n['title'],
            'priority' => max(1, min(5, (int) ($p['priority'] ?? 3))),
        ];
        if (!empty($p['tags'])) {
            $msg['tags'] = array_values(array_filter(array_map('trim', explode(',', (string) $p['tags']))));
        }
        if ($mapUrl !== '') {
            $msg['click'] = $mapUrl;
            $msg['actions'] = [['action' => 'view', 'label' => 'Show on map', 'url' => $mapUrl]];
        }
        $headers = ['Content-Type: application/json'];
        if (!empty($p['auth_token'])) {
            $headers[] = 'Authorization: Bearer ' . $p['auth_token'];
        }
        $r = Http::request('POST', $server, json_encode($msg, JSON_UNESCAPED_UNICODE), $headers);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new RuntimeException('ntfy HTTP ' . $r['status'] . ': ' . $r['body']);
        }
        return ['response' => 'ntfy HTTP ' . $r['status']];
    }

    private static function webhook(array $n, array $p, ?array $ev, ?array $pos): array
    {
        $url = trim((string) ($p['url'] ?? ''));
        if ($url === '') {
            throw new RuntimeException('Webhook URL is missing');
        }
        if ($ev !== null) {
            unset($ev['raw']);
            $ev['extended'] = json_decode($ev['extended'], true);
            $ev['location'] = Events::location($ev)['location'];
        }
        $payload = json_encode([
            'title'    => $n['title'],
            'message'  => $n['body'],
            'position' => $pos,
            'event'    => $ev,
        ], JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json'];
        if (!empty($p['secret'])) {
            $headers[] = 'X-Signature: sha256=' . hash_hmac('sha256', $payload, (string) $p['secret']);
        }
        $r = Http::request('POST', $url, $payload, $headers);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new RuntimeException('Webhook HTTP ' . $r['status'] . ': ' . mb_substr($r['body'], 0, 300));
        }
        return ['response' => 'Webhook HTTP ' . $r['status']];
    }
}
