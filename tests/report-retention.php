<?php
// Only called by the isolated native/container CI with its synthetic database.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
function must(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$script=is_file(getcwd().'/scripts/report-retention.php') ? getcwd().'/scripts/report-retention.php' : '/opt/phurl/report-retention.php';
$dir=sys_get_temp_dir().'/phurl-report-retention-'.bin2hex(random_bytes(10));
must(mkdir($dir,0700),'Create private fixture archive directory');
function command(array $args, int $expected): string {
    global $script;
    $p=proc_open(array_merge([PHP_BINARY,$script],$args),
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    must(is_resource($p),'Start retention CLI');
    fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);
    $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code=proc_close($p);
    must($code===$expected,'Unexpected retention CLI exit '.$code.': '.$err);
    return $out;
}
function read_report(string $id) {
    return db_query("SELECT * FROM ".DB_PREFIX."abuse_reports WHERE report_id=?",[$id])->fetch();
}
function add_fixture(int $link, int $actor, string $status, bool $old, string $name): string {
    $created=gmdate('Y-m-d H:i:s',time()-100*86400);
    $resolved=$old ? gmdate('Y-m-d H:i:s',time()-91*86400) : gmdate('Y-m-d H:i:s');
    db_query("INSERT INTO ".DB_PREFIX."abuse_reports
        (link_id,category,details,created_at,status,reviewed_by,reviewed_at,review_reason,resolved_by,resolved_at,resolve_reason)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)",[$link,'other',$name,$created,$status,
            $status==='pending'?null:$actor,$status==='pending'?null:$created,$status==='pending'?null:'retention-review-test',
            $status==='resolved'?$actor:null,$status==='resolved'?$resolved:null,$status==='resolved'?'retention-resolution-test':null]);
    return (string)db_insert_id();
}
try {
    $link=(int)db_query("SELECT id FROM ".DB_PREFIX."urls WHERE alias='report-fixture'")->fetchColumn();
    $actor=(int)db_query("SELECT id FROM ".DB_PREFIX."users WHERE uname='testadmin'")->fetchColumn();
    must($link>0 && $actor>1,'Synthetic HTTP fixtures required');
    $old=add_fixture($link,$actor,'resolved',true,'retention-old');
    $recent=add_fixture($link,$actor,'resolved',false,'retention-recent');
    $pending=add_fixture($link,$actor,'pending',true,'retention-pending');
    $reviewed=add_fixture($link,$actor,'reviewed',true,'retention-reviewed');
    $old2=add_fixture($link,$actor,'resolved',true,'retention-old-second');
    $auditBefore=db_query("SELECT * FROM ".DB_PREFIX."link_moderation ORDER BY event_id")->fetchAll();
    $countBefore=(int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn();
    $archive=$dir.'/valid.json';
    command(['--archive','90',$archive],0);
    must(read_report($old)!==false && read_report($old2)!==false,'Archive changed database');
    must((fileperms($archive)&0777)===0600,'Archive not private');
    $data=json_decode(file_get_contents($archive),true,32,JSON_THROW_ON_ERROR);
    must(count($data['rows'])===2,'Incorrect eligible archive row count');
    must(array_column($data['rows'],'report_id')===[$old,$old2],'Archive selected incorrect IDs');
    must($data['rows'][0]['review_reason']==='retention-review-test' && $data['rows'][0]['resolve_reason']==='retention-resolution-test','Archive lost audit');
    command(['--archive','90',$archive],1);
    command(['--prune',$archive],1);
    $modified=$data;
    $modified['rows'][1]['resolve_reason']='tampered-reason';
    $wrong=$dir.'/wrong.json';
    file_put_contents($wrong,json_encode($modified,JSON_THROW_ON_ERROR)); chmod($wrong,0600);
    command(['--prune',$wrong,'--confirm-verified-backup-and-archive'],1);
    must(read_report($old)!==false && read_report($old2)!==false,'Mismatch was not atomic');
    command(['--prune',$archive,'--confirm-verified-backup-and-archive'],0);
    must(!read_report($old) && !read_report($old2),'Archived resolved rows not removed');
    foreach ([$recent,$pending,$reviewed] as $id) must((bool)read_report($id),'Ineligible report removed');
    must((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn()===$countBefore-2,'Capacity not restored by exactly two rows');
    must($auditBefore===db_query("SELECT * FROM ".DB_PREFIX."link_moderation ORDER BY event_id")->fetchAll(),'Link moderation history altered');
    command(['--prune',$archive,'--confirm-verified-backup-and-archive'],1);
    must(is_file($archive),'Archive unexpectedly removed');
    echo "Explicit archive/prune restores capacity, preserves full audit and ineligible rows; mismatch refusal atomic.\n";
} finally {
    foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
    rmdir($dir);
}
