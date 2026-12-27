<?php
declare(strict_types=1);

namespace Phurl\Schema;

use PDO;
use RuntimeException;

require_once __DIR__.'/inspector.php';
require_once __DIR__.'/catalogue.php';

final class Result
{
    public function __construct(
        public readonly int $status,
        public readonly int $currentVersion,
        public readonly int $targetVersion,
        public readonly string $message
    ) {}
}

final class Runner
{
    private readonly Catalogue $catalogue;

    public function __construct(string $directory = __DIR__.'/migrations')
    {
        $this->catalogue = new Catalogue($directory);
    }

    public function targetVersion(): int
    {
        return $this->catalogue->targetVersion();
    }

    /**
     * No output or process exit. Read-only unless apply is explicitly true.
     * Callers must authorize application writes, stop traffic and verify their
     * backup independently. Never display PDOException details to users.
     */
    public function run(PDO $pdo, string $database, string $prefix, bool $apply = false, bool $adoptUnversioned = false): Result
    {
        if ($pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new RuntimeException('Migration requires a dedicated exception-mode connection outside any transaction.');
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $database)) {
            throw new RuntimeException('Invalid migration database name.');
        }
        $db = new Inspector($pdo, $prefix);
        if ($db->query('SELECT DATABASE()')->fetchColumn() !== $database) {
            throw new RuntimeException('Migration database does not match the selected database.');
        }
        // Serialize every check and application targeting the same DB/prefix.
        // Locks are connection-local and persist across MariaDB implicit DDL commits.
        $lock = 'phurl-schema:'.substr(hash('sha256', $database."\0".$prefix), 0, 48);
        if ((int)$db->query('SELECT GET_LOCK(?,10)', [$lock])->fetchColumn() !== 1) {
            throw new RuntimeException('Migration lock unavailable. Try again after the other check or migration completes.');
        }
        try {
            return $this->migrate($db, $apply, $adoptUnversioned);
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function migrate(Inspector $db, bool $apply, bool $adopt): Result
    {
        $target = $this->targetVersion();
        $metadata = $db->table('schema_migrations');
        $current = 0;
        if (isset($db->tables()['schema_migrations'])) {
            $db->verifyTable('schema_migrations', $this->catalogue->manifest(1)['schema_migrations']);
            $history = $db->query('SELECT version, name FROM '.$metadata.' ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
            $current = $this->catalogue->historyVersion($history);
        }
        if ($current === $target) {
            $db->verifyManifest($this->catalogue->manifest($current));
            return new Result(0, $current, $target, 'Schema version '.$target.' is current; no changes.');
        }

        $next = $this->catalogue->migration($current + 1);
        ($next->verifyPending)($db, $this->catalogue->manifest($current), $this->catalogue->manifest($current + 1));
        if (!$apply) {
            $message = $current === 0 && $target === 1
                ? 'Recognized unversioned Phurl-ng schema; version 1 adoption required. No changes.'
                : 'Schema upgrade required ('.$current.' to '.$target.'); no changes.';
            return new Result(2, $current, $target, $message);
        }
        if ($next->requiresAdoption && !$adopt) {
            throw new RuntimeException('Explicit --adopt-unversioned required after backup and operator verification. No changes.');
        }
        $initial = $current;
        while ($current < $target) {
            $version = $current + 1;
            $migration = $this->catalogue->migration($version);
            $sourceManifest = $this->catalogue->manifest($current);
            $targetManifest = $this->catalogue->manifest($version);
            // Recheck each pending step under the same named lock. MariaDB DDL
            // commits implicitly: the migration must recognize its own
            // safe partial state and be repeatable if interrupted.
            ($migration->verifyPending)($db, $sourceManifest, $targetManifest);
            ($migration->apply)($db, $sourceManifest, $targetManifest);
            $db->verifyManifest($targetManifest);
            // Stamp only after the expected postconditions are satisfied.
            $db->query('INSERT INTO '.$metadata.' (version,name) VALUES (?,?)', [$version, $migration->name]);
            $current = $version;
        }
        $message = $initial === 0 && $target === 1
            ? 'Adopted schema version 1; application records unchanged.'
            : 'Upgraded to schema version '.$target.'.';
        return new Result(0, $current, $target, $message);
    }
}
