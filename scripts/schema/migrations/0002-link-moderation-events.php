<?php
declare(strict_types=1);

use Phurl\Schema\Migration;
use Phurl\Schema\Inspector;

// Immutable version 2: only append the administrator moderation audit table.
// Safe to retry only from exact v1, with a missing or exact empty v2 table.
return new Migration(
    2,
    'link-moderation-events',
    static function (array $source): array {
        $source['link_moderation'] = [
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
                'link_events' => ['unique' => false, 'columns' => ['link_id', 'event_id']],
            ],
        ];
        return $source;
    },
    static function (Inspector $db, array $source, array $target): void {
        $db->verifyAdditivePending($source, $target);
    },
    static function (Inspector $db, array $source, array $target): void {
        if (!isset($db->tables()['link_moderation'])) {
            $db->query('CREATE TABLE '.$db->table('link_moderation')." (
                event_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                link_id int unsigned NOT NULL,
                actor_id int NOT NULL,
                action enum('quarantine','reactivate') NOT NULL,
                reason varchar(500) NOT NULL,
                occurred_at datetime NOT NULL,
                KEY link_events (link_id,event_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }
);
