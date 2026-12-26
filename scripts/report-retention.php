<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';

// No scheduled deletion. An operator first creates a bounded local archive,
// verifies and secures a durable copy, then explicitly prunes exactly those
// unchanged, eligible resolved rows. No link or moderation event is modified.
const REPORT_ARCHIVE_MAX = 250;
const REPORT_ARCHIVE_BYTES = 4194304;
const REPORT_ARCHIVE_FIELDS = ['report_id','link_id','category','details','created_at','status',
    'reviewed_by','reviewed_at','review_reason','resolved_by','resolved_at','resolve_reason'];

function retention_fail(): never {
    global $pdo;
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Report maintenance refused or failed. No confirmed prune; verify the database and archive before retrying.\n");
    exit(1);
}

function retention_row(array $row): array {
    $out=[];
    foreach (REPORT_ARCHIVE_FIELDS as $field) {
        if (!array_key_exists($field,$row)) throw new RuntimeException('Invalid report shape');
        $out[$field]=$row[$field]===null ? null : (string)$row[$field];
    }
    return $out;
}
function retention_days(string $input): int {
    if (!ctype_digit($input) || (int)$input<1 || (int)$input>36500) throw new RuntimeException('Invalid days');
    return (int)$input;
}
function retention_cutoff(int $days): string {
    // UTC independent of default PHP or SQL server timezone.
    return (string)db_query("SELECT DATE_FORMAT(DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY), '%Y-%m-%d %H:%i:%s')",[$days])->fetchColumn();
}
function retention_eligible(array $row, string $cutoff): bool {
    return $row['status']==='resolved'
        && $row['reviewed_by']!==null && $row['reviewed_at']!==null && $row['review_reason']!==null
        && $row['resolved_by']!==null && $row['resolved_at']!==null && $row['resolve_reason']!==null
        && $row['resolved_at']<=$cutoff;
}
function retention_path(string $path): string {
    if ($path==='' || $path[0]!=='/' || basename($path)==='.' || basename($path)==='..') {
        throw new RuntimeException('Absolute archive path required');
    }
    $dir=realpath(dirname($path));
    $permissions=$dir===false ? false : fileperms($dir);
    if ($dir===false || !is_dir($dir) || $permissions===false || ($permissions&0077)!==0) {
        throw new RuntimeException('Private archive directory required');
    }
    return rtrim($dir,'/').'/'.basename($path);
}
function retention_archive(string $path, array $payload): void {
    $data=json_encode($payload, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    if (strlen($data)>REPORT_ARCHIVE_BYTES) throw new RuntimeException('Archive exceeds size bound');
    $old=umask(0077);
    try { $h=@fopen($path,'xb'); } finally { umask($old); }
    if ($h===false) throw new RuntimeException('File exists or cannot be created');
    try {
        if ((fstat($h)['mode']&0077)!==0) throw new RuntimeException('Unsafe archive permissions');
        $offset=0;
        while ($offset<strlen($data)) {
            $n=fwrite($h,substr($data,$offset));
            if ($n===false || $n===0) throw new RuntimeException('Incomplete archive write');
            $offset+=$n;
        }
        if (!fflush($h) || !fsync($h)) throw new RuntimeException('Archive sync failed');
    } finally { fclose($h); }
    // No prune occurs here, even if export succeeded; operator verifies a durable backup/copy.
}
function retention_read(string $path): array {
    $permissions=@fileperms($path);
    if (is_link($path) || !is_file($path) || $permissions===false || ($permissions&0077)!==0) throw new RuntimeException('Private regular archive required');
    $data=file_get_contents($path,false,null,0,REPORT_ARCHIVE_BYTES+1);
    if ($data===false || strlen($data)>REPORT_ARCHIVE_BYTES) throw new RuntimeException('Invalid archive size');
    $payload=json_decode($data,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($payload) || ($payload['format'] ?? null)!=='phurl-resolved-reports-v1'
        || !is_int($payload['minimum_age_days'] ?? null) || !is_string($payload['cutoff_utc'] ?? null)
        || !is_array($payload['rows'] ?? null) || !array_is_list($payload['rows'])
        || count($payload['rows'])<1 || count($payload['rows'])>REPORT_ARCHIVE_MAX) {
        throw new RuntimeException('Invalid archive');
    }
    return $payload;
}

$args=array_slice($argv,1);
if (count($args)!==3 || !in_array($args[0],['--archive','--prune'],true)
    || ($args[0]==='--prune' && $args[2]!=='--confirm-verified-backup-and-archive')) {
    fwrite(STDERR, "Usage:\n  php scripts/report-retention.php --archive DAYS /private/archive.json\n  php scripts/report-retention.php --prune /private/archive.json --confirm-verified-backup-and-archive\n");
    exit(1);
}
try {
    db_connect();
    if ((int)db_query("SELECT MAX(version) FROM ".DB_PREFIX."schema_migrations")->fetchColumn()!==3
        || db_query("SELECT name FROM ".DB_PREFIX."schema_migrations WHERE version=3")->fetchColumn()!=='abuse-report-queue') {
        throw new RuntimeException('Version 3 report schema required');
    }
    $target=hash('sha256',DB_NAME."\0".DB_PREFIX."\0".get_phurl_option('site_url'));
    if ($args[0]==='--archive') {
        $days=retention_days($args[1]);
        $path=retention_path($args[2]);
        $cutoff=retention_cutoff($days);
        $rows=db_query("SELECT * FROM ".DB_PREFIX."abuse_reports WHERE status='resolved' AND resolved_at<=?
            AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND review_reason IS NOT NULL
            AND resolved_by IS NOT NULL AND resolved_at IS NOT NULL AND resolve_reason IS NOT NULL
            ORDER BY report_id LIMIT ".REPORT_ARCHIVE_MAX,[$cutoff])->fetchAll();
        if (!$rows) { echo "No eligible resolved reports. No archive created; no records changed.\n"; exit(0); }
        $payload=['format'=>'phurl-resolved-reports-v1','target'=>$target,
            'minimum_age_days'=>$days,'cutoff_utc'=>$cutoff,'rows'=>array_map('retention_row',$rows)];
        retention_archive($path,$payload);
        echo "Archived ".count($rows)." resolved report(s). No database rows changed. Verify a durable, private archive before pruning.\n";
        exit(0);
    }
    $payload=retention_read(retention_path($args[1]));
    if (($payload['target'] ?? null)!==$target) throw new RuntimeException('Archive target mismatch');
    $days=retention_days((string)$payload['minimum_age_days']);
    $cutoff=retention_cutoff($days);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$payload['cutoff_utc'])
        || $payload['cutoff_utc']>$cutoff) throw new RuntimeException('Invalid cutoff');
    // Use the earlier recorded cutoff, never expand the archived selection.
    $cutoff=$payload['cutoff_utc'];
    $pdo->beginTransaction();
    db_query("SELECT last_number FROM ".DB_PREFIX."settings FOR UPDATE");
    $seen=[];
    foreach ($payload['rows'] as $archived) {
        if (!is_array($archived) || !is_string($archived['report_id'] ?? null)
            || !preg_match('/^[1-9][0-9]{0,19}$/D',$archived['report_id']) || isset($seen[$archived['report_id']])) {
            throw new RuntimeException('Invalid archive record');
        }
        $id=$archived['report_id']; $seen[$id]=true;
        $current=db_query("SELECT * FROM ".DB_PREFIX."abuse_reports WHERE report_id=? FOR UPDATE",[$id])->fetch();
        if (!$current || retention_row($current)!==$archived || !retention_eligible($archived,$cutoff)) {
            throw new RuntimeException('Record missing, changed or ineligible');
        }
    }
    // All records are locked and validated before any removal. Any mismatch rolls back the batch.
    foreach (array_keys($seen) as $id) {
        if (db_query("DELETE FROM ".DB_PREFIX."abuse_reports WHERE report_id=? AND status='resolved'",[(string)$id])->rowCount()!==1) {
            throw new RuntimeException('Unexpected prune count');
        }
    }
    $pdo->commit();
    echo "Pruned ".count($seen)." archived resolved report(s). Pending/reviewed reports and link moderation history untouched.\n";
} catch (Throwable $e) {
    // Do not echo report contents, paths, credentials or database diagnostics.
    retention_fail();
}
