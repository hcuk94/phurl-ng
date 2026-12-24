<?php
declare(strict_types=1);

// Accept only the exact transport peer supplied by the web server. No
// forwarded IP/address header is read and no visitor IP is retained here.
function phurl_country_peer(mixed $value): ?string {
    if (!is_string($value) || strlen($value)>45 || filter_var($value,FILTER_VALIDATE_IP)===false) { return null; }
    $packed=inet_pton($value);
    if ($packed===false) { return null; }
    if (strlen($packed)===16 && substr($packed,0,12)===str_repeat("\0",10)."\xff\xff") { $packed=substr($packed,12); }
    if ($packed===str_repeat("\0",strlen($packed))) { return null; }
    return bin2hex($packed);
}

function phurl_country_proxy_peers(string $mode, string $configuration): array {
    if ($mode!=='offline_proxy' || $configuration==='' || strlen($configuration)>1024) { return []; }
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
    $peers=phurl_country_proxy_peers($mode,$configuration);
    $source=phurl_country_peer($server['REMOTE_ADDR']??null);
    if ($source===null || !in_array($source,$peers,true)) { return 'Unknown'; }
    return phurl_country_code($server['HTTP_X_PHURL_COUNTRY']??null)??'Unknown';
}

function phurl_country_attribution_enabled(): bool {
    return phurl_country_proxy_peers(getenv('PHURL_COUNTRY_SOURCE')?:'',getenv('PHURL_COUNTRY_TRUSTED_PEERS')?:'')!==[];
}

function phurl_click_country(array $server): string {
    return phurl_proxy_country($server,getenv('PHURL_COUNTRY_SOURCE')?:'',getenv('PHURL_COUNTRY_TRUSTED_PEERS')?:'');
}
