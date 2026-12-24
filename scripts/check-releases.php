<?php
// Run from a trusted operator's scheduler; shares the dashboard's DB cache and lock.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
if (!phurl_release_enabled()) exit(0);
db_connect();
$status=phurl_release_status(phurl_refresh_release_cache(false));
fwrite(STDOUT,$status['message'].PHP_EOL);
