<?php
declare(strict_types=1);

require_once __DIR__.'/../scripts/schema/runner.php';

use Phurl\Schema\Catalogue;
use Phurl\Schema\Runner;

function check(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

function refusal(callable $test, string $case): void
{
    try {
        $test();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException('Catalogue unexpectedly accepted '.$case.'.');
}

$catalogue = new Catalogue();
check((new Runner())->targetVersion() >= 1, 'Shipped catalogue must contain the immutable baseline.');
check($catalogue->migration(1)->name === 'baseline-phurl-ng', 'Baseline identity changed.');
check($catalogue->migration(2)->name === 'link-moderation-events', 'Moderation identity changed.');
check($catalogue->historyVersion([
    ['version' => '1', 'name' => 'baseline-phurl-ng'],
    ['version' => '2', 'name' => 'link-moderation-events'],
]) === 2, 'Historical moderation stamps remain valid.');
check($catalogue->manifest(2)['link_moderation']['indexes']['link_events']['columns'] === ['link_id', 'event_id'], 'Moderation index contract changed.');
check($catalogue->migration(3)->name === 'abuse-report-queue', 'Report history identity changed.');
check($catalogue->historyVersion([
    ['version' => '1', 'name' => 'baseline-phurl-ng'],
    ['version' => '2', 'name' => 'link-moderation-events'],
    ['version' => '3', 'name' => 'abuse-report-queue'],
]) === 3, 'Historical report stamps remain valid.');
check($catalogue->manifest(3)['abuse_reports']['indexes']['report_queue']['columns'] === ['status', 'report_id'], 'Report queue index contract changed.');
check($catalogue->historyVersion([]) === 0, 'Empty history is unversioned.');
check($catalogue->historyVersion([['version' => '1', 'name' => 'baseline-phurl-ng']]) === 1, 'Native PDO history valid.');
refusal(static fn() => $catalogue->historyVersion([['version' => 2, 'name' => 'future']]), 'unknown history');
refusal(static fn() => $catalogue->historyVersion([['version' => 1, 'name' => 'renamed']]), 'renamed history');
refusal(static fn() => $catalogue->historyVersion([
    ['version' => 1, 'name' => 'baseline-phurl-ng'],
    ['version' => 1, 'name' => 'baseline-phurl-ng'],
]), 'duplicate history');

$dir = sys_get_temp_dir().'/phurl-catalogue-test-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) throw new RuntimeException('Unable to create synthetic fixture directory.');
try {
    refusal(static fn() => new Catalogue($dir), 'empty catalogue');
    $baseline = __DIR__.'/../scripts/schema/migrations/0001-baseline-phurl-ng.php';
    check(copy($baseline, $dir.'/0001-baseline-phurl-ng.php'), 'Copy baseline fixture.');
    check((new Catalogue($dir))->targetVersion() === 1, 'Single file discovery.');
    check(copy($baseline, $dir.'/unversioned.php'), 'Copy malformed fixture.');
    refusal(static fn() => new Catalogue($dir), 'invalid filename');
    unlink($dir.'/unversioned.php');
    check(copy($baseline, $dir.'/0001-duplicate.php'), 'Copy duplicate fixture.');
    refusal(static fn() => new Catalogue($dir), 'duplicate version');
    unlink($dir.'/0001-duplicate.php');
    check(copy($baseline, $dir.'/0003-gap.php'), 'Copy gap fixture.');
    refusal(static fn() => new Catalogue($dir), 'non-contiguous version');
    unlink($dir.'/0003-gap.php');
    check(copy($baseline, $dir.'/0002-mismatch.php'), 'Copy declaration mismatch fixture.');
    refusal(static fn() => new Catalogue($dir), 'filename/declaration mismatch');
    unlink($dir.'/0002-mismatch.php');
    check(copy($baseline, $dir.'/0002-baseline-phurl-ng.php'), 'Copy duplicate name fixture.');
    refusal(static fn() => new Catalogue($dir), 'duplicate migration name');
} finally {
    foreach (glob($dir.'/*.php') ?: [] as $file) unlink($file);
    rmdir($dir);
}

echo "Immutable migration discovery and history tests passed.\n";
