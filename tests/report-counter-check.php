<?php
// Isolated CI fixture after tests/reports.sh: direct synthetic transport peers,
// never forwarded headers, live URLs or real requesters.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
function must(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function report_count_attempts(string $bucket): int {
    return (int)db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?",
        [abuse_report_rate_bucket($bucket)])->fetchColumn();
}
function report_attempt(string $ip): bool {
    return consume_report_limit(['REMOTE_ADDR'=>$ip], $retry);
}
must(report_count_attempts('instance')===5, 'HTTP source denials consumed global report slots');
must((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn()===1,
    'Unexpected retained report count');
for ($i=0; $i<5; $i++) must(report_attempt('192.0.2.99'), 'Independent IPv4 source blocked');
for ($i=0; $i<10; $i++) must(!report_attempt('::ffff:192.0.2.99'), 'IPv4-mapped address escaped limit');
must(report_count_attempts('instance')===10, 'Denied IPv4-mapped attempts consumed global budget');
for ($i=1; $i<=5; $i++) must(report_attempt('2001:db8:aa:bb::'.$i), 'Independent native IPv6 source blocked');
must(!report_attempt('2001:db8:aa:bb::abcd'), 'IPv6 /64 source escaped quota');
must(report_count_attempts('instance')===15, 'Denied IPv6 attempt consumed global budget');

// Real concurrent DB transactions via independent PHP processes. The child
// IP string is a synthetic argument, not client-controlled header input.
function workers(array $ips, int $attempts): int {
    $program = <<<'PHP'
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
$count = 0;
for ($i=0; $i<(int)$argv[2]; $i++) {
    if (consume_report_limit(['REMOTE_ADDR'=>$argv[1]], $retry)) $count++;
}
echo $count;
PHP;
    $children=[];
    foreach ($ips as $ip) {
        $p=proc_open([PHP_BINARY,'-r',$program,$ip,(string)$attempts],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        must(is_resource($p), 'Could not start quota test worker');
        fclose($pipes[0]);
        $children[]=[$p,$pipes[1],$pipes[2]];
    }
    $total=0;
    foreach ($children as [$p,$stdout,$stderr]) {
        $out=stream_get_contents($stdout);
        $err=stream_get_contents($stderr);
        fclose($stdout); fclose($stderr);
        must(proc_close($p)===0 && ctype_digit($out), 'Quota worker failed: '.$err);
        $total+=(int)$out;
    }
    return $total;
}
must(workers(array_fill(0,4,'198.51.100.31'),3)===5,'Parallel single source exceeded its 5 slots or was under-admitted');
must(report_count_attempts('instance')===20,'Parallel source denials changed global count');
$peers=array_map(static fn($i)=>'203.0.113.'.$i,range(1,18));
must(workers($peers,6)===80,'Parallel distinct source requests did not fill exact remaining global allowance');
must(report_count_attempts('instance')===100,'Instance quota not exactly saturated');
foreach ($peers as $peer) must(report_count_attempts('source:'.api_rate_source(['REMOTE_ADDR'=>$peer]))<=5,'Parallel source exceeded its 5 slots');
must(!report_attempt('203.0.113.99'),'Instance overflow admitted');
must(report_count_attempts('source:'.api_rate_source(['REMOTE_ADDR'=>'203.0.113.99']))===0,'Denied source created/spent its bucket');
must((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn()===1,'Synthetic quota test retained reports');
echo "Atomic report quota passed: denials preserve independent/global capacity; IPv4/v6 normalization and parallel caps verified.\n";
