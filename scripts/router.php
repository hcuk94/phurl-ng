<?php
// PHP development server only. A production reverse proxy must enforce
// the same entry-point allowlist and serve only required static files.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$entryPoints = ['/' => '/index.php', '/admin/' => '/admin/index.php'];
if ($path === '/') { require dirname(__DIR__).'/index.php'; return true; }
if ($path === '/admin/') { chdir(dirname(__DIR__).'/admin'); require 'index.php'; return true; }
if (in_array($path, ['/index.php','/admin/index.php','/admin/login.php','/admin/logout.php','/admin/account.php','/admin/users.php','/admin/site.php','/admin/api.php','/api/create.php','/api/stats.php','/password.php','/password_reset.php','/update_url.php','/includes/dynstats.php'], true)) { return false; }
if (is_string($path) && preg_match('~^/(?:images|includes/themes/default|assets)/[A-Za-z0-9_./-]+\.(?:png|gif|jpg|css|js|ico)$~D',$path) &&
    !str_contains($path,'..') && is_file(dirname(__DIR__).$path)) { return false; }
if (is_string($path) && preg_match('~^/[A-Za-z0-9_-]{1,41}$~D',$path)) { require dirname(__DIR__).'/go.php'; return true; }
http_response_code(404); echo 'Not found.';
