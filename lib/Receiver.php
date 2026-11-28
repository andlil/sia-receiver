<?php
declare(strict_types=1);

/**
 * Protocol handling for one incoming DC-09 message, independent of the socket layer.
 * handle() returns the complete response frame (ACK/NAK/DUH) to send back.
 */
final class Receiver
{
    // Contact ID (ADM-CID) is deliberately not supported and is answered with DUH.
    private const SUPPORTED = ['SIA-DCS', 'NULL'];

    public function handle(string $raw, string $ip, string $transport): string
    {
        $now = time();
        $raw = trim($raw, "\n\r\0 ");
        $base = ['received_at' => $now, 'raw' => $raw, 'remote_ip' => $ip, 'transport' => $transport];

        try {
            $h = Sia::parseFrame($raw);
        } catch (SiaException $e) {
            $this->logError($base, null, null, $e);
            return $e->reply === 'NAK' ? Sia::buildNak() : Sia::buildDuh(null);
        }

        $base += [
            'account'     => $h['account'],
            'protocol'    => $h['type'],
            'encrypted'   => $h['encrypted'] ? 1 : 0,
            'seq'         => $h['seq'],
            'receiver_no' => $h['receiver'],
            'line_no'     => $h['line'],
        ];
        $tx = $h['account'] !== '' ? Db::one('SELECT * FROM transmitters WHERE account = ?', [$h['account']]) : null;
        $key = null;

        try {
            if (!in_array($h['type'], self::SUPPORTED, true)) {
                throw new SiaException('Unsupported message type "' . $h['type'] . '"');
            }
            if ($tx !== null && !$tx['enabled']) {
                throw new SiaException('Transmitter is disabled');
            }
            if ($tx === null && Settings::get('allow_unknown') !== '1') {
                throw new SiaException('Unknown account #' . ($h['account'] !== '' ? $h['account'] : '(none)'));
            }
            if ($h['encrypted']) {
                if ($tx === null || $tx['key_format'] === 'none' || $tx['enc_key'] === '') {
                    throw new SiaException('Encrypted message but no key is configured');
                }
                try {
                    $key = Sia::keyBytes($tx['key_format'], $tx['enc_key']);
                } catch (InvalidArgumentException $e) {
                    throw new SiaException('Invalid key configured: ' . $e->getMessage());
                }
                $content = Sia::decrypt($h['payload'], $key);
            } else {
                if ($tx !== null && $tx['require_encryption']) {
                    throw new SiaException('Unencrypted message rejected (encryption required)');
                }
                $content = $h['payload'];
            }
            $c = Sia::parseContent($content);

            if ($h['encrypted'] || Settings::get('ts_check_unencrypted') === '1') {
                if ($c['timestamp'] === null) {
                    if ($h['encrypted']) {
                        throw new SiaException('Timestamp missing in encrypted message', 'NAK');
                    }
                } else {
                    $diff = $c['timestamp'] - $now;
                    if ($diff > Settings::int('ts_future') || $diff < -Settings::int('ts_past')) {
                        throw new SiaException(sprintf('Timestamp outside allowed window (%+d s)', $diff), 'NAK');
                    }
                }
            }
        } catch (SiaException $e) {
            $this->logError($base, $tx, $h, $e);
            return $e->reply === 'NAK' ? Sia::buildNak() : Sia::buildDuh($h);
        }

        $base['event_time'] = $c['timestamp'];
        $base['extended'] = $c['ext'];
        $base['transmitter_id'] = $tx['id'] ?? null;
        $base['response'] = 'ACK';

        // Retransmissions (same sequence number and content) are acknowledged but not logged again.
        $hash = sha1($h['type'] . '|' . $c['data'] . '|' . json_encode($c['ext']));
        $duplicate = $tx !== null && $tx['last_seq'] === $h['seq'] && $tx['last_hash'] === $hash
            && $now - (int) $tx['last_seen'] < 120;

        if ($tx !== null) {
            Db::q(
                "UPDATE transmitters SET last_seen = ?, last_ip = ?, last_seq = ?, last_hash = ?,
                 supervision_state = CASE WHEN supervision_state = 'lost' THEN 'lost' ELSE 'ok' END WHERE id = ?",
                [$now, $ip, $h['seq'], $hash, $tx['id']]
            );
            if ($tx['supervision_state'] === 'lost') {
                Db::q("UPDATE transmitters SET supervision_state = 'ok' WHERE id = ?", [$tx['id']]);
                Events::internal($tx, 'SUPV_OK');
            }
        }

        if (!$duplicate) {
            foreach ($this->buildEvents($h, $c, $tx ?? Codes::unknownTransmitter()) as $ev) {
                $id = Events::store($base + $ev);
                Rules::dispatch($id);
            }
        }
        return Sia::buildAck($h, $key);
    }

    /** Converts message data into one or more event rows. */
    private function buildEvents(array $h, array $c, ?array $tx): array
    {
        if ($h['type'] === 'NULL') {
            return Settings::get('log_null') === '1'
                ? [['code' => 'NULL', 'description' => 'Link test (NULL)', 'category' => 'supervision']]
                : [];
        }
        // SIA-DCS
        $rows = [];
        foreach (Sia::parseSiaEvents($c['data']) as $s) {
            $d = Codes::sia($s['code'], $tx);
            $rows[] = [
                'code'        => $s['code'],
                'area'        => $s['area'],
                'address'     => $s['address'],
                'addr_type'   => $d['addr_type'],
                'user_no'     => $s['user'],
                'text'        => $s['text'],
                'description' => $d['description'],
                'category'    => $d['category'],
            ];
        }
        if ($rows === []) {
            $rows[] = ['description' => 'Unparsed SIA data', 'category' => 'info', 'text' => $c['data']];
        }
        return $rows;
    }

    private function logError(array $base, ?array $tx, ?array $h, SiaException $e): void
    {
        Events::store($base + [
            'transmitter_id' => $tx['id'] ?? null,
            'protocol'       => $h['type'] ?? 'INVALID',
            'description'    => 'Message rejected',
            'category'       => 'error',
            'error'          => $e->getMessage(),
            'response'       => $e->reply,
        ]);
    }
}
