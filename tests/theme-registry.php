<?php
require __DIR__.'/../includes/theme-registry.php';
require __DIR__.'/../includes/theme-assets.php';
require __DIR__.'/../includes/theme-preferences.php';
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
// Site defaults, explicit installed themes, removed themes, independent account
// values and disabled/anonymous behavior, without a database or live sessions.
foreach (array_keys($themes) as $site) {
    $path = (string)phurl_theme_path($site, $themes);
    foreach (array_keys($themes) as $choice) {
        expect(phurl_parse_user_theme($choice, $themes) === $choice, 'Installed preference accepted');
        expect(phurl_resolve_user_theme($path, '1', true, $choice, $themes) === $choice, 'Opted-in signed-in account receives selection');
        expect(phurl_resolve_user_theme($path, '1', false, $choice, $themes) === $site, 'Anonymous visitor receives site default');
        foreach ([null, '', '0', 'false', '01', true, 1, [], ' 1'] as $disabled) {
            expect(phurl_resolve_user_theme($path, $disabled, true, $choice, $themes) === $site, 'Missing/malformed/disabled site option retains site default');
        }
        expect(phurl_resolve_user_theme($path, '1', true, $choice, $themes) === $choice, 'Re-enabled preference resumes');
    }
    foreach ([null, '', 'retired-theme', '../', '/tmp/evil', 'includes/themes/default/', ' default', 'DEFAULT', [], 1, false] as $stored) {
        expect(phurl_resolve_user_theme($path, '1', true, $stored, $themes) === $site, 'Invalid or retired selection falls back to current site default');
    }
}
expect(phurl_parse_user_theme('', $themes) === null, 'Use site default persists null');
foreach ([null, 'retired-theme', '../', '/tmp/evil', 'includes/themes/default/', ' default', 'DEFAULT', "default\n", [], 1, false, str_repeat('x', 41)] as $submitted) {
    $rejected = false;
    try { phurl_parse_user_theme($submitted, $themes); }
    catch (InvalidArgumentException $e) { $rejected = true; }
    expect($rejected, 'Invalid submission rejected instead of silently replacing preference');
}
$site = (string)phurl_theme_path('phurl-ng', $themes);
$accountA = phurl_parse_user_theme('classic-v2', $themes);
$accountB = phurl_parse_user_theme('default', $themes);
expect(phurl_resolve_user_theme($site, '1', true, $accountA, $themes) === 'classic-v2', 'Account A independent preference');
expect(phurl_resolve_user_theme($site, '1', true, $accountB, $themes) === 'default', 'Account B independent preference');
$remainingThemes = $themes;
unset($remainingThemes['classic-v2']);
expect(phurl_resolve_user_theme($site, '1', true, $accountA, $remainingThemes) === 'phurl-ng', 'Retired theme falls back without using a path');
expect(phurl_resolve_user_theme((string)phurl_theme_path('default', $themes), '1', true, null, $themes) === 'default', 'Site default follows administrator changes');
expect(phurl_resolve_user_theme('/tmp/invalid/', '0', true, $accountA, $themes) === 'default', 'Invalid legacy admin theme keeps existing Classic v3 fallback');
expect(phurl_resolve_user_theme('/tmp/invalid/', '1', true, $accountA, $themes) === 'classic-v2', 'Valid explicit preference remains independent of legacy admin fallback');
echo "Theme discovery, safe identifiers, fingerprinted assets and account preference policy passed.\n";
