<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$alias = is_string($path) ? substr($path, 1) : '';
// Ordinary redirects do not use browser session state. Statistics retain
// the existing session-backed account and form behavior.
if (!str_ends_with($alias, '-')) { define('PHURL_STATELESS_REDIRECT', true); }
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/functions.php';
db_connect();
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) { http_response_code(405); exit; }

if (str_ends_with($alias, '-')) {
    $alias = substr($alias, 0, -1);
    if (!valid_alias($alias)) { header('Cache-Control: no-store'); http_response_code(404); exit('Statistics unavailable or private. If you own this link, sign in and try again.'); }
    $link = get_link($alias);
    if (!$link || ($link['password'] !== '' && (!is_login() || !hash_equals((string)$link['api'], (string)$_USER['apiKey'])))) { header('Cache-Control: no-store'); http_response_code(404); exit('Statistics unavailable or private. If you own this link, sign in and try again.'); }
    define('PHURL', true);
    include __DIR__.'/includes/themes/default/header.php';
    include __DIR__.'/includes/stats.php';
    include __DIR__.'/includes/themes/default/footer.php';
    exit;
}
$link = get_link($alias);
if (!$link) { http_response_code(404); exit('Link not found.'); }
if ($link['password'] !== '') {
    header('Cache-Control: no-store');
    header('Location: /password.php?alias='.rawurlencode($alias), true, 302);
    exit;
}
resolve_link($link);
