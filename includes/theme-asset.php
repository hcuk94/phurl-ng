<?php
// Serve exact content-addressed assets only, independently of the active theme.
// This permits cached HTML from another theme without serving mismatched bytes.
require_once __DIR__.'/theme-assets.php';
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    header('Cache-Control: no-store');
    http_response_code(405);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (is_string($path) && preg_match('~^/includes/themes/([a-z][a-z0-9-]{0,39})/(style\.[a-f0-9]{64}\.css|(?:phurl|qrcode)\.[a-f0-9]{64}\.js)$~D', $path, $match)) {
    $name = str_starts_with($match[2], 'style.') ? 'style' : (str_starts_with($match[2], 'qrcode.') ? 'qr' : 'script');
    $asset = phurl_theme_asset($name, $match[1]);
    if ($asset !== null && $path === $asset['url']) {
        header('Content-Type: '.$asset['type']);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: '.filesize($asset['file']));
        if ($method === 'GET') readfile($asset['file']);
        exit;
    }
}
header('Cache-Control: no-store');
http_response_code(404);
