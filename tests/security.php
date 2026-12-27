<?php
require __DIR__.'/../includes/config.php';
require __DIR__.'/../includes/functions.php';
require __DIR__.'/url-policy.php';
require __DIR__.'/../includes/stats-geography.php';
function test($condition, $message) {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
test(valid_alias('Ab_12-custom'), 'valid alias');
test(!valid_alias('admin') && !valid_alias('bad/path') && !valid_alias('a-'), 'reserved and invalid aliases');
test(valid_destination('https://example.org/a?x=one%20two'), 'valid destination');
test(\Phurl\Links\UrlPolicy::normalizeDestination('example.org/a?x=one%20two',false)==='https://example.org/a?x=one%20two','validated implicit HTTPS');
test(\Phurl\Links\UrlPolicy::normalizeDestination('https://example.org/a',false)==='https://example.org/a','explicit HTTPS survives');
test(\Phurl\Links\UrlPolicy::normalizeDestination('mailto:contact@example.invalid',true)==='mailto:contact@example.invalid','explicit compatible mailto');
test(\Phurl\Links\UrlPolicy::normalizeDestination('mailto:contact@example.invalid',false)===null,'mailto disabled stays denied');
foreach (['','javascript:alert(1)','https://name:pass@example.org',"example.org/\r\nX: test",'file:///etc/passwd'] as $bad) {
    test(\Phurl\Links\UrlPolicy::normalizeDestination($bad,false)===null,'normalization rejects unsafe syntax');
}
$fixture='<script>alert(1)</script>&"';
$encoded=phurl_encode_json(['message'=>$fixture]);
test(!str_contains($encoded,'<') && !str_contains($encoded,'>') && !str_contains($encoded,'&') && json_decode($encoded,true)['message']===$fixture,'JSON encoding round-trip and HTML metacharacters');
$oldErrors=$_ERROR;
$_ERROR=[$fixture.'<br />'];
ob_start(); print_errors(); $rendered=ob_get_clean();
$_ERROR=$oldErrors;
test(!str_contains($rendered,'<script>') && str_contains($rendered,'&lt;script&gt;') && str_contains($rendered,'<br>'),'diagnostic HTML escapes content and renders its own line break');

foreach (['javascript:alert(1)','file:///etc/passwd','https://name:pass@example.org','https://example.org/a b',"https://example.org/\r\nX: test",'https://example.org\\@example.net/'] as $bad) {
    test(!valid_destination($bad), 'unsafe destination rejected');
}
test(parse_link_expiry('') === null, 'clear expiry');
test(parse_link_expiry('2028-02-29T12:34') === '2028-02-29 12:34:00', 'normalize valid leap date');
test(parse_link_expiry('2028-02-29T12:34:56') === '2028-02-29 12:34:56', 'preserve seconds');
foreach (['2026-02-30T05:30','2026-13-01 00:00:00','0000-01-01 00:00:00','2026-01-01T12:00Z',"2026-01-01\0"] as $badExpiry) {
    $rejected = false;
    try { parse_link_expiry($badExpiry); } catch (InvalidArgumentException $e) { $rejected = true; }
    test($rejected, 'invalid expiry rejected');
}
// The same stored UTC instant must expire in every PHP default timezone,
// including DST transitions and areas with partial-hour offsets.
$previousTimezone = date_default_timezone_get();
$expiry = '2026-10-25 01:30:00';
$instant = (new DateTimeImmutable($expiry, new DateTimeZone('UTC')))->getTimestamp();
foreach (['UTC','Europe/London','America/Los_Angeles','Asia/Kathmandu','Pacific/Auckland'] as $timezone) {
    date_default_timezone_set($timezone);
    test(!phurl_link_expired($expiry,$instant-1), 'expiry before UTC boundary in '.$timezone);
    test(phurl_link_expired($expiry,$instant) && phurl_link_expired($expiry,$instant+1), 'expiry at/after UTC boundary in '.$timezone);
    test(!phurl_link_expired(null,$instant) && !phurl_link_expired('0000-00-00 00:00:00',$instant), 'no-expiry sentinel in '.$timezone);
    test(phurl_link_expired('2026-02-30 01:30:00',$instant) && phurl_link_expired('',$instant), 'malformed stored expiry fails closed');
}
date_default_timezone_set($previousTimezone);
test(valid_site_origin('https://example.org'), 'HTTPS origin');
test(!valid_site_origin('mailto:contact@example.invalid'), 'mail address never accepted as site origin');
test(valid_destination('mailto:contact+tag@example.invalid') === PHURL_ALLOW_MAILTO, 'mail addresses opt-in');
foreach (['mailto:one@example.invalid,two@example.invalid','mailto:one@example.invalid?subject=test','mailto:one@example.invalid?bcc=other@example.invalid','mailto:one%0d%0a@example.invalid','mailto://one@example.invalid','mailto:one@example.invalid#fragment','ftp://example.invalid','ftps://example.invalid','news://example.invalid','mms://example.invalid','rtmp://example.invalid','rtmpt://example.invalid','e2dk://example.invalid','ed2k://example.invalid','data:text/html,test'] as $bad) {
    test(!valid_destination($bad), 'unsafe or unsupported legacy handler rejected');
}
test(!valid_site_origin('http://example.org') && !valid_site_origin('https://example.org/other'), 'invalid origin rejected');
$first=hashPassword('testing-password-123');
$second=hashPassword('testing-password-123');
test($first !== $second && verifyPassword('testing-password-123',$first) && !verifyPassword('wrong',$first), 'password hashing');
db_connect();
test(db_fetch_row(db_query('SELECT ?', ['a\' OR 1=1 --']))[0] === 'a\' OR 1=1 --','bound SQL data');
test(db_fetch_row(db_query('SELECT COUNT(*) FROM '.DB_PREFIX.'users'))[0] == 2, 'clean provisioned accounts');
test(!valid_link_password(str_repeat('a', 11)) && valid_link_password(str_repeat('a', 12))
    && valid_link_password(str_repeat('a', 512)) && !valid_link_password(str_repeat('a', 513)), 'link password byte limits');
global $pdo;
$pdo->beginTransaction();
$owner = db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE type='a' AND id<>1")->fetchColumn();
$raw = 'ci-db-protected-link-password';
$hash = hashPassword($raw);
$fixtureId = insert_url('https://example.invalid/db-protection', 'db-protect-c', 'db-protect-a', $owner, '2099-06-01 12:30:45', $hash);
$fixture = db_fetch_assoc(db_query("SELECT password,expire_date FROM ".DB_PREFIX."urls WHERE id=?", [$fixtureId]));
test($fixture['password'] !== $raw && verifyPassword($raw, $fixture['password']) && $fixture['expire_date'] === '2099-06-01 12:30:45', 'atomic insert persists hash and expiry');
// #183: read the real pending-review input using isolated report fixtures.
// Keep this in the existing transaction; no persistent fixture or runtime flag.
$unreportedId = insert_url('https://example.invalid/unreported', 'db-report-other', '', $owner);
test(!phurl_link_has_unresolved_reports($fixtureId) && !phurl_link_has_unresolved_reports($unreportedId), 'no accepted report means no pending review');
$reportIds=[];
foreach (['phishing','other'] as $category) {
    db_query("INSERT INTO ".DB_PREFIX."abuse_reports (link_id,category,details,created_at) VALUES (?,?,'synthetic only',UTC_TIMESTAMP())", [$fixtureId,$category]);
    $reportIds[]=db_insert_id();
}
test(phurl_link_has_unresolved_reports($fixtureId) && !phurl_link_has_unresolved_reports($unreportedId), 'only the reported link is pending; multiple accepted reports count');
foreach ($reportIds as $reportId) {
    db_query("UPDATE ".DB_PREFIX."abuse_reports SET status='reviewed',reviewed_by=2,reviewed_at=UTC_TIMESTAMP(),review_reason='synthetic review' WHERE report_id=?", [(int)$reportId]);
}
test(phurl_link_has_unresolved_reports($fixtureId), 'reviewed reports still need explicit resolution');
db_query("UPDATE ".DB_PREFIX."abuse_reports SET status='resolved',resolved_by=2,resolved_at=UTC_TIMESTAMP(),resolve_reason='synthetic resolution' WHERE report_id=?", [(int)$reportIds[0]]);
test(phurl_link_has_unresolved_reports($fixtureId), 'one outstanding report keeps the decision pending');
db_query("UPDATE ".DB_PREFIX."abuse_reports SET status='resolved',resolved_by=2,resolved_at=UTC_TIMESTAMP(),resolve_reason='synthetic resolution' WHERE report_id=?", [(int)$reportIds[1]]);
test(!phurl_link_has_unresolved_reports($fixtureId), 'all reports explicitly resolved clears pending input');
db_query("INSERT INTO ".DB_PREFIX."abuse_reports (link_id,category,details,created_at) VALUES (?,'other','synthetic new report',UTC_TIMESTAMP())", [$fixtureId]);
test(phurl_link_has_unresolved_reports($fixtureId), 'new accepted report reopens pending input');
test(get_link('db-protect-a')!==false && get_link('db-protect-c')!==false, 'read-only decision does not alter link eligibility or aliases');
// Actual link lookup must agree with the UTC SQL expiry policy and UI helper.
$nearPast=gmdate('Y-m-d H:i:s',time()-60);
$nearFuture=gmdate('Y-m-d H:i:s',time()+300);
insert_url('https://example.invalid/past', 'utc-past-c', 'utc-past-a', $owner, $nearPast);
insert_url('https://example.invalid/future', 'utc-future-c', 'utc-future-a', $owner, $nearFuture);
foreach (['America/Los_Angeles','Asia/Kathmandu'] as $timezone) {
    date_default_timezone_set($timezone);
    test(get_link('utc-past-a')===false, 'expired UTC link never resolves in '.$timezone);
    test(get_link('utc-future-a')!==false, 'future UTC link resolves in '.$timezone);
}
date_default_timezone_set($previousTimezone);
$pdo->rollBack();
global $pdo;
$pdo->beginTransaction();
for ($n=1;$n<=6;$n++){ db_query("INSERT INTO ".DB_PREFIX."stats (alias,country,clicks) VALUES (?,?,?)", ['summary-fixture','Region'.$n,$n]); }
$summary=phurl_click_summary('summary-fixture');
test($summary['clicks']===21 && count($summary['regions'])===5 && $summary['regions'][0]['clicks']===6,'aggregate total includes omitted regions');
$geometry=phurl_map_geometry();
test(count($geometry)===177,'offline map geometry present');
test(count(array_filter($geometry,fn($shape)=>$shape['code']==='FR'))===1,'France (historical exception) mapped');
test(count(array_filter($geometry,fn($shape)=>$shape['code']==='GB'))===1,'UK mapped');
foreach ($geometry as $shape) {
    test(preg_match('/^[MLZ0-9.,-]+$/D',$shape['d'])===1,'map path contains only projected geometry');
}
foreach (['GB'=>10,'FR'=>7,'US'=>5,'DE'=>4,'ES'=>3,'IT'=>2,'Unknown'=>8] as $country=>$clicks) {
    db_query("INSERT INTO ".DB_PREFIX."stats (alias,country,clicks) VALUES (?,?,?)",['geo-fixture',$country,$clicks]);
}
$geoSummary=phurl_click_summary('geo-fixture');
$public=phurl_country_summary('geo-fixture',false,$geoSummary);
$owner=phurl_country_summary('geo-fixture',true,$geoSummary);
test(count($public)===4 && count($owner)===6,'public top-five exposure and complete owner geography');
test(array_column($owner,'clicks','code')['GB']===10 && !isset(array_column($owner,'clicks','code')['Unknown']),'known country count and honest unknown');
test(array_sum(array_column(phurl_pie_segments($geoSummary),'clicks'))===$geoSummary['clicks'],'pie preserves total including other');
test(phurl_map_level(0,10)===0 && phurl_map_level(1,10)===1 && phurl_map_level(10,10)===5,'bounded relative map levels');
$pdo->rollBack();
require __DIR__.'/rate-limits.php';
echo "Security and database smoke passed.\n";
