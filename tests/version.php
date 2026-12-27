<?php
require __DIR__.'/../includes/version.php';
function check_version($condition,$name) {
    if (!$condition) { fwrite(STDERR,"FAIL: ".$name.PHP_EOL); exit(1); }
}
check_version(phurl_parse_version(phurl_ng_version()) !== null,'VERSION file is valid');
foreach (['1.2','01.2.3','1.2.3-01','1.2.3-','1.2.3<script>','v1.2.3/evil','1.2.3-rc..1'] as $bad) {
    check_version(phurl_parse_version($bad)===null,'invalid version rejected');
}
function cmp_version($a,$b) {return phurl_compare_versions(phurl_parse_version($a),phurl_parse_version($b));}
check_version(cmp_version('1.2.3','1.2.3-rc.1')>0,'stable beats RC');
check_version(cmp_version('1.2.3-rc.10','1.2.3-rc.2')>0,'numeric comparison');
check_version(cmp_version('1.2.3+foo','1.2.3+bar')===0,'build metadata ignored');
check_version(cmp_version('1.2.3-alpha.1','1.2.3-alpha.beta')<0,'numeric identifiers before strings');
check_version(cmp_version('1.2.3-alpha','1.2.3-alpha.1')<0,'shorter matching prerelease lower');
check_version(cmp_version('2.0.0','1.999.999')>0,'major precedence');
$fixtures=[
 ['tag_name'=>'v0.2.0-rc.1','draft'=>false,'prerelease'=>true],
 ['tag_name'=>'v0.1.1','draft'=>false,'prerelease'=>false],
 ['tag_name'=>'v9.0.0','draft'=>true,'prerelease'=>false],
 ['tag_name'=>'v1.0<script>','draft'=>false,'prerelease'=>false],
 ['tag_name'=>'0.3.0-rc.1','draft'=>false,'prerelease'=>false],
 ['tag_name'=>'v0.1.0','draft'=>false,'prerelease'=>false],
];
check_version(phurl_latest_release($fixtures,'0.1.0')==='0.1.1','stable users ignore prereleases and drafts');
check_version(phurl_latest_release($fixtures,'0.1.0-dev.1')==='0.3.0-rc.1','development users see development releases');
check_version(phurl_latest_release([], '0.1.0-dev.1')===null,'no public release handled');
check_version(phurl_latest_release([['tag_name'=>'v1.2.3']], '0.1.0')===null,'malformed metadata ignored');
echo "Phurl-ng SemVer and GitHub release selection fixtures passed.\n";
$last=['status'=>'ok','latest'=>'99.0.0','checked_at'=>1000,'successful_at'=>1000];
check_version(!phurl_release_due($last,false,1001),'fresh auto cache');
check_version(phurl_release_due($last,true,1060),'manual cooldown ends');
check_version(phurl_release_due($last,false,22600),'automatic six-hour refresh');
$failed=phurl_release_result(['status'=>'unavailable','latest'=>null,'reason'=>'network'],$last,1100);
check_version($failed['latest']==='99.0.0' && $failed['successful_at']===1000,'failure preserves last successful metadata');
check_version(!phurl_release_due($failed,false,1999) && phurl_release_due($failed,false,2000),'failure backoff');
$status=phurl_release_status($failed);
check_version($status['available'] && $status['state']==='available' && str_contains($status['message'],'Unable to check GitHub'),'stale newer release stays visible on failure');
check_version(phurl_release_status(['status'=>'unavailable','checked_at'=>time()])['state']==='warning','inline failure without cached release');
echo "Release cache, failure backoff, and notification fixtures passed.\n";
