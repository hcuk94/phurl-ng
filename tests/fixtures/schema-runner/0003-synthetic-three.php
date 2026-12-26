<?php
declare(strict_types=1);

use Phurl\Schema\Migration;
use Phurl\Schema\Inspector;

// Synthetic test-only migration, never shipped in the application catalogue.
return new Migration(
    3,
    'synthetic-three',
    static function (array $previous): array {
        $previous['runner_test_three'] = [
            'columns' => ['id' => ['type' => 'int', 'nullable' => false]],
            'indexes' => ['PRIMARY' => ['unique' => true, 'columns' => ['id']]],
        ];
        return $previous;
    },
    static function (Inspector $db, array $source, array $target): void {
        $db->verifyAdditivePending($source, $target);
    },
    static function (Inspector $db, array $source, array $target): void {
        if (!isset($db->tables()['runner_test_three'])) {
            $db->query('CREATE TABLE '.$db->table('runner_test_three').' (id int NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    }
);
