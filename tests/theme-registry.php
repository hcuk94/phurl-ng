<?php
require __DIR__.'/../includes/theme-registry.php';
require __DIR__.'/../includes/theme-assets.php';
function expect(bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
}
$themes = phurl_themes();
expect(array_column($themes, 'name') === ['Phurl Classic v2', 'Phurl Classic v3', 'Phurl-ng'], 'Three packaged themes discovered');
foreach ($themes as $id => $metadata) {
    expect(phurl_theme_id((string)phurl_theme_path($id)) === $id, 'Round-trip theme identifier');
    $asset = phurl_theme_asset('style', $id);
    expect($asset !== null && str_contains($asset['url'], hash_file('sha256', $metadata['style'])), 'Exact style fingerprint');
}
expect(phurl_theme_asset('script', 'classic-v2') === null, 'No per-theme script execution');
$qr = phurl_theme_asset('qr');
expect($qr !== null && str_contains($qr['url'], 'qrcode.'.hash_file('sha256', $qr['file']).'.js'), 'Exact QR asset fingerprint');
expect(phurl_theme_asset('qr', 'classic-v2') === null, 'No per-theme QR script execution');
expect(phurl_theme_asset('style', '../') === null, 'No path traversal');
expect(phurl_theme_id('/tmp/whatever/') === 'default', 'Invalid stored legacy path falls back safely');
expect(phurl_theme_path('includes/themes/default/') === null, 'Only discovered identifiers accepted');
$root = sys_get_temp_dir().'/phurl-theme-test-'.bin2hex(random_bytes(10));
mkdir($root, 0700);
try {
    foreach (['valid','invalid','missing','linked-style','linked-metadata','Bad'] as $id) mkdir($root.'/'.$id, 0700);
    foreach (['valid','invalid','linked-style','Bad'] as $id) file_put_contents($root.'/'.$id.'/theme.json', '{"name":"Operator local theme"}');
    file_put_contents($root.'/valid/style.css', 'body { color: black; }');
    file_put_contents($root.'/invalid/theme.json', '{"name":23}');
    file_put_contents($root.'/invalid/style.css', '');
    file_put_contents($root.'/Bad/style.css', '');
    file_put_contents($root.'/linked-metadata/style.css', '');
    symlink($root.'/valid', $root.'/linked-dir');
    symlink($root.'/valid/style.css', $root.'/linked-style/style.css');
    symlink($root.'/valid/theme.json', $root.'/linked-metadata/theme.json');
    expect(array_keys(phurl_themes($root)) === ['valid'], 'Only valid real directories and regular data files discovered');
} finally {
    // All names were generated solely inside the disposable test root.
    foreach (['valid','invalid','missing','linked-style','linked-metadata','Bad'] as $id) {
        foreach (['theme.json','style.css'] as $file) if (is_file($root.'/'.$id.'/'.$file) || is_link($root.'/'.$id.'/'.$file)) unlink($root.'/'.$id.'/'.$file);
        rmdir($root.'/'.$id);
    }
    unlink($root.'/linked-dir');
    rmdir($root);
}
echo "Theme discovery, safe identifiers and fingerprinted assets passed.\n";
