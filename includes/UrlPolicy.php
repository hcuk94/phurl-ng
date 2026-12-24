<?php
declare(strict_types=1);

namespace Phurl\Links;

/**
 * Pure input policy: no database, session, network, or HTTP side effects.
 * Keep destination syntax validation separate from future reputation verdicts.
 */
final class UrlPolicy
{
    public static function validAlias(mixed $alias): bool {
        return is_string($alias) && preg_match('/^[a-zA-Z0-9_](?:[a-zA-Z0-9_-]{0,38}[a-zA-Z0-9_])?$/D', $alias)
            && !in_array(strtolower($alias), ['admin','api','assets','includes','images','index','go','password','password_reset','update_url'], true);
    }
    public static function validWebDestination(mixed $url): bool {
        if (!is_string($url) || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) { return false; }
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) { return false; }
        return in_array(strtolower($parts['scheme']), ['http','https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
    /** Destination policy only; a private address can still be the site's own origin. */
    public static function validWebTarget(mixed $url, bool $allowIntranet=false): bool {
        if (!self::validWebDestination($url)) { return false; }
        $host=self::canonicalHost((string)parse_url($url,PHP_URL_HOST));
        if ($host===null) { return false; }
        if ($host==='localhost' || str_ends_with($host,'.localhost')) { return $allowIntranet; }
        if (filter_var($host,FILTER_VALIDATE_IP)===false) { return true; } // no DNS resolution
        $packed=inet_pton($host);
        if ($packed===false) { return false; }
        // Treat IPv4-mapped IPv6 exactly as the corresponding IPv4 literal.
        if (strlen($packed)===16 && substr($packed,0,12)===str_repeat("\0",10)."\xff\xff") {
            $packed=substr($packed,12);
        }
        $first=ord($packed[0]); $second=ord($packed[1]);
        $address=inet_ntop($packed);
        if (strlen($packed)===4) {
            // Unspecified/current-net and multicast/reserved/broadcast are not intranet targets.
            if ($first===0 || $first>=224) { return false; }
            if (filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)!==false) { return true; }
            return $allowIntranet && (
                $first===10 || $first===127 || ($first===172 && $second>=16 && $second<=31) ||
                ($first===192 && $second===168) || ($first===169 && $second===254) ||
                ($first===100 && $second>=64 && $second<=127)
            );
        }
        // IPv6 global unicast only; exclude embedded-address transition
        // mechanisms whose apparent prefix cannot establish a global target.
        if (($first&0xe0)===0x20 && substr($packed,0,2)!=="\x20\x02" &&
            substr($packed,0,4)!=="\x20\x01\0\0" &&
            filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)!==false) { return true; }
        return $allowIntranet && (
            $packed===str_repeat("\0",15)."\x01" ||
            ($first&0xfe)===0xfc || ($first===0xfe && ($second&0xc0)===0x80)
        );
    }
    /**
     * Normalize a destination without I/O, retaining only supported syntax.
     * The result is data for storage/client redirects, not a fetched endpoint.
     */
    public static function normalizeDestination(string $url, bool $allowMailto): ?string {
        $url=trim($url);
        if ($url==='') { return null; }
        if (!preg_match('~^[a-z][a-z0-9+.-]*:~i',$url)) {
            $url='https://'.$url;
        }
        if (self::validWebDestination($url) || ($allowMailto && self::validMailtoDestination($url))) {
            return $url;
        }
        return null;
    }
    // Canonical host identity without DNS or request-header trust.
    public static function canonicalHost(string $host): ?string {
        $host=strtolower($host);
        if (str_starts_with($host,'[') && str_ends_with($host,']')) {
            $host=substr($host,1,-1);
            return filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)!==false ? inet_ntop(inet_pton($host)) : null;
        }
        if (str_ends_with($host,'.')) { $host=substr($host,0,-1); }
        if (filter_var($host,FILTER_VALIDATE_IP)!==false) { return inet_ntop(inet_pton($host)); }
        // Browser-dependent numeric address spellings are not DNS names.
        if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D',$host)) { return null; }
        return filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)!==false ? $host : null;
    }

    /** Return null for malformed site/alias configuration or ambiguous host. */
    public static function selfDestination(string $destination,string $siteOrigin,string $aliases=''): ?bool {
        if (!self::validWebDestination($siteOrigin) || strlen($aliases)>8192) { return null; }
        $site=self::canonicalHost((string)parse_url($siteOrigin,PHP_URL_HOST));
        if ($site===null) { return null; }
        $hosts=[$site];
        if (filter_var($site,FILTER_VALIDATE_IP)===false && str_contains($site,'.')) {
            $hosts[]=str_starts_with($site,'www.') ? substr($site,4) : 'www.'.$site;
        }
        if ($aliases!=='') {
            $entries=explode(',',$aliases);
            if (count($entries)>64) { return null; }
            foreach ($entries as $entry) {
                $host=self::canonicalHost(trim($entry,' '));
                if ($host===null) { return null; }
                $hosts[]=$host;
            }
        }
        if (self::validMailtoDestination($destination)) { return false; }
        if (!self::validWebDestination($destination)) { return null; }
        $host=self::canonicalHost((string)parse_url($destination,PHP_URL_HOST));
        return $host===null ? null : in_array($host,$hosts,true);
    }

    // Deliberately conservative RFC 6068 subset: a single plain ASCII mailbox.
    public static function validMailtoDestination(mixed $url): bool {
        if (!is_string($url) || strlen($url)>261 || !preg_match('~^mailto:([A-Za-z0-9._+-]+@[A-Za-z0-9.-]+)$~iD', $url, $matches)) { return false; }
        return filter_var($matches[1], FILTER_VALIDATE_EMAIL) !== false;
    }
}
