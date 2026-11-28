<?php
declare(strict_types=1);

/**
 * Error while parsing a DC-09 message. $reply tells which response the
 * receiver should send: NAK (CRC/length/timestamp) or DUH (not understood).
 */
final class SiaException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reply = 'DUH')
    {
        parent::__construct($message);
    }
}

/**
 * ANSI/SIA DC-09 – Internet Protocol Event Reporting.
 *
 * Frame format:
 *   <LF><crc><0LLL><"id"><seq><Rrcvr><Lpref><#acct>[<data>][<x-data>]<timestamp><CR>
 *
 * - crc:  CRC-16/ARC (poly 0x8005, reflected 0xA001, init 0) as 4 hex chars,
 *         calculated from the first quote up to the character before <CR>.
 * - 0LLL: '0' + length of the same part as 3 hex chars.
 * - id:   "SIA-DCS", "NULL", "ACK", "NAK", "DUH" (prefix '*' = encrypted).
 * - Encrypted content: everything after '[' is AES-CBC (128/192/256, IV = 0) as hex,
 *   plaintext = <pad>|<data>][<x-data>]<timestamp>, length a multiple of 16.
 * - Timestamp: _HH:MM:SS,MM-DD-YYYY in UTC (mandatory when encrypted).
 */
final class Sia
{
    public const LF = "\n";
    public const CR = "\r";

    /** Known extended data fields (x-data). */
    public const EXT_LABELS = [
        'X' => 'Longitude',
        'Y' => 'Latitude',
        'Z' => 'Altitude',
        'M' => 'MAC address',
        'V' => 'Verification (audio/video)',
        'H' => 'Event time (transmitter)',
        'I' => 'Alarm text',
        'P' => 'Programming data',
        'S' => 'Site information',
        'K' => 'Key change',
    ];

    public static function crc16(string $data): int
    {
        $crc = 0;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]);
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 1) ? (($crc >> 1) ^ 0xA001) : ($crc >> 1);
            }
        }
        return $crc;
    }

    /** Wraps a message body with LF, CRC, length and CR. */
    public static function frame(string $body): string
    {
        return self::LF . sprintf('%04X', self::crc16($body)) . '0' . sprintf('%03X', strlen($body)) . $body . self::CR;
    }

    /**
     * Parses the frame and header. Throws SiaException on error.
     *
     * @return array{encrypted:bool,type:string,seq:string,receiver:string,line:string,account:string,payload:string,body:string}
     */
    public static function parseFrame(string $raw): array
    {
        $raw = trim($raw, "\n\r\0 ");
        if (!preg_match('/^([0-9A-Fa-f]{4})([0-9A-Fa-f]{4})(".*)$/s', $raw, $m)) {
            throw new SiaException('Invalid frame (CRC/length missing)', 'NAK');
        }
        $body = $m[3];
        $declared = hexdec(substr($m[2], 1));
        if ($declared !== strlen($body)) {
            throw new SiaException(sprintf('Length mismatch: declared %d, actual %d', $declared, strlen($body)), 'NAK');
        }
        $crc = hexdec($m[1]);
        $calc = self::crc16($body);
        if ($crc !== $calc) {
            throw new SiaException(sprintf('CRC error: declared %04X, calculated %04X', $crc, $calc), 'NAK');
        }
        if (!preg_match('/^"(\*?)([A-Z0-9\-]+)"(\d{4})(R[0-9A-Fa-f]{1,6})?(L[0-9A-Fa-f]{1,6})?(?:#([0-9A-Fa-f]{1,16}))?\[(.*)$/s', $body, $h)) {
            throw new SiaException('Invalid message header', 'DUH');
        }
        return [
            'encrypted' => $h[1] === '*',
            'type'      => $h[2],
            'seq'       => $h[3],
            'receiver'  => strtoupper($h[4]),
            'line'      => strtoupper($h[5]),
            'account'   => strtoupper($h[6]),
            'payload'   => $h[7],
            'body'      => $body,
        ];
    }

    /** Validates a key (HEX or ASCII) and converts it to binary. */
    public static function keyBytes(string $format, string $key): string
    {
        if ($format === 'hex') {
            $k = preg_replace('/\s+/', '', $key);
            if (!preg_match('/^[0-9A-Fa-f]+$/', $k) || !in_array(strlen($k), [32, 48, 64], true)) {
                throw new InvalidArgumentException('A HEX key must be 32, 48 or 64 hex characters (AES-128/192/256).');
            }
            return hex2bin($k);
        }
        if ($format === 'ascii') {
            if (!in_array(strlen($key), [16, 24, 32], true)) {
                throw new InvalidArgumentException('An ASCII key must be 16, 24 or 32 characters (AES-128/192/256).');
            }
            return $key;
        }
        throw new InvalidArgumentException('No key given.');
    }

    private static function cipher(string $key): string
    {
        return 'aes-' . (strlen($key) * 8) . '-cbc';
    }

    /** Decrypts the hex content and returns the plaintext after <pad>|. */
    public static function decrypt(string $hex, string $key): string
    {
        $hex = trim($hex);
        if ($hex === '' || !ctype_xdigit($hex) || strlen($hex) % 32 !== 0) {
            throw new SiaException('Encrypted content has an invalid format', 'DUH');
        }
        $plain = openssl_decrypt(hex2bin($hex), self::cipher($key), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
        $p = $plain === false ? false : strpos($plain, '|');
        if ($p === false || !str_contains(substr($plain, $p), ']')) {
            throw new SiaException('Decryption failed (wrong key?)', 'DUH');
        }
        return substr($plain, $p + 1);
    }

    /** Encrypts $plain (must start with '|') with random padding. Returns hex. */
    public static function encrypt(string $plain, string $key): string
    {
        $padLen = 16 - (strlen($plain) % 16);
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $pad = '';
        for ($i = 0; $i < $padLen; $i++) {
            $pad .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $enc = openssl_encrypt($pad . $plain, self::cipher($key), $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
        return strtoupper(bin2hex($enc));
    }

    /**
     * Splits the content (after '[' and any decryption) into data, x-data and timestamp.
     *
     * @return array{data:string,data_account:?string,ext:list<array{id:string,value:string}>,timestamp:?int}
     */
    public static function parseContent(string $content): array
    {
        $end = strpos($content, ']');
        if ($end === false) {
            throw new SiaException('Data is missing closing ]', 'DUH');
        }
        $data = substr($content, 0, $end);
        $rest = substr($content, $end + 1);

        $ext = [];
        while ($rest !== '' && $rest[0] === '[') {
            $e = strpos($rest, ']');
            if ($e === false) {
                break;
            }
            $blk = substr($rest, 1, $e - 1);
            if ($blk !== '') {
                $ext[] = ['id' => $blk[0], 'value' => substr($blk, 1)];
            }
            $rest = substr($rest, $e + 1);
        }

        $ts = null;
        if (preg_match('/_(\d{2}):(\d{2}):(\d{2}),(\d{2})-(\d{2})-(\d{4})/', $rest, $m)) {
            $ts = gmmktime((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6]);
        }

        $acct = null;
        if (preg_match('/^#?([0-9A-Fa-f]{1,16})\|(.*)$/s', $data, $m)) {
            $acct = strtoupper($m[1]);
            $data = $m[2];
        }
        return ['data' => $data, 'data_account' => $acct, 'ext' => $ext, 'timestamp' => $ts];
    }

    /**
     * Parses SIA DC-03 data, e.g. "Nri1/BA001/BA002" or "Nid12ri1OP".
     *
     * @return list<array{code:string,address:?int,area:?int,user:?int,text:string,modifiers:array<string,string>}>
     */
    public static function parseSiaEvents(string $data): array
    {
        $data = trim($data);
        if (strlen($data) > 1 && ($data[0] === 'N' || $data[0] === 'O') && !ctype_upper($data[1])) {
            $data = substr($data, 1);
        } elseif (strlen($data) > 2 && $data[0] === 'N' && ctype_upper($data[1]) && ctype_upper($data[2])) {
            $data = substr($data, 1); // "NBA01"
        }
        $events = [];
        $ctx = [];
        foreach (explode('/', $data) as $tok) {
            $text = '';
            if (preg_match('/\^([^\^]*)\^?/', $tok, $tm)) {
                $text = trim($tm[1]);
                $tok = str_replace($tm[0], '', $tok);
            }
            while ($tok !== '') {
                if (preg_match('/^([a-z]{2})([0-9:\-.]*)/', $tok, $m)) {
                    $ctx[$m[1]] = trim($m[2]);
                    $tok = substr($tok, strlen($m[0]));
                    continue;
                }
                if (preg_match('/^([A-Z]{2})(\d*)/', $tok, $m)) {
                    $events[] = [
                        'code'      => $m[1],
                        'address'   => $m[2] === '' ? null : (int) $m[2],
                        'area'      => isset($ctx['ri']) && $ctx['ri'] !== '' ? (int) $ctx['ri'] : null,
                        'user'      => isset($ctx['id']) && $ctx['id'] !== '' ? (int) $ctx['id'] : null,
                        'text'      => $text,
                        'modifiers' => $ctx,
                    ];
                    $tok = substr($tok, strlen($m[0]));
                    continue;
                }
                $tok = substr($tok, 1); // unknown character - skip
            }
        }
        return $events;
    }

    public static function timestamp(?int $t = null): string
    {
        return '_' . gmdate('H:i:s,m-d-Y', $t ?? time());
    }

    /** ACK for a received message (encrypted if the original was encrypted). */
    public static function buildAck(array $h, ?string $key): string
    {
        $body = '"' . ($h['encrypted'] ? '*' : '') . 'ACK"' . $h['seq'] . $h['receiver'] . ($h['line'] !== '' ? $h['line'] : 'L0')
            . ($h['account'] !== '' ? '#' . $h['account'] : '') . '[';
        $body .= ($h['encrypted'] && $key !== null) ? self::encrypt('|]' . self::timestamp(), $key) : ']';
        return self::frame($body);
    }

    /** NAK - sent unencrypted with the receiver's time so the transmitter can resync. */
    public static function buildNak(): string
    {
        return self::frame('"NAK"0000R0L0A0[]' . self::timestamp());
    }

    /** DUH - the receiver does not understand / cannot handle the message. */
    public static function buildDuh(?array $h): string
    {
        if ($h === null) {
            return self::frame('"DUH"0000R0L0A0[]');
        }
        return self::frame('"DUH"' . $h['seq'] . $h['receiver'] . ($h['line'] !== '' ? $h['line'] : 'L0')
            . ($h['account'] !== '' ? '#' . $h['account'] : '') . '[]');
    }

    /**
     * Builds a message the way an alarm transmitter would (used by test tools).
     *
     * @param array<string,string> $ext x-data, e.g. ['X' => 'E18.06', 'Y' => 'N59.33']
     */
    public static function buildMessage(
        string $type,
        int $seq,
        string $account,
        string $data,
        ?string $key = null,
        array $ext = [],
        ?int $ts = null,
        string $receiver = 'R0',
        string $line = 'L0'
    ): string {
        $content = ($data === '' ? '' : '#' . $account . '|' . $data) . ']';
        foreach ($ext as $id => $v) {
            $content .= '[' . $id . $v . ']';
        }
        $content .= self::timestamp($ts);
        $body = '"' . ($key !== null ? '*' : '') . $type . '"' . sprintf('%04d', $seq) . $receiver . $line . '#' . $account . '[';
        $body .= $key !== null ? self::encrypt('|' . $content, $key) : $content;
        return self::frame($body);
    }
}
