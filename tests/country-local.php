<?php
declare(strict_types=1);
require __DIR__.'/../includes/country-attribution.php';

$bytes=base64_decode((string)file_get_contents(__DIR__.'/fixtures/geoip2-country-test.mmdb.b64'),true);
if ($bytes===false || hash('sha256',$bytes)!=='fc12d6470b35b70bd3e4534dd433d3e262a6c73f7682f85c344e832d4190f02b') { throw new RuntimeException('Unexpected test database'); }
$db=tempnam(sys_get_temp_dir(),'country-fixture-');
$bad=tempnam(sys_get_temp_dir(),'country-corrupt-');
if ($db===false || $bad===false) { throw new RuntimeException('Cannot create fixtures'); }
try {
    file_put_contents($db,$bytes);
    file_put_contents($bad,'invalid country database');
    function assert_country(string $expected,array $server,string $database,string $peers='',string $header='x-forwarded-for'): void {
        $actual=phurl_local_country($server,$database,$peers,$header);
        if ($actual!==$expected) { throw new RuntimeException("Country regression: expected $expected, got $actual"); }
    }
    $direct=['REMOTE_ADDR'=>'81.2.69.160','HTTP_X_FORWARDED_FOR'=>'2001:218::','HTTP_X_PHURL_COUNTRY'=>'US'];
    $trusted=['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_FORWARDED_FOR'=>'89.160.20.128, 81.2.69.160'];
    assert_country('GB',$direct,$db);
    assert_country('JP',['REMOTE_ADDR'=>'2001:218::'],$db);
    assert_country('GB',['REMOTE_ADDR'=>'::ffff:81.2.69.160'],$db);
    assert_country('Unknown',['REMOTE_ADDR'=>'8.8.8.8'],$db);
    assert_country('Unknown',['REMOTE_ADDR'=>'127.0.0.1'],$db);
    assert_country('Unknown',['REMOTE_ADDR'=>'10.0.0.1'],$db);
    assert_country('GB',$trusted,$db,'127.0.0.1');
    assert_country('Unknown',$trusted,$db);
    assert_country('GB',$direct,$db,'127.0.0.1');
    assert_country('Unknown',$trusted,$db,'127.0.0.1,invalid');
    assert_country('Unknown',$trusted,$db,'127.0.0.0/8');
    assert_country('Unknown',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_FORWARDED_FOR'=>'81.2.69.160,invalid'],$db,'127.0.0.1');
    assert_country('Unknown',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_PHURL_COUNTRY'=>'GB'],$db,'127.0.0.1');
    assert_country('Unknown',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_FORWARDED_FOR'=>'127.0.0.2'],$db,'127.0.0.1,127.0.0.2');
    assert_country('SE',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_FORWARDED_FOR'=>'81.2.69.160, 89.160.20.128, 127.0.0.2'],$db,'127.0.0.1,127.0.0.2');
    assert_country('JP',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_REAL_IP'=>'2001:218::'],$db,'127.0.0.1','x-real-ip');
    assert_country('Unknown',['REMOTE_ADDR'=>'127.0.0.1','HTTP_X_REAL_IP'=>'2001:218::,81.2.69.160'],$db,'127.0.0.1','x-real-ip');
    assert_country('Unknown',$direct,$bad);
    assert_country('Unknown',$direct,$db.'-missing');
    assert_country('Unknown',$direct,'https://example.invalid/database');
    putenv('PHURL_COUNTRY_SOURCE=local_mmdb');
    putenv('PHURL_COUNTRY_DB='.$db);
    putenv('PHURL_COUNTRY_TRUSTED_PEERS');
    if (!phurl_country_attribution_enabled() || phurl_click_country($direct)!=='GB') { throw new RuntimeException('Environment integration failed'); }
    putenv('PHURL_COUNTRY_SOURCE');
    if (phurl_country_attribution_enabled() || phurl_click_country($direct)!=='Unknown') { throw new RuntimeException('Default must stay disabled'); }
} finally {
    unlink($db); unlink($bad);
}
echo "Local MMDB lookup, IPv4/IPv6, fail-closed proxy handling and default-off tests passed.\n";
