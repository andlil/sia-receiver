<?php
declare(strict_types=1);

/** Storing and describing events. */
final class Events
{
    /** Periodic tests / link checks, hidden in the log unless asked for. */
    public const KEEPALIVE_CODES = ['RP', 'NULL'];

    /** SQL condition that excludes periodic tests (alias e). */
    public static function notKeepaliveSql(string $alias = 'e'): string
    {
        return "$alias.code NOT IN ('" . implode("','", self::KEEPALIVE_CODES) . "')";
    }

    /** Median interval in seconds between a transmitter's latest periodic tests, or null. */
    public static function observedTestInterval(int $txId): ?int
    {
        $times = array_map('intval', array_column(Db::all(
            "SELECT received_at FROM events WHERE transmitter_id = ? AND code = 'RP' ORDER BY id DESC LIMIT 21",
            [$txId]
        ), 'received_at'));
        if (count($times) < 3) {
            return null;
        }
        $gaps = [];
        for ($i = 1; $i < count($times); $i++) {
            $gaps[] = $times[$i - 1] - $times[$i];
        }
        sort($gaps);
        return $gaps[intdiv(count($gaps), 2)];
    }

    /** Inserts an event and returns its id. Missing columns get defaults. */
    public static function store(array $e): int
    {
        $e += ['received_at' => time()];
        if (isset($e['extended']) && is_array($e['extended'])) {
            $e['extended'] = json_encode($e['extended'], JSON_UNESCAPED_UNICODE);
        }
        return Db::insert('events', $e);
    }

    /** Creates an internal event (supervision, test) and runs the rules for it. */
    public static function internal(?array $tx, string $code, string $text = ''): int
    {
        $c = Codes::internal($code);
        $id = self::store([
            'transmitter_id' => $tx['id'] ?? null,
            'account'        => $tx['account'] ?? '',
            'protocol'       => 'INTERNAL',
            'code'           => $code,
            'description'    => $c['description'],
            'category'       => $c['category'],
            'text'           => $text,
        ]);
        Rules::dispatch($id);
        return $id;
    }

    public static function get(int $id): ?array
    {
        return Db::one(
            'SELECT e.*, t.name AS transmitter_name FROM events e LEFT JOIN transmitters t ON t.id = e.transmitter_id WHERE e.id = ?',
            [$id]
        );
    }

    /** Returns the name of an area/zone/user, or null. */
    public static function sectionName(?int $txId, string $kind, ?int $number): ?string
    {
        static $cache = [];
        if ($txId === null || $number === null) {
            return null;
        }
        if (!isset($cache[$txId])) {
            $cache[$txId] = [];
            foreach (Db::all('SELECT kind, number, name FROM sections WHERE transmitter_id = ?', [$txId]) as $s) {
                $cache[$txId][$s['kind']][(int) $s['number']] = $s['name'];
            }
        }
        return $cache[$txId][$kind][$number] ?? null;
    }

    /**
     * Human readable location, e.g. "Area 1 (House), Zone 5 (Hallway)".
     *
     * @return array{area:string,address:string,user:string,location:string}
     */
    public static function location(array $ev): array
    {
        $tx = $ev['transmitter_id'] !== null ? (int) $ev['transmitter_id'] : null;
        $fmt = static function (string $kind, $num) use ($tx): string {
            if ($num === null || $num === '') {
                return '';
            }
            $label = Codes::ADDR_LABELS[$kind] ?? ucfirst($kind);
            $name = self::sectionName($tx, $kind, (int) $num);
            return $label . ' ' . $num . ($name !== null ? ' (' . $name . ')' : '');
        };
        $area = $fmt('area', $ev['area']);
        $addr = $ev['addr_type'] !== '' && $ev['addr_type'] !== 'area' ? $fmt($ev['addr_type'], $ev['address']) : '';
        if ($ev['addr_type'] === 'area' && $area === '') {
            $area = $fmt('area', $ev['address']);
        }
        $user = $ev['user_no'] !== null && $ev['addr_type'] !== 'user' ? $fmt('user', $ev['user_no']) : '';
        return [
            'area'     => $area,
            'address'  => $addr,
            'user'     => $user,
            'location' => implode(', ', array_filter([$area, $addr, $user])),
        ];
    }

    /**
     * Position from the DC-09 extended data [X..] (longitude) and [Y..] (latitude),
     * with a Google Maps link. Returns null when the event carries no valid position.
     *
     * @return array{lat:float,lon:float,url:string}|null
     */
    public static function position(array $ev): ?array
    {
        $ext = is_array($ev['extended'] ?? null) ? $ev['extended'] : (json_decode((string) ($ev['extended'] ?? ''), true) ?: []);
        $x = $y = null;
        foreach ($ext as $e) {
            if (($e['id'] ?? '') === 'X') {
                $x = (string) $e['value'];
            } elseif (($e['id'] ?? '') === 'Y') {
                $y = (string) $e['value'];
            }
        }
        if ($x === null || $y === null) {
            return null;
        }
        $lat = self::parseCoordinate($y, true);
        $lon = self::parseCoordinate($x, false);
        if ($lat === null || $lon === null) {
            return null;
        }
        return ['lat' => $lat, 'lon' => $lon, 'url' => self::mapUrl($lat, $lon)];
    }

    public static function mapUrl(float $lat, float $lon): string
    {
        return 'https://www.google.com/maps/search/?api=1&query=' . sprintf('%.6F,%.6F', $lat, $lon);
    }

    /**
     * Parses a coordinate in the formats panels commonly send:
     * "N59.3293", "59.3293N", "-18.0686", "N59 19.758" (degrees + minutes),
     * "59N19.758" (hemisphere between degrees and minutes, as Ajax sends it),
     * "N59.19.45" (degrees.minutes.seconds) and NMEA style "5919.758".
     * A hemisphere letter S or W makes the value negative.
     */
    public static function parseCoordinate(string $v, bool $isLat): ?float
    {
        $v = strtoupper(trim(str_replace(['°', "'", '"', ','], [' ', ' ', ' ', '.'], $v)));
        $sign = 1;
        $hemi = null;
        if (preg_match('/^(\d{1,3})\s*([NSEW])\s*(\d{1,2}(?:\.\d+)?)$/', $v, $m)) {
            // Hemisphere between degrees and minutes, as Ajax sends it: "56N02.9380380", "012E41.2597200".
            [$hemi, $v] = [$m[2], $m[1] . ' ' . $m[3]];
        } elseif (preg_match('/^([NSEW])\s*(.+)$/', $v, $m)) {
            [$hemi, $v] = [$m[1], trim($m[2])];
        } elseif (preg_match('/^(.+?)\s*([NSEW])$/', $v, $m)) {
            [$hemi, $v] = [$m[2], trim($m[1])];
        }
        if ($hemi !== null) {
            if (($isLat && !in_array($hemi, ['N', 'S'], true)) || (!$isLat && !in_array($hemi, ['E', 'W'], true))) {
                return null;
            }
            $sign = in_array($hemi, ['S', 'W'], true) ? -1 : 1;
        }
        if (str_starts_with($v, '-')) {
            $sign = -$sign;
            $v = ltrim(substr($v, 1));
        } elseif (str_starts_with($v, '+')) {
            $v = ltrim(substr($v, 1));
        }
        $max = $isLat ? 90.0 : 180.0;
        if (preg_match('/^(\d{1,3})\s+(\d+(?:\.\d+)?)(?:\s+(\d+(?:\.\d+)?))?$/', $v, $m)) {
            if ((float) $m[2] >= 60 || (float) ($m[3] ?? 0) >= 60) {
                return null;
            }
            $deg = (float) $m[1] + (float) $m[2] / 60 + (float) ($m[3] ?? 0) / 3600;    // D M[.m] [S]
        } elseif (preg_match('/^(\d{1,3})\.(\d{1,2})\.(\d{1,2}(?:\.\d+)?)$/', $v, $m)) {
            if ((float) $m[2] >= 60 || (float) $m[3] >= 60) {
                return null;
            }
            $deg = (float) $m[1] + (float) $m[2] / 60 + (float) $m[3] / 3600;          // D.M.S
        } elseif (preg_match('/^\d+(?:\.\d+)?$/', $v)) {
            $deg = (float) $v;
            if ($deg > $max && preg_match('/^(\d{1,3})(\d{2}(?:\.\d+)?)$/', $v, $m)) {
                if ((float) $m[2] >= 60) {
                    return null;
                }
                $deg = (float) $m[1] + (float) $m[2] / 60;                              // NMEA DDMM.mmm
            }
        } else {
            return null;
        }
        if ($deg > $max) {
            return null;
        }
        return round($sign * $deg, 6);
    }
}
