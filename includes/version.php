<?php
// The release identifier is independent of the historical database options.
function phurl_ng_version(): string {
    static $version = null;
    if ($version === null) {
        $version = trim((string)file_get_contents(__DIR__.'/../VERSION'));
        if (phurl_parse_version($version) === null) {
            throw new RuntimeException('Invalid Phurl-ng VERSION file.');
        }
    }
    return $version;
}

function phurl_parse_version(string $value): ?array {
    if (strlen($value)>100 || !preg_match('/^(?:v)?(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/D',$value,$m)) {
        return null;
    }
    $pre = isset($m[4]) && $m[4] !== '' ? explode('.',$m[4]) : [];
    foreach ($pre as $id) {
        if (ctype_digit($id) && strlen($id)>1 && $id[0]==='0') return null;
    }
    return ['core'=>[(int)$m[1],(int)$m[2],(int)$m[3]], 'pre'=>$pre, 'tag'=>ltrim($value,'v')];
}

function phurl_compare_versions(array $a,array $b): int {
    foreach (range(0,2) as $i) {
        if ($a['core'][$i] !== $b['core'][$i]) return $a['core'][$i] <=> $b['core'][$i];
    }
    if (!$a['pre'] || !$b['pre']) return (!$a['pre']) <=> (!$b['pre']);
    $n = min(count($a['pre']),count($b['pre']));
    for ($i=0;$i<$n;$i++) {
        $x=$a['pre'][$i]; $y=$b['pre'][$i];
        if ($x === $y) continue;
        $nx=ctype_digit($x); $ny=ctype_digit($y);
        if ($nx && $ny) return strlen($x)!==strlen($y) ? strlen($x)<=>strlen($y) : strcmp($x,$y)<=>0;
        if ($nx!==$ny) return $nx ? -1 : 1;
        return strcmp($x,$y)<=>0;
    }
    return count($a['pre']) <=> count($b['pre']);
}

// Only published releases from the fixed public repository are evaluated.
// Do not render third-party release notes, URLs, or arbitrary metadata.
function phurl_latest_release(array $entries,string $current): ?string {
    $installed=phurl_parse_version($current);
    if (!$installed) return null;
    $latest=null;
    foreach ($entries as $entry) {
        if (!is_array($entry) || ($entry['draft'] ?? true)!==false || !is_bool($entry['prerelease'] ?? null)
            || !is_string($entry['tag_name'] ?? null)) continue;
        $candidate=phurl_parse_version($entry['tag_name']);
        if (!$candidate) continue;
        if (!$installed['pre'] && ($entry['prerelease'] || $candidate['pre'])) continue;
        if (!$latest || phurl_compare_versions($candidate,$latest)>0) $latest=$candidate;
    }
    return $latest['tag'] ?? null;
}
function phurl_release_cache(): ?array {
    $raw=get_phurl_option('release_check_cache');
    if ($raw==='') return null;
    $entry=json_decode($raw,true);
    if (!is_array($entry) || !is_int($entry['checked_at'] ?? null) ||
        !in_array($entry['status'] ?? '', ['ok','none','unavailable'],true)) return null;
    if ($entry['status']==='ok' && (!is_string($entry['latest'] ?? null) || !phurl_parse_version($entry['latest']))) return null;
    return $entry;
}
function phurl_refresh_release_cache(): array {
    $current=phurl_ng_version();
    $entry=['checked_at'=>time(),'status'=>'unavailable','latest'=>null];
    // Fixed destination, bounded response, verified TLS, no redirects and
    // no request-specific site data or credentials. Only explicit admin POSTs
    // call this; loading the site never contacts GitHub.
    if (function_exists('curl_init')) {
        $body='';
        $ch=curl_init('https://api.github.com/repos/hcuk94/phurl-ng/releases?per_page=20');
        if ($ch!==false) {
            curl_setopt_array($ch, [
                CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>5, CURLOPT_NOSIGNAL=>true,
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_USERAGENT=>'Phurl-ng release checker',
                CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json'],
                CURLOPT_WRITEFUNCTION=>static function ($ch,string $chunk) use (&$body): int {
                    if (strlen($body)+strlen($chunk)>262144) return 0;
                    $body.=$chunk; return strlen($chunk);
                }
            ]);
            if (defined('CURLOPT_PROTOCOLS_STR')) curl_setopt($ch,CURLOPT_PROTOCOLS_STR,'HTTPS');
            else curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_HTTPS);
            if (curl_exec($ch)!==false && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200) {
                $releases=json_decode($body,true);
                if (is_array($releases) && array_is_list($releases)) {
                    $latest=phurl_latest_release($releases,$current);
                    $entry['status']=$latest===null ? 'none' : 'ok';
                    $entry['latest']=$latest;
                }
            }
        }
    }
    db_query("INSERT INTO ".DB_PREFIX."options (`option`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)", ['release_check_cache',json_encode($entry,JSON_THROW_ON_ERROR)]);
    return $entry;
}
