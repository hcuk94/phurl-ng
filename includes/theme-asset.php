<?php
// Serve only exact content-addressed versions. An older URL must never serve
// different bytes, even if an intermediate cache ignores query parameters.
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
foreach (['style','script'] as $name) {
    $asset = phurl_theme_asset($name);
    if ($path !== $asset['url']) continue;
    header('Content-Type: '.$asset['type']);
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Content-Length: '.filesize($asset['file']));
    if ($method === 'GET') readfile($asset['file']);
    exit;
}
header('Cache-Control: no-store');
http_response_code(404);
