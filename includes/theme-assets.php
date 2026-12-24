<?php
// Only built-in, publicly served theme resources are eligible for fingerprinting.
function phurl_theme_asset(string $name): array {
    $assets = [
        'style' => ['style.css', 'text/css; charset=UTF-8'],
        'script' => ['phurl.js', 'text/javascript; charset=UTF-8'],
    ];
    if (!isset($assets[$name])) throw new InvalidArgumentException('Unknown theme asset.');
    [$filename, $type] = $assets[$name];
    $file = __DIR__.'/themes/default/'.$filename;
    $hash = hash_file('sha256', $file);
    if ($hash === false) throw new RuntimeException('Missing built-in theme asset.');
    [$stem, $extension] = explode('.', $filename, 2);
    return [
        'file' => $file,
        'type' => $type,
        'url' => '/includes/themes/default/'.$stem.'.'.$hash.'.'.$extension,
    ];
}
