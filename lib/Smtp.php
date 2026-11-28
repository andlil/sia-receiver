<?php
declare(strict_types=1);

/** Small SMTP client (STARTTLS/SSL, AUTH LOGIN). Falls back to mail() if no host is set. */
final class Smtp
{
    /** @var resource */
    private $sock;

    public static function send(string $to, string $subject, string $body): string
    {
        $s = Settings::all();
        $from = $s['smtp_from'] !== '' ? $s['smtp_from'] : 'sia-receiver@' . (gethostname() ?: 'localhost');
        $recipients = array_values(array_filter(array_map('trim', preg_split('/[,;]/', $to))));
        if ($recipients === []) {
            throw new RuntimeException('No recipient');
        }
        $headers = [
            'From: ' . $from,
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@sia-receiver>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encBody = chunk_split(base64_encode($body));

        if ($s['smtp_host'] === '') {
            if (!mail(implode(', ', $recipients), $encSubject, $encBody, implode("\r\n", $headers))) {
                throw new RuntimeException('mail() failed');
            }
            return 'sent with mail()';
        }

        $c = new self();
        $c->connect($s);
        $c->cmd('MAIL FROM:<' . self::addr($from) . '>', 250);
        foreach ($recipients as $r) {
            $c->cmd('RCPT TO:<' . self::addr($r) . '>', [250, 251]);
        }
        $c->cmd('DATA', 354);
        $msg = implode("\r\n", array_merge($headers, ['To: ' . implode(', ', $recipients), 'Subject: ' . $encSubject]))
            . "\r\n\r\n" . $encBody . "\r\n.";
        $reply = $c->cmd($msg, 250);
        $c->cmd('QUIT', 221);
        return trim($reply);
    }

    private static function addr(string $a): string
    {
        return preg_match('/<([^>]+)>/', $a, $m) ? $m[1] : trim($a);
    }

    private function connect(array $s): void
    {
        $secure = $s['smtp_secure'];
        $host = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $s['smtp_host'] . ':' . (int) $s['smtp_port'];
        $sock = @stream_socket_client($host, $errno, $errstr, 15);
        if ($sock === false) {
            throw new RuntimeException("SMTP connection failed: $errstr ($errno)");
        }
        stream_set_timeout($sock, 20);
        $this->sock = $sock;
        $this->read(220);
        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        $this->cmd($ehlo, 250);
        if ($secure === 'tls') {
            $this->cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed');
            }
            $this->cmd($ehlo, 250);
        }
        if ($s['smtp_user'] !== '') {
            $this->cmd('AUTH LOGIN', 334);
            $this->cmd(base64_encode($s['smtp_user']), 334);
            $this->cmd(base64_encode($s['smtp_pass']), 235);
        }
    }

    private function cmd(string $line, int|array $expect): string
    {
        fwrite($this->sock, $line . "\r\n");
        return $this->read($expect);
    }

    private function read(int|array $expect): string
    {
        $resp = '';
        while (($l = fgets($this->sock, 1024)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, (array) $expect, true)) {
            throw new RuntimeException('SMTP error: ' . trim($resp));
        }
        return $resp;
    }
}
