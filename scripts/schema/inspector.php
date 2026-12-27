<?php
declare(strict_types=1);

namespace Phurl\Schema;

use PDO;
use PDOStatement;
use RuntimeException;

final class Inspector
{
    public function __construct(private readonly PDO $pdo, private readonly string $prefix)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $prefix) || strlen($prefix.'schema_migrations') > 64) {
            throw new RuntimeException('Set a valid database table prefix before migration.');
        }
    }

    public function table(string $suffix): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $suffix) || strlen($this->prefix.$suffix) > 64) {
            throw new RuntimeException('Invalid migration table identifier.');
        }
        return '`'.$this->prefix.$suffix.'`';
    }

    private static function normalizeType(string $type): string
    {
        // Integer display widths have no storage semantics.
        return preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', strtolower($type));
    }

    public function query(string $sql, array $args = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public function tables(): array
    {
        $rows = $this->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
        $found = [];
        foreach ($rows as $row) {
            if (!str_starts_with($row['TABLE_NAME'], $this->prefix)) continue;
            $name = substr($row['TABLE_NAME'], strlen($this->prefix));
            if ($row['TABLE_TYPE'] !== 'BASE TABLE' || strcasecmp((string)$row['ENGINE'], 'InnoDB') !== 0) {
                throw new RuntimeException('Unexpected type or storage engine for table '.$name.'.');
            }
            $found[$name] = true;
        }
        return $found;
    }

    public function verifyTable(string $suffix, array $expected): void
    {
        $table = $this->prefix.$suffix;
        $rows = $this->query('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?', [$table])->fetchAll(PDO::FETCH_ASSOC);
        $actual = array_column($rows, null, 'COLUMN_NAME');
        if (count($actual) !== count($expected['columns'])) {
            throw new RuntimeException('Unexpected column count for '.$suffix.'.');
        }
        foreach ($expected['columns'] as $name => $column) {
            $row = $actual[$name] ?? null;
            if (!$row || self::normalizeType($row['COLUMN_TYPE']) !== $column['type'] ||
                ($row['IS_NULLABLE'] === 'YES') !== $column['nullable'] ||
                str_contains(strtolower($row['EXTRA']), 'auto_increment') !== ($column['auto'] ?? false) ||
                str_contains(strtolower($row['EXTRA']), 'generated')) {
                throw new RuntimeException('Unexpected column definition for '.$suffix.'.'.$name.'.');
            }
            if (isset($column['collation'])) {
                if ($row['COLLATION_NAME'] !== $column['collation']) {
                    throw new RuntimeException('Unexpected collation for '.$suffix.'.'.$name.'.');
                }
            } elseif ($row['CHARACTER_SET_NAME'] !== null && $row['CHARACTER_SET_NAME'] !== 'utf8mb4') {
                throw new RuntimeException('Unexpected character set for '.$suffix.'.'.$name.'.');
            }
        }
        $indexes = [];
        $rows = $this->query('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ($row['SUB_PART'] !== null || strtoupper($row['INDEX_TYPE']) !== 'BTREE') {
                throw new RuntimeException('Unexpected index definition for '.$suffix.'.');
            }
            $key = $row['INDEX_NAME'];
            $indexes[$key] ??= ['unique' => (int)$row['NON_UNIQUE'] === 0, 'columns' => []];
            $indexes[$key]['columns'][] = $row['COLUMN_NAME'];
        }
        ksort($indexes);
        $keys = $expected['indexes'];
        ksort($keys);
        if ($indexes !== $keys) {
            throw new RuntimeException('Unexpected index definitions for '.$suffix.'.');
        }
        // This baseline does not include foreign keys, check constraints or triggers.
        if ((int)$this->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')", [$table])->fetchColumn() !== 0 ||
            (int)$this->query('SELECT COUNT(*) FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND BINARY EVENT_OBJECT_TABLE=?', [$table])->fetchColumn() !== 0) {
            throw new RuntimeException('Unexpected constraints or triggers for '.$suffix.'.');
        }
    }

    public function verifyManifest(array $expected): void
    {
        $tables = $this->tables();
        foreach ($tables as $suffix => $_) {
            if (!isset($expected[$suffix])) {
                throw new RuntimeException('Unrecognized Phurl table '.$suffix.'.');
            }
        }
        foreach ($expected as $suffix => $definition) {
            if (!isset($tables[$suffix])) {
                throw new RuntimeException('Missing expected table '.$suffix.'. Initialize a fresh database or restore a verified Phurl-ng backup.');
            }
            $this->verifyTable($suffix, $definition);
        }
    }

    /**
     * Validate a strictly additive migration and its retryable partial DDL.
     * A newly added table may exist only with the exact target definition and
     * no records; that is the safe, recognized interrupted-DDL state.
     */
    public function verifyAdditivePending(array $source, array $target): void
    {
        $tables = $this->tables();
        foreach ($source as $suffix => $definition) {
            if (!isset($target[$suffix]) || $target[$suffix] !== $definition) {
                throw new RuntimeException('Non-additive change requires a migration-specific precondition.');
            }
            if (!isset($tables[$suffix])) {
                throw new RuntimeException('Missing expected table '.$suffix.'. Initialize a fresh database or restore a verified Phurl-ng backup.');
            }
            $this->verifyTable($suffix, $definition);
        }
        foreach ($tables as $suffix => $_) {
            if (!isset($target[$suffix])) {
                throw new RuntimeException('Unrecognized Phurl table '.$suffix.'.');
            }
            if (!isset($source[$suffix])) {
                $this->verifyTable($suffix, $target[$suffix]);
                if ((int)$this->query('SELECT COUNT(*) FROM '.$this->table($suffix))->fetchColumn() !== 0) {
                    throw new RuntimeException('Unexpected data in an unstamped migration table.');
                }
            }
        }
    }
}
