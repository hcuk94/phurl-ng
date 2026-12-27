<?php
// A theme is presentation data from an operator-installed directory, never a PHP include.
// Only the shared, fixed application templates execute.
function phurl_themes(?string $root = null): array {
    $root = $root ?? __DIR__.'/themes';
    if (is_link($root) || !is_dir($root) || ($root = realpath($root)) === false) return [];
    $themes = [];
    foreach (scandir($root) ?: [] as $id) {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,39}\z/D', $id)) continue;
        $dir = $root.'/'.$id;
        if (is_link($dir) || !is_dir($dir) || realpath($dir) !== $dir) continue;
        $manifest = $dir.'/theme.json';
        $css = $dir.'/style.css';
        if (is_link($manifest) || !is_file($manifest) || realpath($manifest) !== $manifest ||
            is_link($css) || !is_file($css) || realpath($css) !== $css ||
            filesize($manifest) > 4096 || !is_readable($manifest) || !is_readable($css)) continue;
        $metadata = json_decode(file_get_contents($manifest, false, null, 0, 4097) ?: '', true);
        $label = is_array($metadata) ? ($metadata['name'] ?? null) : null;
        if (!is_string($label) || strlen($label) > 120 || trim($label) === '' ||
            preg_match('/[\x00-\x1f\x7f]/', $label)) continue;
        $themes[$id] = ['name' => $label, 'style' => $css];
    }
    return $themes;
}

function phurl_theme_id(string $stored, ?array $themes = null): string {
    $themes = $themes ?? phurl_themes();
    if (preg_match('~\Aincludes/themes/([a-z][a-z0-9-]{0,39})/\z~D', $stored, $match) &&
        isset($themes[$match[1]])) return $match[1];
    // Existing or removed/unavailable themes remain recoverable by an administrator.
    // Never interpolate the stored value into a path.
    return 'default';
}

function phurl_theme_path(string $id, ?array $themes = null): ?string {
    $themes = $themes ?? phurl_themes();
    return isset($themes[$id]) ? 'includes/themes/'.$id.'/' : null;
}
