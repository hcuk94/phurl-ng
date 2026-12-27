<?php
declare(strict_types=1);

// Used only as the FPM auto-prepend guard in the maintenance overlay. Even a
// direct request to FPM cannot reach ordinary PHP scripts in this mode.
if (PHP_SAPI !== 'fpm-fcgi' || getenv('PHURL_MIGRATION_UI') !== '1' ||
    ($_SERVER['SCRIPT_FILENAME'] ?? '') !== '/opt/phurl/migration-ui.php') {
    http_response_code(503);
    exit('Application unavailable during database maintenance.');
}
