<?php
// Read-only isolated CI assertion after tests/reports.sh. No live requests.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
$attempts=db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?", [hash('sha256','abuse-report:instance')])->fetchColumn();
if ((int)$attempts!==100) { fwrite(STDERR,"Instance report cap not saturated exactly.\n"); exit(1); }
$count=db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn();
if ((int)$count!==1) { fwrite(STDERR,"Unexpected retained report count.\n"); exit(1); }
echo "Instance report quota clamped at 100; missing and rate-limited reports not retained.\n";
