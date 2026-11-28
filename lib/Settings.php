<?php
declare(strict_types=1);

/** Settings stored in the database, with defaults. */
final class Settings
{
    public const DEFAULTS = [
        // Receiver
        'listen_address'       => '0.0.0.0',
        'listen_port'          => '12128',
        'enable_tcp'           => '1',
        'enable_udp'           => '1',
        'tcp_idle_timeout'     => '120',
        'allow_unknown'        => '0',
        'log_null'             => '0',
        'ts_past'              => '40',
        'ts_future'            => '20',
        'ts_check_unencrypted' => '0',
        // Pushover
        'pushover_token'       => '',
        'pushover_user'        => '',
        // E-mail
        'smtp_host'            => '',
        'smtp_port'            => '587',
        'smtp_secure'          => 'tls',
        'smtp_user'            => '',
        'smtp_pass'            => '',
        'smtp_from'            => '',
        // ntfy
        'ntfy_server'          => 'https://ntfy.sh',
        // Event codes
        'default_profile'      => 'generic',
        // General
        'retention_days'       => '365',
        'config_version'       => '1',
    ];

    /**
     * Settings that can be fixed by environment variables (e.g. in Docker, where the
     * listen port must match the container's port mapping). They are read-only in the UI.
     */
    public const ENV = [
        'listen_address' => 'SIA_LISTEN_ADDRESS',
        'listen_port'    => 'SIA_LISTEN_PORT',
    ];

    private static ?array $cache = null;
    private static int $loadedAt = 0;

    public static function all(): array
    {
        if (self::$cache === null || time() - self::$loadedAt > 5) {
            $rows = Db::all('SELECT key, value FROM settings');
            $vals = self::DEFAULTS;
            foreach ($rows as $r) {
                $vals[$r['key']] = $r['value'];
            }
            foreach (self::ENV as $key => $env) {
                $v = getenv($env);
                if ($v !== false && $v !== '') {
                    $vals[$key] = $v;
                }
            }
            self::$cache = $vals;
            self::$loadedAt = time();
        }
        return self::$cache;
    }

    public static function get(string $key): string
    {
        return (string) (self::all()[$key] ?? '');
    }

    /** Name of the environment variable that fixes this setting, or null. */
    public static function lockedBy(string $key): ?string
    {
        $env = self::ENV[$key] ?? null;
        return $env !== null && (string) getenv($env) !== '' ? $env : null;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function set(string $key, string $value): void
    {
        Db::q('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
        self::$cache = null;
    }

    public static function reload(): void
    {
        self::$cache = null;
    }
}
