<?php
declare(strict_types=1);

/**
 * SIA event codes with descriptions.
 * Format: code => [description, category, address type]
 * Category: alarm, restore, trouble, openclose, test, info, supervision, error
 * Address type: zone, user, area or '' (none)
 */
final class Codes
{
    public const CATEGORIES = [
        'alarm'       => 'Alarm',
        'restore'     => 'Restoral',
        'trouble'     => 'Trouble',
        'openclose'   => 'Arm/Disarm',
        'test'        => 'Test',
        'info'        => 'Info',
        'supervision' => 'Supervision',
        'error'       => 'Protocol error',
    ];

    public const ADDR_LABELS = ['zone' => 'Zone', 'user' => 'User', 'area' => 'Area'];

    public const SIA = [
        'AR' => ['AC power restored', 'restore', 'zone'],
        'AT' => ['AC power failure', 'trouble', 'zone'],
        'BA' => ['Burglary alarm', 'alarm', 'zone'],
        'BB' => ['Burglary zone bypassed', 'info', 'zone'],
        'BC' => ['Burglary alarm cancelled', 'restore', 'zone'],
        'BH' => ['Burglary alarm restored', 'restore', 'zone'],
        'BJ' => ['Burglary trouble restored', 'restore', 'zone'],
        'BR' => ['Burglary restoral', 'restore', 'zone'],
        'BS' => ['Burglary supervisory', 'trouble', 'zone'],
        'BT' => ['Burglary zone trouble', 'trouble', 'zone'],
        'BU' => ['Burglary zone unbypassed', 'info', 'zone'],
        'BV' => ['Verified burglary alarm', 'alarm', 'zone'],
        'BX' => ['Burglary test', 'test', 'zone'],
        'CA' => ['Automatic arming', 'openclose', 'area'],
        'CB' => ['Armed', 'openclose', 'user'],
        'CF' => ['Forced arming', 'openclose', 'user'],
        'CG' => ['Area armed', 'openclose', 'area'],
        'CI' => ['Failed to arm', 'trouble', 'area'],
        'CJ' => ['Late to arm', 'openclose', 'user'],
        'CK' => ['Early arming', 'openclose', 'user'],
        'CL' => ['Armed', 'openclose', 'user'],
        'CP' => ['Automatic arming', 'openclose', 'user'],
        'CQ' => ['Remote arming', 'openclose', 'user'],
        'CR' => ['Recent arming after alarm', 'openclose', 'user'],
        'CS' => ['Armed by keyswitch', 'openclose', 'zone'],
        'CT' => ['Late to disarm', 'openclose', 'area'],
        'DC' => ['Door closed', 'info', 'zone'],
        'DD' => ['Access denied', 'info', 'zone'],
        'DF' => ['Door forced', 'alarm', 'zone'],
        'DG' => ['Access granted', 'info', 'zone'],
        'DK' => ['Access lockout', 'info', 'zone'],
        'DO' => ['Door opened', 'info', 'zone'],
        'EA' => ['Exit alarm', 'alarm', 'zone'],
        'FA' => ['Fire alarm', 'alarm', 'zone'],
        'FB' => ['Fire zone bypassed', 'info', 'zone'],
        'FH' => ['Fire alarm restored', 'restore', 'zone'],
        'FJ' => ['Fire trouble restored', 'restore', 'zone'],
        'FR' => ['Fire restoral', 'restore', 'zone'],
        'FS' => ['Fire supervisory', 'trouble', 'zone'],
        'FT' => ['Fire zone trouble', 'trouble', 'zone'],
        'FU' => ['Fire zone unbypassed', 'info', 'zone'],
        'FX' => ['Fire test', 'test', 'zone'],
        'GA' => ['Gas alarm', 'alarm', 'zone'],
        'GH' => ['Gas alarm restored', 'restore', 'zone'],
        'GT' => ['Gas trouble', 'trouble', 'zone'],
        'HA' => ['Holdup alarm', 'alarm', 'zone'],
        'HH' => ['Holdup alarm restored', 'restore', 'zone'],
        'JA' => ['Wrong code (tamper)', 'alarm', 'zone'],
        'JL' => ['Event log almost full', 'trouble', ''],
        'JT' => ['Time changed', 'info', 'user'],
        'KA' => ['Heat alarm', 'alarm', 'zone'],
        'KH' => ['Heat alarm restored', 'restore', 'zone'],
        'LB' => ['Local programming begin', 'info', 'user'],
        'LR' => ['Phone line restored', 'restore', 'zone'],
        'LS' => ['Local programming success', 'info', 'user'],
        'LT' => ['Phone line trouble', 'trouble', 'zone'],
        'LU' => ['Local programming failed', 'trouble', 'user'],
        'LX' => ['Local programming ended', 'info', 'user'],
        'MA' => ['Medical alarm', 'alarm', 'zone'],
        'MH' => ['Medical alarm restored', 'restore', 'zone'],
        'NC' => ['Armed night/perimeter', 'openclose', 'user'],
        'NE' => ['Armed night/perimeter', 'openclose', 'user'],
        'NF' => ['Forced night/perimeter arming', 'openclose', 'user'],
        'NL' => ['Armed night/perimeter', 'openclose', 'user'],
        'NO' => ['Disarmed night/perimeter', 'openclose', 'user'],
        'NP' => ['Disarmed night/perimeter', 'openclose', 'user'],
        'OA' => ['Automatic disarming', 'openclose', 'area'],
        'OB' => ['Disarmed', 'openclose', 'user'],
        'OG' => ['Area disarmed', 'openclose', 'area'],
        'OP' => ['Disarmed', 'openclose', 'user'],
        'OQ' => ['Remote disarming', 'openclose', 'user'],
        'OR' => ['Disarmed after alarm', 'openclose', 'user'],
        'OS' => ['Disarmed by keyswitch', 'openclose', 'zone'],
        'PA' => ['Panic alarm', 'alarm', 'zone'],
        'PH' => ['Panic alarm restored', 'restore', 'zone'],
        'QA' => ['Emergency alarm', 'alarm', 'zone'],
        'QH' => ['Emergency alarm restored', 'restore', 'zone'],
        'RB' => ['Remote programming begin', 'info', ''],
        'RP' => ['Automatic test (periodic)', 'test', ''],
        'RR' => ['Power up', 'info', ''],
        'RS' => ['Remote programming success', 'info', ''],
        'RX' => ['Manual test', 'test', 'user'],
        'TA' => ['Tamper alarm', 'alarm', 'zone'],
        'TE' => ['Test mode end', 'test', 'user'],
        'TR' => ['Tamper restored', 'restore', 'zone'],
        'TS' => ['Test mode start', 'test', 'user'],
        'UA' => ['Untyped alarm', 'alarm', 'zone'],
        'UR' => ['Untyped alarm restored', 'restore', 'zone'],
        'UT' => ['Untyped trouble', 'trouble', 'zone'],
        'WA' => ['Water alarm', 'alarm', 'zone'],
        'WH' => ['Water alarm restored', 'restore', 'zone'],
        'XH' => ['RF interference restored', 'restore', 'zone'],
        'XQ' => ['RF interference', 'trouble', 'zone'],
        'XR' => ['Wireless device battery restored', 'restore', 'zone'],
        'XT' => ['Wireless device low battery', 'trouble', 'zone'],
        'YC' => ['Communication failure', 'trouble', ''],
        'YK' => ['Communication restored', 'restore', ''],
        'YM' => ['System battery missing', 'trouble', ''],
        'YR' => ['System battery restored', 'restore', ''],
        'YS' => ['Communication trouble', 'trouble', ''],
        'YT' => ['System battery low', 'trouble', ''],
        'YX' => ['Service required', 'trouble', ''],
        'ZA' => ['Freeze alarm', 'alarm', 'zone'],
        'ZH' => ['Freeze alarm restored', 'restore', 'zone'],
    ];

    /** Internal events created by the receiver itself. */
    public const INTERNAL = [
        'SUPV_LOST' => ['Periodic test missing - no message within expected time', 'supervision', ''],
        'SUPV_OK'   => ['Supervision restored - transmitter is reporting again', 'restore', ''],
        'TEST'      => ['Test notification', 'test', ''],
    ];

    /** Rule presets: label => SIA code patterns. */
    public const PRESETS = [
        'Burglary'                => 'BA,BV',
        'Fire'                    => 'FA',
        'Holdup/panic'            => 'HA,PA',
        'Medical/emergency'       => 'MA,QA',
        'Tamper'                  => 'TA,JA,SM',
        'Water/gas/temp'          => 'WA,GA,KA,ZA',
        'Trouble'                 => 'AT,BT,FT,GT,LT,UT,XL,XT,XQ,YC,YM,YP,YS,YT,YW,YX,PF,CI',
        'Restorals'               => 'AR,BH,BR,FH,FR,GH,HH,KH,MH,PH,QH,TR,UR,WH,ZH,XC,XR,YQ,YR,YK,YY,YZ,UJ,PO',
        'Arm/disarm'              => 'OP,CL,OG,CG,OA,CA,OB,CB,OR,CR',
        'Night mode'              => 'NL,NC,NE,NF,NP,NO',
        'Camera AI'               => 'VM,VH,VP,VC,VL',
        'Test'                    => 'RP,RX',
        'Transmitter supervision' => 'SUPV_LOST,SUPV_OK',
    ];

    /**
     * Code lists: 'generic' plus every lib/profiles/<name>.php file.
     * A list has a label, an optional source and a 'sia' table with entries
     * [description, category, address type].
     *
     * @return array<string,array{label:string,source?:string,sia:array}>
     */
    public static function profiles(): array
    {
        static $profiles = null;
        if ($profiles === null) {
            $profiles = ['generic' => ['label' => 'Standard SIA', 'sia' => []]];
            foreach (glob(__DIR__ . '/profiles/*.php') ?: [] as $file) {
                $profiles[basename($file, '.php')] = require $file;
            }
        }
        return $profiles;
    }

    /** Profile label including the source, e.g. "Ajax Hub (OS Malevich 2.43)". */
    public static function profileLabel(string $name): string
    {
        $p = self::profiles()[$name] ?? self::profiles()['generic'];
        return $p['label'] . (isset($p['source']) ? ' (' . $p['source'] . ')' : '');
    }

    /** The default code list, used for new transmitters and unknown accounts. */
    public static function defaultProfile(): string
    {
        $d = Settings::get('default_profile');
        return isset(self::profiles()[$d]) ? $d : 'generic';
    }

    /** Pseudo transmitter that applies the default code list to unknown accounts. */
    public static function unknownTransmitter(): array
    {
        return ['profile' => self::defaultProfile(), 'code_overrides' => ''];
    }

    /** Looks up a SIA code: transmitter overrides, then code list, then the standard table. */
    private static function lookup(string $code, ?array $tx): ?array
    {
        if ($tx !== null) {
            $own = self::parseOverrides((string) ($tx['code_overrides'] ?? ''))['codes'][$code] ?? null;
            if ($own !== null) {
                return $own;
            }
            $prof = self::profiles()[$tx['profile'] ?? 'generic']['sia'][$code] ?? null;
            if ($prof !== null) {
                return $prof;
            }
        }
        return self::SIA[$code] ?? null;
    }

    /**
     * Parses a transmitter's custom codes. One code per line:
     *   CODE | Description | category | address type
     * CODE is a two-letter SIA code. Category defaults to info and address type
     * to zone. Lines starting with # are comments.
     *
     * @return array{codes:array<string,array{0:string,1:string,2:string}>,errors:list<string>}
     */
    public static function parseOverrides(string $text): array
    {
        static $cache = [];
        if (isset($cache[$text])) {
            return $cache[$text];
        }
        $out = ['codes' => [], 'errors' => []];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $code = strtoupper($parts[0]);
            $desc = $parts[1] ?? '';
            $cat = strtolower($parts[2] ?? '') ?: 'info';
            $addr = strtolower($parts[3] ?? 'zone');
            $addr = $addr === 'none' ? '' : $addr;
            $n = $i + 1;
            if (!preg_match('/^[A-Z]{2}$/', $code)) {
                $out['errors'][] = "Line $n: \"$code\" is not a SIA code (two letters).";
                continue;
            }
            if ($desc === '') {
                $out['errors'][] = "Line $n: description is missing.";
                continue;
            }
            if (!isset(self::CATEGORIES[$cat]) || $cat === 'error') {
                $out['errors'][] = "Line $n: unknown category \"$cat\".";
                continue;
            }
            if ($addr !== '' && !isset(self::ADDR_LABELS[$addr])) {
                $out['errors'][] = "Line $n: address type must be zone, user, area or none.";
                continue;
            }
            $out['codes'][$code] = [$desc, $cat, $addr];
        }
        return $cache[$text] = $out;
    }

    /** @return array{description:string,category:string,addr_type:string} */
    public static function sia(string $code, ?array $tx = null): array
    {
        [$d, $c, $a] = self::lookup($code, $tx) ?? ['Unknown SIA code ' . $code, 'info', 'zone'];
        return ['description' => $d, 'category' => $c, 'addr_type' => $a];
    }

    public static function internal(string $code): array
    {
        [$d, $c, $a] = self::INTERNAL[$code] ?? [$code, 'info', ''];
        return ['description' => $d, 'category' => $c, 'addr_type' => $a];
    }
}
