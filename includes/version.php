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
    if (isset($entry['latest']) && (!is_string($entry['latest']) || !phurl_parse_version($entry['latest']))) return null;
    if ($entry['status']==='ok' && !isset($entry['latest'])) return null;
    if (!isset($entry['successful_at']) && $entry['status']!=='unavailable') $entry['successful_at']=$entry['checked_at'];
    return $entry;
}

function phurl_release_enabled(): bool {
    return getenv('PHURL_RELEASE_CHECK') !== '0';
}

// Failures are retried less frequently; manual refresh has a shared cooldown.
function phurl_release_due(?array $entry, bool $manual, int $now): bool {
    $interval=$manual ? 60 : (($entry['status'] ?? '')==='unavailable' ? 900 : 21600);
    return !$entry || $entry['checked_at'] <= $now-$interval;
}

function phurl_release_fetch(string $current): array {
    $result=['status'=>'unavailable','latest'=>null,'reason'=>'curl_missing'];
    if (!function_exists('curl_init')) return $result;
    $body='';
    $ch=curl_init('https://api.github.com/repos/hcuk94/phurl-ng/releases?per_page=20');
    if ($ch===false) return $result;
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>5, CURLOPT_NOSIGNAL=>true,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_USERAGENT=>'Phurl-ng release checker',
        CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json'],
        CURLOPT_WRITEFUNCTION=>static function ($ch,string $chunk) use (&$body): int {
            if (strlen($body)+strlen($chunk)>1048576) return 0;
            $body.=$chunk; return strlen($chunk);
        }
    ]);
    if (defined('CURLOPT_PROTOCOLS_STR')) curl_setopt($ch,CURLOPT_PROTOCOLS_STR,'HTTPS');
    else curl_setopt($ch,CURLOPT_PROTOCOLS,CURLPROTO_HTTPS);
    if (curl_exec($ch)===false) {
        // Log only the numeric cURL error; never log proxy credentials or API body.
        error_log('Phurl release check cURL error '.curl_errno($ch));
        $result['reason']='network';
        return $result;
    }
    $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    if ($code!==200) {
        error_log('Phurl release check HTTP status '.$code);
        $result['reason']=in_array($code,[403,429],true) ? 'denied' : 'http';
        return $result;
    }
    $releases=json_decode($body,true);
    if (!is_array($releases) || !array_is_list($releases)) {
        $result['reason']='invalid';
        return $result;
    }
    $latest=phurl_latest_release($releases,$current);
    return ['status'=>$latest===null ? 'none' : 'ok','latest'=>$latest,'reason'=>null];
}

function phurl_release_result(array $result, ?array $previous, int $now): array {
    $result['checked_at']=$now;
    if ($result['status']==='unavailable') {
        // Keep the last successful version and timestamp through transient errors.
        $result['latest']=$previous['latest'] ?? null;
        $result['successful_at']=$previous['successful_at'] ?? null;
    } else $result['successful_at']=$now;
    return $result;
}

function phurl_refresh_release_cache(bool $manual=false): ?array {
    global $pdo, $_CACHE;
    if (!phurl_release_enabled()) return phurl_release_cache();
    if (!phurl_release_due($cached=phurl_release_cache(),$manual,time())) return $cached;
    // Shared, nonblocking lock across workers and hosts; no transaction held over HTTPS.
    $lock=hash('sha256',DB_NAME.':'.DB_PREFIX.':release-check');
    if ((int)db_query('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return $cached;
    try {
        unset($_CACHE['option']['release_check_cache']);
        $cached=phurl_release_cache();
        if (!phurl_release_due($cached,$manual,time())) return $cached;
        $entry=phurl_release_result(phurl_release_fetch(phurl_ng_version()),$cached,time());
        db_query("INSERT INTO ".DB_PREFIX."options (`option`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)", ['release_check_cache',json_encode($entry,JSON_THROW_ON_ERROR)]);
        $_CACHE['option']['release_check_cache']=json_encode($entry,JSON_THROW_ON_ERROR);
        return $entry;
    } finally {
        db_query('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

function phurl_release_status(?array $entry): array {
    $latest=$entry['latest'] ?? null;
    $installed=phurl_parse_version(phurl_ng_version());
    $candidate=is_string($latest) ? phurl_parse_version($latest) : null;
    $available=$candidate && ($installed['pre'] || !$candidate['pre']) && phurl_compare_versions($candidate,$installed)>0;
    $message=$available ? 'Update available: '.$latest.'.' : '';
    if (!phurl_release_enabled()) {
        $message.=' Automatic release checks are disabled.';
    } elseif (!$entry) {
        $message.=' No release check completed yet.';
    } elseif ($entry['status']==='unavailable') {
        $message.=' Unable to check GitHub; the site is working normally.';
        if (($entry['reason'] ?? '')==='network') $message.=' Verify outbound connectivity, proxy and TLS trust.';
        if (($entry['reason'] ?? '')==='denied') $message.=' Access was denied or rate limited.';
        if (($entry['reason'] ?? '')==='curl_missing') $message.=' PHP cURL is unavailable.';
    } elseif (!$available) {
        $message.=$entry['status']==='none' ? ' No published release for this channel.' : ' No newer release found.';
    }
    if (is_int($entry['successful_at'] ?? null)) $message.=' Last successful check: '.gmdate('Y-m-d H:i',$entry['successful_at']).' UTC.';
    return ['available'=>$available,'state'=>$available ? 'available' : (($entry['status'] ?? '')==='unavailable' ? 'warning' : 'normal'),
        'message'=>trim($message), 'due'=>phurl_release_enabled() && phurl_release_due($entry,false,time())];
}
