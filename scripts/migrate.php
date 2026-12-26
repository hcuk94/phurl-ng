<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$args = array_slice($argv, 1);
$check = $args === ['--check'];
$apply = $args === ['--apply'] || $args === ['--apply', '--adopt-unversioned'];
$adopt = in_array('--adopt-unversioned', $args, true);
if (!$check && !$apply) {
    fwrite(STDERR, "Usage: php scripts/migrate.php --check | --apply [--adopt-unversioned]\n");
    exit(1);
}
require_once __DIR__.'/../includes/config.php';

require_once __DIR__.'/schema/runner.php';
try {
    if (DB_USERNAME === '' || DB_PASSWORD === '' || strlen(DB_PREFIX.'schema_migrations') > 64) {
        throw new RuntimeException('Set valid database credentials and table prefix before migration.');
    }
    $pdo = new PDO('mysql:host='.DB_HOSTNAME.';dbname='.DB_NAME.';charset=utf8mb4', DB_USERNAME, DB_PASSWORD, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $runner = new \Phurl\Schema\Runner();
    $result = $runner->run($pdo, DB_NAME, DB_PREFIX, $apply, $adopt);
    fwrite(STDOUT, $result->message."\n");
    exit($result->status);
} catch (PDOException $e) {
    // Do not include connection details, SQL values or credentials in logs.
    fwrite(STDERR, "Database operation failed; check connectivity, permissions and schema, then rerun --check. SQLSTATE ".(string)$e->getCode()."\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, "Migration refused: ".$e->getMessage()."\n");
    exit(1);
}
