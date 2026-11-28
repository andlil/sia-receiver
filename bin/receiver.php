#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * SIA DC-09 receiver daemon. Listens on TCP and/or UDP on the configured port,
 * acknowledges messages and stores events. Rebinds automatically when the
 * listen settings are changed in the web interface.
 */
require dirname(__DIR__) . '/lib/bootstrap.php';

final class ReceiverDaemon
{
    private bool $running = true;
    /** @var resource|null */
    private $tcp = null;
    /** @var resource|null */
    private $udp = null;
    /** @var array<int,array{sock:resource,buf:string,ip:string,last:int}> */
    private array $clients = [];
    private string $bound = '';
    private string $label = '';
    private string $error = '';
    private Receiver $receiver;

    public function __construct()
    {
        $this->receiver = new Receiver();
    }

    public function run(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            // SIGWINCH: the php:apache image's STOPSIGNAL, used by `docker stop`.
            foreach ([SIGTERM, SIGINT, SIGWINCH] as $sig) {
                pcntl_signal($sig, fn() => $this->running = false);
            }
        }
        $lastCheck = 0;
        while ($this->running) {
            $now = time();
            if ($now - $lastCheck >= 5) {
                $lastCheck = $now;
                Settings::reload();
                $this->bindIfChanged();
                $this->expireClients($now);
                $this->heartbeat();
            }
            $read = array_filter([$this->tcp, $this->udp]);
            foreach ($this->clients as $c) {
                $read[] = $c['sock'];
            }
            if ($read === []) {
                sleep(1);
                continue;
            }
            $w = $e = null;
            $n = @stream_select($read, $w, $e, 1);
            if ($n === false || $n === 0) {
                continue;
            }
            foreach ($read as $sock) {
                if ($sock === $this->tcp) {
                    $this->accept();
                } elseif ($sock === $this->udp) {
                    $this->readUdp();
                } else {
                    $this->readClient($sock);
                }
            }
        }
        $this->log('Stopping');
        $this->close();
    }

    private function bindIfChanged(): void
    {
        $addr = Settings::get('listen_address') ?: '0.0.0.0';
        $port = Settings::int('listen_port');
        $tcp = Settings::get('enable_tcp') === '1';
        $udp = Settings::get('enable_udp') === '1';
        $want = "$addr|$port|$tcp|$udp";
        if ($want === $this->bound) {
            return;
        }
        $this->close();
        $this->error = '';
        $host = str_contains($addr, ':') ? "[$addr]" : $addr;
        if ($tcp) {
            $this->tcp = @stream_socket_server("tcp://$host:$port", $errno, $errstr) ?: null;
            if ($this->tcp === null) {
                $this->error .= "TCP: $errstr ($errno) ";
            } else {
                stream_set_blocking($this->tcp, false);
            }
        }
        if ($udp) {
            $this->udp = @stream_socket_server("udp://$host:$port", $errno, $errstr, STREAM_SERVER_BIND) ?: null;
            if ($this->udp === null) {
                $this->error .= "UDP: $errstr ($errno)";
            }
        }
        $this->bound = $want;
        $this->label = sprintf('%s:%d %s', $host, $port, implode('+', array_keys(array_filter(['TCP' => $tcp, 'UDP' => $udp]))));
        $this->log('Listening on ' . $this->label . ($this->error !== '' ? ' - ERROR ' . $this->error : ''));
        if ($this->error !== '') {
            $this->bound = ''; // try again on next check
        }
    }

    private function accept(): void
    {
        $sock = @stream_socket_accept($this->tcp, 0, $peer);
        if ($sock === false) {
            return;
        }
        stream_set_blocking($sock, false);
        $this->clients[(int) $sock] = ['sock' => $sock, 'buf' => '', 'ip' => self::ip((string) $peer), 'last' => time()];
    }

    private function readUdp(): void
    {
        $data = stream_socket_recvfrom($this->udp, 65535, 0, $peer);
        if ($data === false || $data === '') {
            return;
        }
        $resp = $this->process($data, self::ip((string) $peer), 'udp');
        if ($resp !== null) {
            stream_socket_sendto($this->udp, $resp, 0, (string) $peer);
        }
    }

    /** @param resource $sock */
    private function readClient($sock): void
    {
        $id = (int) $sock;
        $data = fread($sock, 8192);
        if ($data === false || ($data === '' && feof($sock))) {
            $this->drop($id);
            return;
        }
        $c = &$this->clients[$id];
        $c['buf'] .= $data;
        $c['last'] = time();
        while (($p = strpos($c['buf'], "\r")) !== false) {
            $msg = substr($c['buf'], 0, $p);
            $c['buf'] = substr($c['buf'], $p + 1);
            $resp = $this->process($msg, $c['ip'], 'tcp');
            if ($resp !== null) {
                @fwrite($sock, $resp);
            }
        }
        if (strlen($c['buf']) > 16384) {
            $this->log('Dropping ' . $c['ip'] . ': buffer overflow');
            $this->drop($id);
        }
    }

    private function process(string $msg, string $ip, string $transport): ?string
    {
        $msg = trim($msg, "\n\r\0 ");
        if ($msg === '') {
            return null;
        }
        try {
            return $this->receiver->handle($msg, $ip, $transport);
        } catch (Throwable $e) {
            $this->log('Error handling message from ' . $ip . ': ' . $e->getMessage());
            return Sia::buildDuh(null);
        }
    }

    private function expireClients(int $now): void
    {
        $timeout = max(10, Settings::int('tcp_idle_timeout'));
        foreach ($this->clients as $id => $c) {
            if ($now - $c['last'] > $timeout) {
                $this->drop($id);
            }
        }
    }

    private function drop(int $id): void
    {
        if (isset($this->clients[$id])) {
            @fclose($this->clients[$id]['sock']);
            unset($this->clients[$id]);
        }
    }

    private function close(): void
    {
        foreach (array_keys($this->clients) as $id) {
            $this->drop($id);
        }
        foreach (['tcp', 'udp'] as $k) {
            if ($this->$k !== null) {
                @fclose($this->$k);
                $this->$k = null;
            }
        }
    }

    private function heartbeat(): void
    {
        try {
            Settings::set('receiver_status', json_encode([
                'time'    => time(),
                'pid'     => getmypid(),
                'listen'  => $this->label,
                'error'   => $this->error,
                'clients' => count($this->clients),
            ]));
        } catch (Throwable $e) {
            $this->log('Heartbeat failed: ' . $e->getMessage());
        }
    }

    private static function ip(string $peer): string
    {
        if (preg_match('/^\[(.+)\]:\d+$/', $peer, $m)) {
            return $m[1];
        }
        return preg_replace('/:\d+$/', '', $peer);
    }

    private function log(string $msg): void
    {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] receiver: $msg\n");
    }
}

(new ReceiverDaemon())->run();
