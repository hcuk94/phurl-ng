<?php
// PHP development server only. A production reverse proxy must enforce
// the same entry-point allowlist and serve only required static files.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/.well-known/security.txt') {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    readfile(dirname(__DIR__).'/.well-known/security.txt'); return true;
}
if ($path === '/') { require dirname(__DIR__).'/index.php'; return true; }
if ($path === '/admin' || $path === '/admin/') { chdir(dirname(__DIR__).'/admin'); require 'index.php'; return true; }
if (in_array($path, ['/index.php','/admin/index.php','/admin/login.php','/admin/logout.php','/admin/account.php','/admin/users.php','/admin/moderation.php','/admin/reports.php','/report.php','/admin/site.php','/admin/api.php','/api/create.php','/api/stats.php','/api/links.php','/password.php','/password_reset.php','/update_url.php','/includes/dynstats.php'], true)) { return false; }
if (is_string($path) && preg_match('~^/includes/themes/[a-z][a-z0-9-]{0,39}/(?:style\\.[a-f0-9]{64}\\.css|(?:phurl|qrcode)\\.[a-f0-9]{64}\\.js)$~D',$path)) { require dirname(__DIR__).'/includes/theme-asset.php'; return true; }
if (in_array($path, ['/includes/themes/default/style.css','/includes/themes/default/phurl.js','/includes/themes/default/enter-url-here.png'], true) ||
    (is_string($path) && preg_match('~^/images/(?:[A-Za-z0-9_-]+/)?[A-Za-z0-9_.-]+\\.(?:png|gif|jpg|ico)$~D',$path))) { return false; }
if (is_string($path) && preg_match('~^/[A-Za-z0-9_-]{1,41}$~D',$path)) { require dirname(__DIR__).'/go.php'; return true; }
http_response_code(404); echo 'Not found.';
