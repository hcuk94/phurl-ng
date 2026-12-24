<?php
require __DIR__.'/../includes/config.php';
require __DIR__.'/../includes/functions.php';
function test($condition, $message) {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
test(valid_alias('Ab_12-custom'), 'valid alias');
test(!valid_alias('admin') && !valid_alias('bad/path') && !valid_alias('a-'), 'reserved and invalid aliases');
test(valid_destination('https://example.org/a?x=one%20two'), 'valid destination');
foreach (['javascript:alert(1)','file:///etc/passwd','https://name:pass@example.org','https://example.org/a b',"https://example.org/\r\nX: test",'https://example.org\\@example.net/'] as $bad) {
    test(!valid_destination($bad), 'unsafe destination rejected');
}
test(valid_site_origin('https://example.org'), 'HTTPS origin');
test(!valid_site_origin('http://example.org') && !valid_site_origin('https://example.org/other'), 'invalid origin rejected');
$first=hashPassword('testing-password-123');
$second=hashPassword('testing-password-123');
test($first !== $second && verifyPassword('testing-password-123',$first) && !verifyPassword('wrong',$first), 'password hashing');
db_connect();
test(db_fetch_row(db_query('SELECT ?', ['a\' OR 1=1 --']))[0] === 'a\' OR 1=1 --','bound SQL data');
test(db_fetch_row(db_query('SELECT COUNT(*) FROM '.DB_PREFIX.'users'))[0] == 2, 'clean provisioned accounts');
echo "Security and database smoke passed.\n";
