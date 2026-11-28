<?php
declare(strict_types=1);

/** Helpers for the web interface: session, CSRF, layout and formatting. */
final class Web
{
    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name('siareceiver');
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
                'cookie_secure'   => self::isHttps(),
            ]);
        }
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    private static function isHttps(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    /**
     * Starts the page. There is no login: the application is single-user and access is
     * meant to be restricted by a reverse proxy in front of it.
     */
    public static function page(): void
    {
        self::start();
    }

    public static function csrf(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['csrf'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::csrf() . '">';
    }

    public static function checkCsrf(): void
    {
        if (!hash_equals(self::csrf(), (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit('Invalid form token - reload the page and try again.');
        }
    }

    public static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    public static function h(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function redirect(string $url): never
    {
        header('Location: ' . $url);
        exit;
    }

    public static function flash(string $msg, string $type = 'ok'): void
    {
        $_SESSION['flash'][] = [$type, $msg];
    }

    public static function time(?int $t): string
    {
        if ($t === null || $t === 0) {
            return '–';
        }
        return date(date('Y-m-d') === date('Y-m-d', $t) ? 'H:i:s' : 'Y-m-d H:i:s', $t);
    }

    public static function ago(?int $t): string
    {
        if ($t === null || $t === 0) {
            return 'never';
        }
        $d = time() - $t;
        return match (true) {
            $d < 60    => $d . ' s ago',
            $d < 3600  => intdiv($d, 60) . ' min ago',
            $d < 86400 => intdiv($d, 3600) . ' h ago',
            default    => intdiv($d, 86400) . ' days ago',
        };
    }

    public static function categoryBadge(string $cat): string
    {
        return '<span class="badge cat-' . self::h($cat) . '">' . self::h(Codes::CATEGORIES[$cat] ?? $cat) . '</span>';
    }

    public static function header(string $title, string $active = ''): void
    {
        $nav = [
            'index.php'         => 'Event log',
            'transmitters.php'  => 'Transmitters',
            'rules.php'         => 'Rules',
            'notifications.php' => 'Notifications',
            'settings.php'      => 'Settings',
        ];
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::h($title) . ' – SIA Receiver</title>'
            . '<link rel="stylesheet" href="assets/style.css"></head><body>'
            . '<header class="top"><a class="brand" href="index.php">SIA Receiver</a><nav>';
        foreach ($nav as $href => $label) {
            echo '<a href="' . $href . '"' . ($active === $href ? ' class="active"' : '') . '>' . $label . '</a>';
        }
        echo '</nav></header><main>';
        foreach ($_SESSION['flash'] ?? [] as [$type, $msg]) {
            echo '<div class="flash ' . self::h($type) . '">' . self::h($msg) . '</div>';
        }
        unset($_SESSION['flash']);
    }

    public static function footer(): void
    {
        echo '</main><script src="assets/app.js"></script></body></html>';
    }

    /** Status of a background process based on its heartbeat. */
    public static function processStatus(string $key): array
    {
        $s = json_decode(Settings::get($key) ?: '{}', true) ?: [];
        $alive = isset($s['time']) && time() - (int) $s['time'] < 30;
        return $s + ['alive' => $alive];
    }
}
