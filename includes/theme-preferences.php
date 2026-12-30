<?php
declare(strict_types=1);

require_once __DIR__.'/theme-registry.php';

// Policy boundary only: callers must establish a valid signed-in account from
// the existing session flow. The preference is presentation data, not an
// identity, authorization decision, or path to an executable template.
function phurl_user_theme_enabled(mixed $setting, bool $signedIn): bool {
    // Options are persisted as strings; missing/malformed values stay disabled.
    return $signedIn && $setting === '1';
}

function phurl_valid_user_theme(mixed $id, array $themes): bool {
    return is_string($id) &&
        preg_match('/\\A[a-z][a-z0-9-]{0,39}\\z/D', $id) === 1 &&
        isset($themes[$id]);
}

// A form submits the empty string for "Use site default". Invalid or removed
// selections are rejected, never silently saved as the default.
function phurl_parse_user_theme(mixed $submitted, ?array $themes = null): ?string {
    if ($submitted === '') return null;
    $themes = $themes ?? phurl_themes();
    if (!phurl_valid_user_theme($submitted, $themes)) {
        throw new InvalidArgumentException('Select an available theme or use the site default.');
    }
    return $submitted;
}

// Stored account data may be null, malformed, or refer to a retired theme.
// It can never override the administrator's current selection when disabled or
// when the request is anonymous. Resolve against a single installed registry.
function phurl_resolve_user_theme(
    string $siteThemePath,
    mixed $setting,
    bool $signedIn,
    mixed $storedTheme,
    ?array $themes = null
): string {
    $themes = $themes ?? phurl_themes();
    $siteTheme = phurl_theme_id($siteThemePath, $themes);
    if (phurl_user_theme_enabled($setting, $signedIn) && phurl_valid_user_theme($storedTheme, $themes)) {
        return $storedTheme;
    }
    return $siteTheme;
}
