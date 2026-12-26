<?php
require_once __DIR__.'/theme-registry.php';

// The selected theme supplies CSS only. Shared script and markup remain invariant.
function phurl_theme_asset(string $name, string $id = 'default'): ?array {
    if ($name === 'style') {
        $themes = phurl_themes();
        if (!isset($themes[$id])) return null;
        $file = $themes[$id]['style'];
        $type = 'text/css; charset=UTF-8';
        $stem = 'style';
        $extension = 'css';
    } elseif (in_array($name, ['script', 'qr'], true) && $id === 'default') {
        $stem = $name === 'qr' ? 'qrcode' : 'phurl';
        $file = __DIR__.'/themes/default/'.$stem.'.js';
        $type = 'text/javascript; charset=UTF-8';
        $extension = 'js';
        if (is_link($file) || !is_file($file) || !is_readable($file)) return null;
    } else {
        return null;
    }
    $hash = hash_file('sha256', $file);
    if ($hash === false) return null;
    return [
        'file' => $file,
        'type' => $type,
        'url' => '/includes/themes/'.$id.'/'.$stem.'.'.$hash.'.'.$extension,
    ];
}
