<?php
declare(strict_types=1);

/** Matches events against rules and queues notifications. */
final class Rules
{
    public const ACTIONS = [
        'pushover' => 'Pushover',
        'email'    => 'E-mail',
        'ntfy'     => 'ntfy',
        'webhook'  => 'Webhook',
    ];

    public const DEFAULT_TITLE = '{transmitter}: {description}';
    public const DEFAULT_BODY = "{description}\n{location}\n{text}\nTime: {time}\n{map_url}";

    /** Codes an event can be matched by, e.g. ['BA']. */
    public static function eventKeys(array $ev): array
    {
        return $ev['code'] !== '' ? [strtoupper((string) $ev['code'])] : [];
    }

    /** Parses "1,3,5-8" into a list of integers. */
    public static function numberList(string $spec): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($spec), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^(\d+)-(\d+)$/', $part, $m)) {
                for ($i = (int) $m[1]; $i <= (int) $m[2] && $i - (int) $m[1] < 10000; $i++) {
                    $out[] = $i;
                }
            } elseif (ctype_digit($part)) {
                $out[] = (int) $part;
            }
        }
        return $out;
    }

    /**
     * Code patterns are comma separated with * and ? wildcards. A leading ! excludes,
     * e.g. "*,!RP,!E602" = everything except periodic tests.
     */
    public static function matches(array $rule, array $ev): bool
    {
        if ($ev['category'] === 'error') {
            return false;
        }
        $keys = self::eventKeys($ev);
        $include = false;
        $patterns = preg_split('/[\s,;]+/', strtoupper(trim($rule['codes'])), -1, PREG_SPLIT_NO_EMPTY) ?: ['*'];
        foreach ($patterns as $p) {
            $neg = $p[0] === '!';
            $pat = $neg ? substr($p, 1) : $p;
            foreach ($keys as $k) {
                if (fnmatch($pat, $k)) {
                    if ($neg) {
                        return false;
                    }
                    $include = true;
                }
            }
        }
        if (!$include) {
            return false;
        }
        if (trim($rule['areas']) !== '') {
            if ($ev['area'] === null || !in_array((int) $ev['area'], self::numberList($rule['areas']), true)) {
                return false;
            }
        }
        if (trim($rule['zones']) !== '') {
            if ($ev['address'] === null || !in_array((int) $ev['address'], self::numberList($rule['zones']), true)) {
                return false;
            }
        }
        return true;
    }

    /** Runs all enabled rules for an event and queues notifications. Returns the number queued. */
    public static function dispatch(int $eventId, ?int $onlyRuleId = null): int
    {
        $ev = Events::get($eventId);
        if ($ev === null) {
            return 0;
        }
        $rules = $onlyRuleId !== null
            ? Db::all('SELECT * FROM rules WHERE id = ?', [$onlyRuleId])
            : Db::all(
                'SELECT * FROM rules WHERE enabled = 1 AND (transmitter_id IS NULL OR transmitter_id = ?) ORDER BY id',
                [$ev['transmitter_id']]
            );
        $n = 0;
        foreach ($rules as $rule) {
            if ($onlyRuleId === null && !self::matches($rule, $ev)) {
                continue;
            }
            self::queue($rule, $ev);
            $n++;
        }
        return $n;
    }

    public static function queue(array $rule, array $ev): int
    {
        $vars = self::vars($ev);
        $title = self::render($rule['title_tpl'] !== '' ? $rule['title_tpl'] : self::DEFAULT_TITLE, $vars);
        $body = self::render($rule['body_tpl'] !== '' ? $rule['body_tpl'] : self::DEFAULT_BODY, $vars);
        return Db::insert('notifications', [
            'event_id'    => $ev['id'],
            'rule_id'     => $rule['id'],
            'rule_name'   => $rule['name'],
            'action_type' => $rule['action_type'],
            'params'      => $rule['params'],
            'title'       => $title,
            'body'        => $body,
            'status'      => 'pending',
            'next_try_at' => time(),
            'created_at'  => time(),
        ]);
    }

    /** Template variables for an event. */
    public static function vars(array $ev): array
    {
        $loc = Events::location($ev);
        $codeLabel = self::eventKeys($ev)[0] ?? '';
        return [
            'transmitter' => $ev['transmitter_name'] ?? ('#' . $ev['account']),
            'account'     => $ev['account'],
            'code'        => $codeLabel,
            'description' => $ev['description'],
            'category'    => Codes::CATEGORIES[$ev['category']] ?? $ev['category'],
            'area'        => (string) ($ev['area'] ?? ''),
            'area_name'   => (string) Events::sectionName($ev['transmitter_id'] !== null ? (int) $ev['transmitter_id'] : null, 'area', $ev['area'] !== null ? (int) $ev['area'] : null),
            'zone'        => (string) ($ev['address'] ?? ''),
            'zone_name'   => (string) Events::sectionName($ev['transmitter_id'] !== null ? (int) $ev['transmitter_id'] : null, $ev['addr_type'] ?: 'zone', $ev['address'] !== null ? (int) $ev['address'] : null),
            'user'        => (string) ($ev['user_no'] ?? ''),
            'location'    => $loc['location'],
            'text'        => $ev['text'],
            'time'        => date('Y-m-d H:i:s', (int) $ev['received_at']),
            'ip'          => $ev['remote_ip'],
            'map_url'     => Events::position($ev)['url'] ?? '',
            'event_id'    => (string) $ev['id'],
        ];
    }

    public static function render(string $tpl, array $vars): string
    {
        $out = preg_replace_callback('/\{([a-z_]+)\}/', static fn($m) => $vars[$m[1]] ?? $m[0], $tpl);
        // Drop lines that became empty after substitution.
        $lines = array_filter(array_map('rtrim', explode("\n", $out)), static fn($l) => trim($l) !== '');
        return implode("\n", $lines);
    }
}
