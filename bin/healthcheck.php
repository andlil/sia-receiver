#!/usr/bin/env php
<?php
declare(strict_types=1);

// Container health check: php bin/healthcheck.php web|receiver|worker
require dirname(__DIR__) . '/lib/bootstrap.php';

$what = $argv[1] ?? 'web';
if ($what === 'web') {
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $body = @file_get_contents('http://127.0.0.1/api.php', false, $ctx);
    $ok = $body !== false && str_contains($http_response_header[0] ?? '', ' 200');
} else {
    $s = json_decode(Settings::get($what . '_status') ?: '{}', true) ?: [];
    $ok = isset($s['time']) && time() - (int) $s['time'] < 60 && empty($s['error']);
}
fwrite($ok ? STDOUT : STDERR, $what . ($ok ? " ok\n" : " unhealthy\n"));
exit($ok ? 0 : 1);
