<?php
declare(strict_types=1);

use Phurl\Schema\Migration;
use Phurl\Schema\Inspector;

// Immutable v1 contract: adopts only the preceding modern Phurl-ng layout.
// No application rows are imported or changed.
return new Migration(
    1,
    'baseline-phurl-ng',
    static function (array $previous): array {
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
    },
    static function (Inspector $db, array $previous, array $target): void {
        // Version zero has all the modern application tables, but no stamped
        // history. An empty metadata table may remain after interrupted DDL.
        $source = $target;
        unset($source['schema_migrations']);
        $db->verifyAdditivePending($source, $target);
    },
    static function (Inspector $db, array $previous, array $target): void {
        if (!isset($db->tables()['schema_migrations'])) {
            $db->query('CREATE TABLE '.$db->table('schema_migrations').' (
                version smallint unsigned NOT NULL PRIMARY KEY,
                name varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                applied_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    },
    requiresAdoption: true
);
