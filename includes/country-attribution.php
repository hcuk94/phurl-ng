<?php
declare(strict_types=1);

// Canonicalize an IP address for exact comparisons (including mapped IPv4).
// This helper never stores the address.
function phurl_country_peer(mixed $value): ?string {
    if (!is_string($value) || strlen($value)>45 || filter_var($value,FILTER_VALIDATE_IP)===false) { return null; }
    $packed=inet_pton($value);
    if ($packed===false) { return null; }
    if (strlen($packed)===16 && substr($packed,0,12)===str_repeat("\0",10)."\xff\xff") { $packed=substr($packed,12); }
    if ($packed===str_repeat("\0",strlen($packed))) { return null; }
    return bin2hex($packed);
}

function phurl_country_proxy_peers(string $mode, string $configuration): array {
    if (!in_array($mode,['offline_proxy','local_mmdb'],true) || $configuration==='' || strlen($configuration)>1024) { return []; }
    $entries=explode(',',$configuration);
    if (count($entries)>16) { return []; }
    $peers=[];
    foreach ($entries as $entry) {
        $peer=phurl_country_peer(trim($entry,' '));
        if ($peer===null) { return []; } // A malformed trust list grants no trust.
        $peers[]=$peer;
    }
    return array_values(array_unique($peers));
}

function phurl_country_code(mixed $value): ?string {
    // ISO 3166-1 alpha-2 assignments (plus XK, commonly used for Kosovo).
    // Refuse unknown/reserved/provider sentinel values and combined headers.
    static $codes=null;
    if ($codes===null) { $codes=array_fill_keys(explode(' ','AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW'),true); }
    if (!is_string($value) || strlen($value)!==2 || !isset($codes[$value])) { return null; }
    return $value;
}

function phurl_proxy_country(array $server, string $mode, string $configuration): string {
    $peers=$mode==='offline_proxy' ? phurl_country_proxy_peers($mode,$configuration) : [];
    $source=phurl_country_peer($server['REMOTE_ADDR']??null);
    if ($source===null || !in_array($source,$peers,true)) { return 'Unknown'; }
    return phurl_country_code($server['HTTP_X_PHURL_COUNTRY']??null)??'Unknown';
}

// Resolve only the immediate transport IP unless exact proxy peers are opted in.
// A trusted proxy must append/replace X-Forwarded-For, or overwrite the chosen
// single-IP header. All other client-supplied forwarding headers are ignored.
function phurl_country_client_ip(array $server, string $configuration, string $header): ?string {
    $remote=phurl_country_peer($server['REMOTE_ADDR']??null);
    if ($remote===null) { return null; }
    $peers=phurl_country_proxy_peers('local_mmdb',$configuration);
    if ($configuration!=='' && $peers===[]) { return null; }
    if (!in_array($remote,$peers,true)) { return inet_ntop(hex2bin($remote))?:null; }
    if (!in_array($header,['x-forwarded-for','x-real-ip','cf-connecting-ip'],true)) { return null; }
    $key='HTTP_'.strtoupper(str_replace('-','_',$header));
    $value=$server[$key]??null;
    if (!is_string($value) || $value==='' || strlen($value)>1024) { return null; }
    $parts=explode(',',$value);
    if (count($parts)>16 || ($header!=='x-forwarded-for' && count($parts)!==1)) { return null; }
    $addresses=[];
    foreach ($parts as $part) {
        $address=phurl_country_peer(trim($part,' '));
        if ($address===null) { return null; }
        $addresses[]=$address;
    }
    foreach (array_reverse($addresses) as $address) {
        if (!in_array($address,$peers,true)) { return inet_ntop(hex2bin($address))?:null; }
    }
    return null;
}

function phurl_country_database_path(string $path): ?string {
    // Configuration is operator controlled; only ordinary local files are allowed.
    if ($path==='' || strlen($path)>4096 || str_contains($path,"://") || str_contains($path,"\0")) { return null; }
    if (!str_starts_with($path,'/') && !preg_match('~^[A-Za-z]:[\\\\/]~D',$path)) { return null; }
    $real=realpath($path);
    if ($real===false || !is_file($real) || !is_readable($real)) { return null; }
    $size=filesize($real);
    return $size!==false && $size>0 && $size<=256*1024*1024 ? $real : null;
}

function phurl_country_reader_available(): bool {
    if (!class_exists(\MaxMind\Db\Reader::class)) {
        foreach (['/opt/phurl/vendor/autoload.php',dirname(__DIR__).'/vendor/autoload.php'] as $autoload) {
            if (is_file($autoload)) { require_once $autoload; break; }
        }
    }
    return class_exists(\MaxMind\Db\Reader::class);
}

function phurl_local_country(array $server, string $database, string $peers, string $header='x-forwarded-for'): string {
    $ip=phurl_country_client_ip($server,$peers,$header);
    if ($ip===null || filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)===false) { return 'Unknown'; }
    try {
        $path=phurl_country_database_path($database);
        if ($path===null || !phurl_country_reader_available()) { return 'Unknown'; }
        $reader=new \MaxMind\Db\Reader($path);
        try {
            $record=$reader->get($ip);
            if (!is_array($record)) { return 'Unknown'; }
            return phurl_country_code($record['country']['iso_code']??null)??'Unknown';
        } finally { $reader->close(); }
    } catch (\Throwable) {
        // Keep redirects available. Do not log visitor addresses, records or paths.
        return 'Unknown';
    }
}

function phurl_country_attribution_enabled(): bool {
    $mode=getenv('PHURL_COUNTRY_SOURCE')?:'';
    $peers=getenv('PHURL_COUNTRY_TRUSTED_PEERS')?:'';
    if ($mode==='local_mmdb') {
        try {
            return ($peers==='' || phurl_country_proxy_peers($mode,$peers)!==[])
                && phurl_country_database_path(getenv('PHURL_COUNTRY_DB')?:'')!==null
                && phurl_country_reader_available();
        } catch (\Throwable) { return false; }
    }
    return phurl_country_proxy_peers($mode,$peers)!==[];
}

function phurl_click_country(array $server): string {
    $mode=getenv('PHURL_COUNTRY_SOURCE')?:'';
    $peers=getenv('PHURL_COUNTRY_TRUSTED_PEERS')?:'';
    if ($mode==='local_mmdb') {
        return phurl_local_country($server,getenv('PHURL_COUNTRY_DB')?:'',$peers,getenv('PHURL_COUNTRY_CLIENT_HEADER')?:'x-forwarded-for');
    }
    return phurl_proxy_country($server,$mode,$peers);
}
