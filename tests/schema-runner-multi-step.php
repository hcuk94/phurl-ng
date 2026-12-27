<?php
declare(strict_types=1);

// Operate exclusively on the guarded, disposable real MariaDB CI fixture.
foreach ([
    'PHURL_MIGRATION_FIXTURE' => '1', 'PHURL_DB_HOST' => '127.0.0.1',
    'PHURL_DB_NAME' => 'phurl_migration_ci', 'PHURL_DB_USER' => 'phurl_test',
    'PHURL_DB_PASSWORD' => 'ci-migration-only',
] as $key => $value) {
    if (getenv($key) !== $value) throw new RuntimeException('Unsafe migration fixture configuration.');
}
if (!in_array(getenv('PHURL_DB_PREFIX'), [false, 'phurl_'], true) || getenv('PHURL_DB_PASSWORD_FILE')) {
    throw new RuntimeException('Unsafe migration fixture prefix/password source.');
}
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../scripts/schema/runner.php';

use Phurl\Schema\Runner;

function verify(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

function refuses(callable $run, string $case): void
{
    try {
        $run();
    } catch (PDOException $e) {
        throw $e; // A SQL failure is not the intended schema refusal.
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('Unexpectedly accepted '.$case.'.');
}

$pdo = new PDO('mysql:host='.DB_HOSTNAME.';dbname='.DB_NAME.';charset=utf8mb4', DB_USERNAME, DB_PASSWORD, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
]);
$prefix = 'runner_fixture_';
$dir = sys_get_temp_dir().'/phurl-runner-test-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) throw new RuntimeException('Unable to create synthetic fixture directory.');
try {
    verify(copy(__DIR__.'/../scripts/schema/migrations/0001-baseline-phurl-ng.php', $dir.'/0001-baseline-phurl-ng.php'), 'Copy immutable baseline.');
    // The historical baseline runner remains fixed even as real versions ship.
    $shipped = new Runner($dir);
    verify($shipped->run($pdo, DB_NAME, $prefix, true, true)->status === 0, 'Fixture baseline adoption.');
    $before = $pdo->query('SELECT value FROM runner_fixture_options WHERE `option`=\'theme_path\'')->fetchColumn();
    verify($before === 'includes/themes/default/', 'Fixture retained option missing.');
    foreach ([
        __DIR__.'/fixtures/schema-runner/0002-synthetic-two.php',
        __DIR__.'/fixtures/schema-runner/0003-synthetic-three.php',
    ] as $file) {
        verify(copy($file, $dir.'/'.basename($file)), 'Copy version fixture.');
    }
    $runner = new Runner($dir);
    $run = static fn(bool $apply = false, bool $adopt = false) => $runner->run($pdo, DB_NAME, $prefix, $apply, $adopt);
    $history = static fn() => $pdo->query('SELECT GROUP_CONCAT(CONCAT(version,\':\',name) ORDER BY version) FROM runner_fixture_schema_migrations')->fetchColumn();
    $expected = '1:baseline-phurl-ng,2:synthetic-two,3:synthetic-three';

    $pending = $run();
    verify($pending->status === 2 && $pending->currentVersion === 1 && $pending->targetVersion === 3, 'Pending result must identify 1→3.');
    verify($history() === '1:baseline-phurl-ng', 'Read-only check changed history.');

    // An interrupted DDL table with an incompatible shape is not accepted.
    $pdo->exec('CREATE TABLE runner_fixture_runner_test_two (id varchar(10) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    refuses(static fn() => $run(true), 'drifted unstamped table');
    verify($history() === '1:baseline-phurl-ng', 'Drift stamped history.');
    $pdo->exec('DROP TABLE runner_fixture_runner_test_two');
    $pdo->exec('CREATE TABLE runner_fixture_runner_test_two (id int NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('INSERT INTO runner_fixture_runner_test_two VALUES (42)');
    refuses(static fn() => $run(true), 'nonempty unstamped table');
    verify($history() === '1:baseline-phurl-ng', 'Unexpected data stamped history.');
    $pdo->exec('DELETE FROM runner_fixture_runner_test_two');
    verify($run()->status === 2, 'Recognized empty interrupted DDL should be pending.');
    $applied = $run(true);
    verify($applied->status === 0 && $applied->currentVersion === 3 && $history() === $expected, 'Ordered apply did not stamp all versions.');
    verify($run(true)->status === 0 && $history() === $expected, 'Rerun is not idempotent.');
    refuses(static fn() => $shipped->run($pdo, DB_NAME, $prefix), 'newer schema on older application');

    // Also rehearse unversioned→3, with mandatory explicit adoption.
    $pdo->exec('DROP TABLE runner_fixture_runner_test_two, runner_fixture_runner_test_three, runner_fixture_schema_migrations');
    verify($run()->currentVersion === 0, 'Unversioned fixture not recognized.');
    refuses(static fn() => $run(true), 'unconfirmed baseline adoption');
    verify($run(true, true)->status === 0 && $history() === $expected, 'Explicit adoption plus ordered upgrade failed.');

    verify($pdo->query('SELECT value FROM runner_fixture_options WHERE `option`=\'theme_path\'')->fetchColumn() === $before, 'Retained synthetic option changed.');
    verify((int)$pdo->query('SELECT last_number FROM runner_fixture_settings')->fetchColumn() === 1, 'Retained synthetic counter changed.');
    $lock = 'phurl-schema:'.substr(hash('sha256', DB_NAME."\0".$prefix), 0, 48);
    $lockCheck = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $lockCheck->execute([$lock]);
    verify((int)$lockCheck->fetchColumn() === 1, 'Named migration lock not released.');
} finally {
    foreach (glob($dir.'/*.php') ?: [] as $file) unlink($file);
    rmdir($dir);
}

echo "Synthetic multi-version runner, interruption/refusal, ordered stamps and no-op tests passed.\n";
