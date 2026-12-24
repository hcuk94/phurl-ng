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
    // Deliberately conservative RFC 6068 subset: a single plain ASCII mailbox.
    public static function validMailtoDestination(mixed $url): bool {
        if (!is_string($url) || strlen($url)>261 || !preg_match('~^mailto:([A-Za-z0-9._+-]+@[A-Za-z0-9.-]+)$~iD', $url, $matches)) { return false; }
        return filter_var($matches[1], FILTER_VALIDATE_EMAIL) !== false;
    }
}
