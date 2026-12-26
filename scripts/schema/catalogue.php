<?php
declare(strict_types=1);

namespace Phurl\Schema;

use Closure;
use RuntimeException;

final class Migration
{
    /**
     * Each immutable file defines its target contract from the previous
     * contract, validates recognized pending/partial states, and applies only
     * explicit, restartable changes. The runner alone stamps history.
     */
    public function __construct(
        public readonly int $version,
        public readonly string $name,
        public readonly Closure $targetManifest,
        public readonly Closure $verifyPending,
        public readonly Closure $apply,
        public readonly bool $requiresAdoption = false
    ) {}
}

final class Catalogue
{
    private array $migrations = [];
    private array $manifests = [0 => []];

    // The directory is fixed trusted application code, never request input.
    // Accept an alternate local directory for synthetic catalogue tests.
    public function __construct(string $directory = __DIR__.'/migrations')
    {
        $files = glob($directory.'/*.php');
        if ($files === false || $files === []) {
            throw new RuntimeException('Migration catalogue is empty or unavailable.');
        }
        // Compare numeric versions even when the identifier grows beyond four digits.
        usort($files, static fn(string $a, string $b): int => (int)basename($a) <=> (int)basename($b));
        $seenNames = [];
        foreach ($files as $path) {
            if (!is_file($path) || is_link($path) || !preg_match('/^([0-9]{4,5})-([a-z][a-z0-9-]{0,79})\.php$/D', basename($path), $match)) {
                throw new RuntimeException('Invalid migration filename.');
            }
            $version = (int)$match[1];
            $expected = count($this->migrations) + 1;
            if ($version !== $expected || $version > 65535 || sprintf('%04d', $version) !== $match[1]) {
                throw new RuntimeException('Migration versions must be unique and contiguous from 1.');
            }
            if (isset($seenNames[$match[2]])) {
                throw new RuntimeException('Migration names must be unique.');
            }
            $seenNames[$match[2]] = true;
            $migration = require $path;
            if (!($migration instanceof Migration) || $migration->version !== $version || $migration->name !== $match[2] ||
                ($version === 1) !== $migration->requiresAdoption) {
                throw new RuntimeException('Migration declaration does not match its filename or adoption contract.');
            }
            $manifest = ($migration->targetManifest)($this->manifests[$version - 1]);
            if (!is_array($manifest) || !isset($manifest['schema_migrations']) || ($version > 1 &&
                $manifest['schema_migrations'] !== $this->manifests[1]['schema_migrations'])) {
                throw new RuntimeException('Migration must preserve the history table contract.');
            }
            $this->migrations[$version] = $migration;
            $this->manifests[$version] = $manifest;
        }
    }

    public function targetVersion(): int
    {
        return count($this->migrations);
    }

    public function migration(int $version): Migration
    {
        return $this->migrations[$version] ?? throw new RuntimeException('Unknown migration version.');
    }

    public function manifest(int $version): array
    {
        return $this->manifests[$version] ?? throw new RuntimeException('Unknown schema version.');
    }

    public function historyVersion(array $history): int
    {
        $current = 0;
        foreach ($history as $row) {
            $next = $current + 1;
            if (!isset($this->migrations[$next]) || !isset($row['version'], $row['name']) ||
                (string)$row['version'] !== (string)$next || $row['name'] !== $this->migrations[$next]->name) {
                throw new RuntimeException('Unsupported or inconsistent migration history. Use the matching application release or restore a verified backup.');
            }
            $current = $next;
        }
        return $current;
    }
}
