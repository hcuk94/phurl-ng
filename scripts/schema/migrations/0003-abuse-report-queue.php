<?php
declare(strict_types=1);

use Phurl\Schema\Migration;
use Phurl\Schema\Inspector;

// Immutable version 3 adds the report queue, preserving moderation events.
// Only exact v2 or the exact empty unstamped v3 table is recognized.
return new Migration(
    3,
    'abuse-report-queue',
    static function (array $source): array {
        $source['abuse_reports'] = [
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
                'report_queue' => ['unique' => false, 'columns' => ['status', 'report_id']],
                'report_link' => ['unique' => false, 'columns' => ['link_id', 'report_id']],
            ],
        ];
        return $source;
    },
    static function (Inspector $db, array $source, array $target): void {
        $db->verifyAdditivePending($source, $target);
    },
    static function (Inspector $db, array $source, array $target): void {
        if (!isset($db->tables()['abuse_reports'])) {
            $db->query('CREATE TABLE '.$db->table('abuse_reports')." (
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
    }
);
