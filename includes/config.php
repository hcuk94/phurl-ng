<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
/* 	
	You should *only* need to edit this file if your database settings need changing.
	All options are stored in the database and should be set in the Phurl admin panel.
*/

// Database settings are provided by the operator, never committed.
define('DB_HOSTNAME', getenv('PHURL_DB_HOST') ?: 'localhost');
define('DB_USERNAME', getenv('PHURL_DB_USER') ?: '');
$dbPasswordFile = getenv('PHURL_DB_PASSWORD_FILE');
$dbPassword = getenv('PHURL_DB_PASSWORD');
if ($dbPasswordFile !== false && $dbPasswordFile !== '') {
    if ($dbPassword !== false && $dbPassword !== '') {
        if (PHP_SAPI === 'cli') { fwrite(STDERR, "Use only one database password source.\n"); exit(1); }
        http_response_code(503); exit('Use only one database password source.');
    }
    $dbPassword = is_readable($dbPasswordFile) ? rtrim(file_get_contents($dbPasswordFile), "\r\n") : '';
}
define('DB_PASSWORD', $dbPassword ?: '');
unset($dbPassword, $dbPasswordFile);
define('DB_NAME', getenv('PHURL_DB_NAME') ?: 'phurl3');
define('DB_PREFIX', getenv('PHURL_DB_PREFIX') ?: 'phurl_');
if (!preg_match('/^[A-Za-z0-9_]+$/D', DB_PREFIX) || !preg_match('/^[A-Za-z0-9_]+$/D', DB_NAME) ||
    !preg_match('/^[A-Za-z0-9.:-]+$/D', DB_HOSTNAME)) {
    if (PHP_SAPI === 'cli') { fwrite(STDERR, "Invalid database configuration.\n"); exit(1); }
    http_response_code(503);
    exit('Invalid database configuration.');
}

// Do *NOT* mess with anything below
// Legacy mail links are opt-in; never enable arbitrary external handlers.
define('PHURL_ALLOW_MAILTO', getenv('PHURL_ALLOW_MAILTO') === '1');
define('PHURL_ALLOW_INTRANET_LITERALS', getenv('PHURL_ALLOW_INTRANET_LITERALS') === '1');
$_ERROR = array();
$_ENABLE_GEO = false;
require_once __DIR__.'/version.php';
?>
