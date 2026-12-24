<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// The first version records the known modern Phurl-ng schema; it never
// imports or rewrites legacy application records.
const SCHEMA_VERSION = 3;
const MIGRATIONS = [1 => 'baseline-phurl-ng', 2 => 'link-moderation-events', 3 => 'abuse-report-queue'];
$args = array_slice($argv, 1);
$check = $args === ['--check'];
$apply = $args === ['--apply'] || $args === ['--apply', '--adopt-unversioned'];
$adopt = in_array('--adopt-unversioned', $args, true);
if (!$check && !$apply) {
    fwrite(STDERR, "Usage: php scripts/migrate.php --check | --apply [--adopt-unversioned]\n");
    exit(1);
}
require_once __DIR__.'/../includes/config.php';

function manifest(): array
{
    // Baseline tables plus versioned additions. Keep older contracts immutable.
    return [
        'api' => [
            'columns' => [
                'apiKey' => ['type' => 'varchar(32)', 'nullable' => false],
                'time' => ['type' => 'int', 'nullable' => false],
                'remain' => ['type' => 'int', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['apiKey']],
            ],
        ],
        'options' => [
            'columns' => [
                'option' => ['type' => 'varchar(64)', 'nullable' => false],
                'value' => ['type' => 'text', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['option']],
            ],
        ],
        'passReset' => [
            'columns' => [
                'uId' => ['type' => 'int', 'nullable' => false],
                'temp_pass' => ['type' => 'varchar(255)', 'nullable' => false],
                'create_time' => ['type' => 'datetime', 'nullable' => false],
                'ip' => ['type' => 'text', 'nullable' => false],
                'hash' => ['type' => 'char(64)', 'nullable' => false, 'collation' => 'ascii_bin'],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['uId']],
                'hash' => ['unique' => true, 'columns' => ['hash']],
            ],
        ],
        'session' => [
            'columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'auto' => true],
                'session' => ['type' => 'varchar(64)', 'nullable' => false],
                'uId' => ['type' => 'int', 'nullable' => false],
                'ip' => ['type' => 'varchar(45)', 'nullable' => false],
                'time' => ['type' => 'int', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['id']],
                'session' => ['unique' => true, 'columns' => ['session']],
                'uId' => ['unique' => false, 'columns' => ['uId']],
                'time' => ['unique' => false, 'columns' => ['time']],
            ],
        ],
        'settings' => [
            'columns' => [
                'last_number' => ['type' => 'bigint unsigned', 'nullable' => false],
            ],
            'indexes' => [
                'last_number' => ['unique' => false, 'columns' => ['last_number']],
            ],
        ],
        'stats' => [
            'columns' => [
                'alias' => ['type' => 'varchar(40)', 'nullable' => false, 'collation' => 'utf8mb4_bin'],
                'country' => ['type' => 'varchar(32)', 'nullable' => false],
                'clicks' => ['type' => 'bigint unsigned', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['alias', 'country']],
            ],
        ],
        'urls' => [
            'columns' => [
                'id' => ['type' => 'int unsigned', 'nullable' => false, 'auto' => true],
                'url' => ['type' => 'text', 'nullable' => false, 'collation' => 'utf8mb4_bin'],
                'code' => ['type' => 'varchar(20)', 'nullable' => false, 'collation' => 'utf8mb4_bin'],
                'alias' => ['type' => 'varchar(40)', 'nullable' => false, 'collation' => 'utf8mb4_bin'],
                'date_added' => ['type' => 'datetime', 'nullable' => false],
                'expire_date' => ['type' => 'datetime', 'nullable' => true],
                'password' => ['type' => 'varchar(255)', 'nullable' => false],
                'ip' => ['type' => 'text', 'nullable' => false],
                'api' => ['type' => 'varchar(32)', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['id']],
                'code' => ['unique' => true, 'columns' => ['code']],
                'alias' => ['unique' => false, 'columns' => ['alias']],
            ],
        ],
        'users' => [
            'columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'auto' => true],
                'uname' => ['type' => 'varchar(45)', 'nullable' => false],
                'fname' => ['type' => 'varchar(45)', 'nullable' => false],
                'lname' => ['type' => 'varchar(45)', 'nullable' => false],
                'email' => ['type' => 'varchar(45)', 'nullable' => false],
                'password' => ['type' => 'varchar(255)', 'nullable' => false],
                'apiKey' => ['type' => 'varchar(32)', 'nullable' => false],
                'api_token_hash' => ['type' => 'char(64)', 'nullable' => true, 'collation' => 'ascii_bin'],
                'type' => ['type' => 'enum(\'n\',\'a\')', 'nullable' => false],
                'suspended' => ['type' => 'enum(\'0\',\'1\')', 'nullable' => false],
                'salt' => ['type' => 'varchar(16)', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['id']],
                'uname' => ['unique' => true, 'columns' => ['uname']],
                'email' => ['unique' => true, 'columns' => ['email']],
                'apiKey' => ['unique' => true, 'columns' => ['apiKey']],
                'api_token_hash' => ['unique' => true, 'columns' => ['api_token_hash']],
            ],
        ],
        'auth_attempts' => [
            'columns' => [
                'bucket' => ['type' => 'char(64)', 'nullable' => false, 'collation' => 'ascii_bin'],
                'expires' => ['type' => 'int unsigned', 'nullable' => false],
                'attempts' => ['type' => 'int unsigned', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['bucket']],
                'expires' => ['unique' => false, 'columns' => ['expires']],
            ],
        ],
        'link_moderation' => [
            'columns' => [
                'event_id' => ['type' => 'bigint unsigned', 'nullable' => false, 'auto' => true],
                'link_id' => ['type' => 'int unsigned', 'nullable' => false],
                'actor_id' => ['type' => 'int', 'nullable' => false],
                'action' => ['type' => "enum('quarantine','reactivate')", 'nullable' => false],
                'reason' => ['type' => 'varchar(500)', 'nullable' => false],
                'occurred_at' => ['type' => 'datetime', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['event_id']],
                'link_events' => ['unique' => false, 'columns' => ['link_id','event_id']],
            ],
        ],
        'abuse_reports' => [
            'columns' => [
                'report_id' => ['type' => 'bigint unsigned', 'nullable' => false, 'auto' => true],
                'link_id' => ['type' => 'int unsigned', 'nullable' => false],
                'category' => ['type' => "enum('phishing','malware','spam','illegal','other')", 'nullable' => false],
                'details' => ['type' => 'varchar(500)', 'nullable' => false],
                'created_at' => ['type' => 'datetime', 'nullable' => false],
                'status' => ['type' => "enum('pending','reviewed','resolved')", 'nullable' => false],
                'reviewed_by' => ['type' => 'int', 'nullable' => true],
                'reviewed_at' => ['type' => 'datetime', 'nullable' => true],
                'review_reason' => ['type' => 'varchar(500)', 'nullable' => true],
                'resolved_by' => ['type' => 'int', 'nullable' => true],
                'resolved_at' => ['type' => 'datetime', 'nullable' => true],
                'resolve_reason' => ['type' => 'varchar(500)', 'nullable' => true],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['report_id']],
                'report_queue' => ['unique' => false, 'columns' => ['status','report_id']],
                'report_link' => ['unique' => false, 'columns' => ['link_id','report_id']],
            ],
        ],
        'schema_migrations' => [
            'columns' => [
                'version' => ['type' => 'smallint unsigned', 'nullable' => false],
                'name' => ['type' => 'varchar(80)', 'nullable' => false, 'collation' => 'ascii_bin'],
                'applied_at' => ['type' => 'timestamp', 'nullable' => false],
            ],
            'indexes' => [
                'PRIMARY' => ['unique' => true, 'columns' => ['version']],
            ],
        ],
    ];
}

function normalizeType(string $type): string
{
    // Integer display widths have no storage semantics.
    return preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', strtolower($type));
}

function query(PDO $pdo, string $sql, array $args = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function schemaTables(PDO $pdo): array
{
    $rows = query($pdo, 'SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll();
    $found = [];
    foreach ($rows as $row) {
        if (!str_starts_with($row['TABLE_NAME'], DB_PREFIX)) continue;
        $name = substr($row['TABLE_NAME'], strlen(DB_PREFIX));
        if ($row['TABLE_TYPE'] !== 'BASE TABLE' || strcasecmp((string)$row['ENGINE'], 'InnoDB') !== 0) {
            throw new RuntimeException('Unexpected type or storage engine for table '.$name.'.');
        }
        $found[$name] = true;
    }
    return $found;
}

function verifyTable(PDO $pdo, string $suffix, array $expected): void
{
    $table = DB_PREFIX.$suffix;
    $rows = query($pdo, 'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?', [$table])->fetchAll();
    $actual = array_column($rows, null, 'COLUMN_NAME');
    if (count($actual) !== count($expected['columns'])) {
        throw new RuntimeException('Unexpected column count for '.$suffix.'.');
    }
    foreach ($expected['columns'] as $name => $column) {
        $row = $actual[$name] ?? null;
        if (!$row || normalizeType($row['COLUMN_TYPE']) !== $column['type'] ||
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
    $rows = query($pdo, 'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, INDEX_TYPE
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table])->fetchAll();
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
    if ((int)query($pdo, "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK')", [$table])->fetchColumn() !== 0 ||
        (int)query($pdo, 'SELECT COUNT(*) FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA=DATABASE() AND BINARY EVENT_OBJECT_TABLE=?', [$table])->fetchColumn() !== 0) {
        throw new RuntimeException('Unexpected constraints or triggers for '.$suffix.'.');
    }
}

function migrate(PDO $pdo, bool $apply, bool $adopt): int
{
    $schema = manifest();
    $tables = schemaTables($pdo);
    $metadataExists = isset($tables['schema_migrations']);
    // A missing/partial schema is an initialization or recovery problem, not
    // something to repair by silently importing the historic database.
    foreach ($tables as $suffix => $_) {
        if (!isset($schema[$suffix])) {
            throw new RuntimeException('Unrecognized Phurl table '.$suffix.'.');
        }
    }
    $current = 0;
    $metadata = '`'.DB_PREFIX.'schema_migrations`';
    if ($metadataExists) {
        verifyTable($pdo, 'schema_migrations', $schema['schema_migrations']);
        $history = $pdo->query('SELECT version, name FROM '.$metadata.' ORDER BY version')->fetchAll();
        foreach ($history as $row) {
            $next = $current+1;
            if (!isset(MIGRATIONS[$next]) || (int)$row['version'] !== $next || $row['name'] !== MIGRATIONS[$next]) {
                throw new RuntimeException('Unsupported or inconsistent migration history. Restore a verified backup or use the matching release.');
            }
            $current = $next;
        }
    }
    // Verify baseline before making any change.
    foreach ($schema as $suffix => $definition) {
        if (in_array($suffix, ['schema_migrations','link_moderation','abuse_reports'], true)) continue;
        if (!isset($tables[$suffix])) throw new RuntimeException('Missing expected table '.$suffix.'.');
        verifyTable($pdo, $suffix, $definition);
    }
    $eventsExist = isset($tables['link_moderation']);
    $events = '`'.DB_PREFIX.'link_moderation`';
    if ($eventsExist) {
        verifyTable($pdo, 'link_moderation', $schema['link_moderation']);
        // Only an empty events table with a version-1 stamp can be an
        // interrupted v2 DDL. Never silently adopt an unknown moderation history.
        if ($current < 1 || ($current < 2 && (int)$pdo->query('SELECT COUNT(*) FROM '.$events)->fetchColumn() !== 0)) {
            throw new RuntimeException('Unexpected moderation table or history.');
        }
    } elseif ($current >= 2) {
        throw new RuntimeException('Missing moderation history table.');
    }
    $reportsExist = isset($tables['abuse_reports']);
    $reports = '`'.DB_PREFIX.'abuse_reports`';
    if ($reportsExist) {
        verifyTable($pdo, 'abuse_reports', $schema['abuse_reports']);
        if ($current < 2 || ($current < 3 && (int)$pdo->query('SELECT COUNT(*) FROM '.$reports)->fetchColumn() !== 0)) {
            throw new RuntimeException('Unexpected abuse report table or history.');
        }
    } elseif ($current >= 3) {
        throw new RuntimeException('Missing abuse report table.');
    }
    if ($current === SCHEMA_VERSION) {
        fwrite(STDOUT, "Schema version ".SCHEMA_VERSION." is current; no changes.\n");
        return 0;
    }
    if (!$apply) {
        fwrite(STDOUT, "Schema upgrade required (".$current." to ".SCHEMA_VERSION."); no changes.\n");
        return 2;
    }
    if ($current === 0) {
        if (!$adopt) throw new RuntimeException('Explicit --adopt-unversioned required after backup and operator verification. No changes.');
        if (!$metadataExists) {
            $pdo->exec('CREATE TABLE '.$metadata.' (
                version smallint unsigned NOT NULL PRIMARY KEY,
                name varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                applied_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        verifyTable($pdo, 'schema_migrations', $schema['schema_migrations']);
        query($pdo, 'INSERT INTO '.$metadata.' (version,name) VALUES (?,?)', [1, MIGRATIONS[1]]);
        $current=1;
    }
    if ($current === 1) {
        if (!$eventsExist) {
            $pdo->exec('CREATE TABLE '.$events." (
                event_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                link_id int unsigned NOT NULL,
                actor_id int NOT NULL,
                action enum('quarantine','reactivate') NOT NULL,
                reason varchar(500) NOT NULL,
                occurred_at datetime NOT NULL,
                KEY link_events (link_id,event_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        verifyTable($pdo, 'link_moderation', $schema['link_moderation']);
        query($pdo, 'INSERT INTO '.$metadata.' (version,name) VALUES (?,?)', [2, MIGRATIONS[2]]);
        $current=2;
    }
    if ($current === 2) {
        if (!$reportsExist) {
            $pdo->exec('CREATE TABLE '.$reports." (
                report_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                link_id int unsigned NOT NULL,
                category enum('phishing','malware','spam','illegal','other') NOT NULL,
                details varchar(500) NOT NULL,
                created_at datetime NOT NULL,
                status enum('pending','reviewed','resolved') NOT NULL DEFAULT 'pending',
                reviewed_by int NULL,
                reviewed_at datetime NULL,
                review_reason varchar(500) NULL,
                resolved_by int NULL,
                resolved_at datetime NULL,
                resolve_reason varchar(500) NULL,
                KEY report_queue (status,report_id),
                KEY report_link (link_id,report_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        verifyTable($pdo, 'abuse_reports', $schema['abuse_reports']);
        query($pdo, 'INSERT INTO '.$metadata.' (version,name) VALUES (?,?)', [3, MIGRATIONS[3]]);
    }
    fwrite(STDOUT, "Upgraded to schema version ".SCHEMA_VERSION."; application records unchanged.\n");
    return 0;

}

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
    // Serialize migration CLIs targeting the same database and prefix.
    // Operators still stop application traffic before applying migrations.
    $lock = 'phurl-schema:'.substr(hash('sha256', DB_NAME."\0".DB_PREFIX), 0, 48);
    if ((int)query($pdo, 'SELECT GET_LOCK(?,10)', [$lock])->fetchColumn() !== 1) {
        throw new RuntimeException('Migration lock unavailable. Try again after the other check or migration completes.');
    }
    try {
        $status = migrate($pdo, $apply, $adopt);
    } finally {
        query($pdo, 'SELECT RELEASE_LOCK(?)', [$lock]);
    }
    exit($status);
} catch (PDOException $e) {
    // Do not include connection details, SQL values or credentials in logs.
    fwrite(STDERR, "Database operation failed; check connectivity, permissions and schema, then rerun --check. SQLSTATE ".(string)$e->getCode()."\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, "Migration refused: ".$e->getMessage()."\n");
    exit(1);
}
