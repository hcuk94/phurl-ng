<?php
// Run only against the disposable CI database initialized by create-admin.php.
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();

$rateAssert = static function (bool $ok, string $fixture): void {
    if (!$ok) { throw new RuntimeException('Rate-limit fixture failed: '.$fixture); }
};
$rateAssert(api_rate_source(['REMOTE_ADDR'=>'192.0.2.1']) === api_rate_source(['REMOTE_ADDR'=>'::ffff:192.0.2.1']), 'IPv4-mapped IPv6');
$rateAssert(api_rate_source(['REMOTE_ADDR'=>'2001:db8::1']) === api_rate_source(['REMOTE_ADDR'=>'2001:0db8:0:0::abcd']), 'IPv6 /64 grouping');
$rateAssert(api_rate_source(['REMOTE_ADDR'=>'2001:db8:0:1::1']) !== api_rate_source(['REMOTE_ADDR'=>'2001:db8::1']), 'different IPv6 prefixes');
$rateAssert(api_rate_source(['REMOTE_ADDR'=>'bad','HTTP_X_FORWARDED_FOR'=>'198.51.100.1']) === 'unknown', 'invalid peer no forwarded fallback');
$rateAssert(api_rate_source(['REMOTE_ADDR'=>'192.0.2.1','HTTP_X_FORWARDED_FOR'=>'192.0.2.2','HTTP_FORWARDED'=>'for=192.0.2.3','HTTP_CF_CONNECTING_IP'=>'192.0.2.4']) === api_rate_source(['REMOTE_ADDR'=>'192.0.2.1']), 'untrusted forwarded headers ignored');

$guestKey = db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE id=1")->fetchColumn();
$account = db_fetch_assoc(db_query("SELECT id,apiKey FROM ".DB_PREFIX."users WHERE type='a' AND id<>1"));
$rateAssert(is_string($guestKey) && $account !== false, 'test users');
$rateAssert((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."users")->fetchColumn() === 2, 'fresh CI fixture only');
$accountBucket = 'account:'.(int)$account['id'];
$keys = [api_rate_bucket('instance'), api_rate_bucket('guest-global'), api_rate_bucket($accountBucket), api_rate_bucket('account:other-fixture')];
for ($i=1;$i<=5;$i++) {
    $keys[] = api_rate_bucket('guest-source:'.api_rate_source(['REMOTE_ADDR'=>'192.0.2.'.$i]));
}
$placeholders = implode(',', array_fill(0,count($keys),'?'));
$rateAssert((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."auth_attempts WHERE bucket IN (".$placeholders.")", $keys)->fetchColumn() === 0, 'no pre-existing fixture counters');
$oldServer = $_SERVER;
$oldCache = $_CACHE;
$environment = [
    'PHURL_RATE_GLOBAL_LIMIT'=>'5',
    'PHURL_RATE_GUEST_GLOBAL_LIMIT'=>'3',
    'PHURL_RATE_GUEST_SOURCE_LIMIT'=>'1',
];
$oldEnvironment = [];
foreach ($environment as $name => $value) { $oldEnvironment[$name]=getenv($name); putenv($name.'='.$value); }
$_CACHE['option']['api_limit'] = '2';

try {
    // Each synthetic guest is allowed one request. Forwarding-header changes do
    // not buy a new allowance. A global guest ceiling still leaves accounts room.
    $_SERVER['REMOTE_ADDR']='192.0.2.1';
    $rateAssert(consume_api_limit($guestKey, $retry), 'first guest accepted');
    $_SERVER['HTTP_X_FORWARDED_FOR']='192.0.2.5';
    $rateAssert(!consume_api_limit($guestKey, $retry) && $retry >= 1 && $retry <= 3600, 'same source rejected with retry time');
    foreach ([2,3] as $i) {
        $_SERVER['REMOTE_ADDR']='192.0.2.'.$i;
        $rateAssert(consume_api_limit($guestKey, $retry), 'independent guest '.$i);
    }
    $_SERVER['REMOTE_ADDR']='192.0.2.4';
    $rateAssert(!consume_api_limit($guestKey, $retry), 'guest aggregate ceiling');
    $rateAssert(db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?", [api_rate_bucket('guest-source:'.api_rate_source($_SERVER))])->fetchColumn() === false, 'denied source creates no bucket');
    // Independent account quota on different source addresses. Account requests
    // are welcome even with the guest ceiling exhausted.
    $_SERVER['REMOTE_ADDR']='192.0.2.1';
    $rateAssert(consume_api_limit($account['apiKey'], $retry), 'account capacity reserved');
    $_SERVER['REMOTE_ADDR']='192.0.2.5';
    $rateAssert(consume_api_limit($account['apiKey'], $retry), 'same account across sources');
    $rateAssert(!consume_api_limit($account['apiKey'], $retry), 'instance ceiling');
    $rateAssert(!consume_api_rate_buckets(['instance'=>5,'account:other-fixture'=>2], $retry), 'instance ceiling applies to independent account');
    $rateAssert(db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?", [api_rate_bucket('account:other-fixture')])->fetchColumn() === false, 'instance denial creates no account bucket');
    $rateAssert((int)db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?", [api_rate_bucket('instance')])->fetchColumn() === 5, 'only accepted requests charged');
    // Raise the instance ceiling within this hour, leaving the account cap fixed.
    putenv('PHURL_RATE_GLOBAL_LIMIT=6');
    $rateAssert(!consume_api_limit($account['apiKey'], $retry), 'account limit independent of source and instance');
    $rateAssert(consume_api_rate_buckets(['instance'=>6,'account:other-fixture'=>2], $retry), 'different account has its own independent allowance');

    // Expired rows, including stale identity rows, are reclaimed by API traffic.
    db_query("UPDATE ".DB_PREFIX."auth_attempts SET expires=? WHERE bucket IN (".$placeholders.")", array_merge([time()-1], $keys));
    $rateAssert(consume_api_limit($account['apiKey'], $retry), 'expired window resets');
    $rateAssert((int)db_query("SELECT attempts FROM ".DB_PREFIX."auth_attempts WHERE bucket=?", [api_rate_bucket('instance')])->fetchColumn() === 1, 'new instance window');
    $rateAssert((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."auth_attempts WHERE bucket IN (".$placeholders.")", $keys)->fetchColumn() === 2, 'only current accepted buckets remain');
} finally {
    db_query("DELETE FROM ".DB_PREFIX."auth_attempts WHERE bucket IN (".$placeholders.")", $keys);
    $_SERVER=$oldServer;
    $_CACHE=$oldCache;
    foreach ($oldEnvironment as $name=>$value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
}
echo "Source, guest, instance, account rate limits and counter cleanup passed.\n";
