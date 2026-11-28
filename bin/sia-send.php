#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Test transmitter: sends a DC-09 message and prints the receiver's response.
 *
 * Examples:
 *   php bin/sia-send.php --account=1234 --data="Nri1/BA05"
 *   php bin/sia-send.php --account=1234 --data="Nri1/BA05" --key=00112233445566778899AABBCCDDEEFF
 *   php bin/sia-send.php --account=1234 --type=NULL --udp
 */
require dirname(__DIR__) . '/lib/bootstrap.php';

$o = getopt('', ['host::', 'port::', 'udp', 'account:', 'type::', 'data::', 'key::', 'key-format::', 'seq::', 'ext::', 'ts-offset::']);
if (!isset($o['account'])) {
    fwrite(STDERR, "Usage: php bin/sia-send.php --account=1234 [--type=SIA-DCS|NULL] [--data=Nri1/BA05]\n"
        . "       [--key=HEX|ASCII] [--key-format=hex|ascii] [--host=127.0.0.1] [--port=12128] [--udp]\n"
        . "       [--seq=1] [--ext=X:E18.0686,Y:N59.3293] [--ts-offset=0]\n");
    exit(1);
}
$host = $o['host'] ?? '127.0.0.1';
$port = (int) ($o['port'] ?? 12128);
$type = $o['type'] ?? 'SIA-DCS';
$data = $o['data'] ?? ($type === 'NULL' ? '' : 'Nri1/BA01');
$key = null;
if (!empty($o['key'])) {
    $fmt = $o['key-format'] ?? (ctype_xdigit($o['key']) && in_array(strlen($o['key']), [32, 48, 64], true) ? 'hex' : 'ascii');
    $key = Sia::keyBytes($fmt, $o['key']);
}
$ext = [];
if (!empty($o['ext'])) {
    foreach (explode(',', $o['ext']) as $pair) {
        [$k, $v] = array_pad(explode(':', $pair, 2), 2, '');
        $ext[$k] = $v;
    }
}
$msg = Sia::buildMessage($type, (int) ($o['seq'] ?? random_int(1, 9999)), strtoupper($o['account']), $data, $key, $ext, time() + (int) ($o['ts-offset'] ?? 0));
echo 'Sending: ' . json_encode($msg) . "\n";

$proto = isset($o['udp']) ? 'udp' : 'tcp';
$sock = @stream_socket_client("$proto://$host:$port", $errno, $errstr, 5);
if ($sock === false) {
    fwrite(STDERR, "Connection failed: $errstr\n");
    exit(1);
}
stream_set_timeout($sock, 5);
fwrite($sock, $msg);
$resp = $proto === 'udp' ? fread($sock, 4096) : stream_get_line($sock, 4096, "\r");
fclose($sock);
if ($resp === false || $resp === '') {
    fwrite(STDERR, "No response\n");
    exit(2);
}
echo 'Response: ' . json_encode($resp) . "\n";
try {
    $h = Sia::parseFrame($resp);
    echo 'Type: ' . ($h['encrypted'] ? '*' : '') . $h['type'] . ', seq ' . $h['seq'] . "\n";
    if ($h['encrypted'] && $key !== null) {
        echo 'Decrypted: ' . Sia::decrypt($h['payload'], $key) . "\n";
    }
    exit($h['type'] === 'ACK' ? 0 : 3);
} catch (SiaException $e) {
    echo 'Invalid response: ' . $e->getMessage() . "\n";
    exit(3);
}
