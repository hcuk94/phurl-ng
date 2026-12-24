<?php
require __DIR__.'/../includes/config.php';
require __DIR__.'/../includes/functions.php';
require __DIR__.'/url-policy.php';
function test($condition, $message) {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
test(valid_alias('Ab_12-custom'), 'valid alias');
test(!valid_alias('admin') && !valid_alias('bad/path') && !valid_alias('a-'), 'reserved and invalid aliases');
test(valid_destination('https://example.org/a?x=one%20two'), 'valid destination');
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
$pdo->rollBack();
global $pdo;
$pdo->beginTransaction();
for ($n=1;$n<=6;$n++){ db_query("INSERT INTO ".DB_PREFIX."stats (alias,country,clicks) VALUES (?,?,?)", ['summary-fixture','Region'.$n,$n]); }
$summary=phurl_click_summary('summary-fixture');
test($summary['clicks']===21 && count($summary['regions'])===5 && $summary['regions'][0]['clicks']===6,'aggregate total includes omitted regions');
$pdo->rollBack();
require __DIR__.'/rate-limits.php';
echo "Security and database smoke passed.\n";
