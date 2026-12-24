<?php
// Strictly fresh, disposable Compose test data. No HTTP fixture endpoint.
if (PHP_SAPI !== 'cli' || getenv('PHURL_AUTH_TEST_ISOLATED') !== '1') {
    exit(1);
}
require '/var/www/html/includes/config.php';
require '/var/www/html/includes/functions.php';
db_connect();

function fixture_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Authentication fixture assertion failed: ".$message."\n");
        exit(1);
    }
}

$phase=getenv('PHURL_AUTH_TEST_PHASE');
$users=DB_PREFIX.'users';
$urls=DB_PREFIX.'urls';
$counters=DB_PREFIX.'auth_attempts';
$marker=hash('sha256','auth-concurrency-expired-fixture');
fixture_assert(get_phurl_option('site_url')==='https://short.example', 'test origin');
fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$users." WHERE uname=? AND email=? AND type='a'", ['testadmin','admin@example.invalid'])->fetchColumn()===1, 'isolated synthetic administrator');
if ($phase==='seed') {
    fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$users)->fetchColumn()===2, 'fresh accounts');
    fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$urls)->fetchColumn()===0, 'fresh URLs');
    fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$counters)->fetchColumn()===0, 'fresh counters');
    foreach (['authfixture','authother'] as $user) {
        db_query("INSERT INTO ".$users." (uname,fname,lname,email,password,apiKey) VALUES (?,?,?,?,?,?)",
            [$user,'Synthetic','Fixture',$user.'@example.invalid', hashPassword('ci-auth-password-only'), apiKeyGen(32)]);
    }
    $owner=db_query("SELECT apiKey FROM ".$users." WHERE uname=?", ['authfixture'])->fetchColumn();
    foreach ([['AuthCF01','auth-concurrency-one'],['AuthCF02','auth-concurrency-two']] as [$code,$alias]) {
        db_query("INSERT INTO ".$urls." (url,code,alias,date_added,api,password,ip) VALUES (?,?,?,NOW(),?,?,'')",
            ['https://example.invalid/auth-fixture',$code,$alias,$owner,hashPassword('ci-link-password-only')]);
    }
    echo "Seeded only synthetic accounts and protected links.\n";
    exit;
}
fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$users)->fetchColumn()===4, 'known fixture accounts only');
fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$urls)->fetchColumn()===2, 'known fixture URLs only');
fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$users." WHERE uname IN (?,?) AND email IN (?,?)", ['authfixture','authother','authfixture@example.invalid','authother@example.invalid'])->fetchColumn()===2, 'synthetic login accounts');
fixture_assert((int)db_query("SELECT COUNT(*) FROM ".$urls." WHERE code IN (?,?) AND url=?", ['AuthCF01','AuthCF02','https://example.invalid/auth-fixture'])->fetchColumn()===2, 'synthetic protected links');

if (!preg_match('/^(prepare|prime|verify)-(login|link)$/D', (string)$phase, $m)) exit(1);
[, $action, $kind] = $m;
$isLogin=$kind==='login';
$primary=hash('sha256', $isLogin?'login-user:authfixture':'link-code:AuthCF01');
$secondary=hash('sha256', $isLogin?'login-user:authother':'link-code:AuthCF02');
$limit=$isLogin?12:15;
$number=$isLogin?16:19;
if ($action==='prepare') {
    // This fixture is used only against its own verified disposable database.
    db_query("DELETE FROM ".$counters);
    db_query("INSERT INTO ".$counters." (bucket,expires,attempts) VALUES (?,?,?),(?,?,?)", [$primary,time()-10,$limit,$marker,time()-10,1]);
    echo "Prepared expired synthetic counter and cleanup marker for ".$kind.".\n";
    exit;
}

$rows=db_query("SELECT bucket,attempts,expires FROM ".$counters)->fetchAll(PDO::FETCH_ASSOC);
$map=[];
foreach ($rows as $row) $map[$row['bucket']]=$row;
fixture_assert(!isset($map[$marker]), 'expired cleanup marker removed');
fixture_assert((int)($map[$primary]['attempts']??-1)===$limit, $kind.' primary exact atomic quota');
fixture_assert((int)($map[$primary]['expires']??0)>time()+600 && (int)$map[$primary]['expires']<=time()+900, 'expired primary counter reset to 900-second window');
$source=[];
foreach ($map as $key=>$row) {
    if ($key!==$primary && $key!==$secondary) $source[$key]=$row;
}
fixture_assert(count($source)===1, 'one source bucket, separate from primary/secondary');
$sourceKey=array_key_first($source);
if ($action==='prime') {
    fixture_assert(!isset($map[$secondary]), 'secondary not yet used');
    fixture_assert((int)$source[$sourceKey]['attempts']===$number, 'source counted every concurrent request exactly once');
    // Simulate being one request short of the existing 60-source ceiling
    // without dozens of unnecessary HTTP/password hash attempts.
    db_query("UPDATE ".$counters." SET attempts=59 WHERE bucket=?", [$sourceKey]);
    echo "Verified ".$kind." primary=".$limit.", source=".$number."; primed synthetic source to 59.\n";
    exit;
}
fixture_assert((int)$source[$sourceKey]['attempts']===60, 'source threshold stops at 60');
fixture_assert((int)($map[$secondary]['attempts']??-1)===1, 'secondary only charged for admitted request');
echo "Verified ".$kind." source=60, secondary=1, primary=".$limit.".\n";
