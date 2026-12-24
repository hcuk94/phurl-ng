<?php
declare(strict_types=1);
require __DIR__.'/../includes/country-attribution.php';
function expect_country(string $expected, array $server, string $mode, string $peers): void {
    if (phurl_proxy_country($server,$mode,$peers)!==$expected) {
        fwrite(STDERR,"Country attribution regression failed.\n");
        exit(1);
    }
}
$peer='192.0.2.10';
$trusted=['REMOTE_ADDR'=>$peer,'HTTP_X_PHURL_COUNTRY'=>'GB'];
expect_country('Unknown',$trusted,'',$peer);
expect_country('Unknown',$trusted,'offline_proxy','');
expect_country('GB',$trusted,'offline_proxy',$peer);
expect_country('GB',$trusted,'offline_proxy','192.0.2.10,2001:db8::10');
expect_country('GB',$trusted,'offline_proxy','::ffff:192.0.2.10');
expect_country('GB',['REMOTE_ADDR'=>'2001:0db8::0010','HTTP_X_PHURL_COUNTRY'=>'GB'],'offline_proxy','2001:db8::10');
expect_country('Unknown',$trusted,'offline_proxy','192.0.2.10,invalid');
expect_country('Unknown',$trusted,'offline_proxy','192.0.2.0/24');
expect_country('Unknown',$trusted,'offline_proxy',implode(',',array_fill(0,17,$peer)));
expect_country('Unknown',['REMOTE_ADDR'=>'198.51.100.20','HTTP_X_PHURL_COUNTRY'=>'FR','HTTP_X_FORWARDED_FOR'=>$peer,'HTTP_FORWARDED'=>'for='.$peer,'HTTP_CF_CONNECTING_IP'=>$peer],'offline_proxy',$peer);
expect_country('Unknown',['HTTP_X_PHURL_COUNTRY'=>'GB','HTTP_X_FORWARDED_FOR'=>$peer],'offline_proxy',$peer);
expect_country('Unknown',['REMOTE_ADDR'=>'0.0.0.0','HTTP_X_PHURL_COUNTRY'=>'GB'],'offline_proxy','0.0.0.0');
expect_country('Unknown',['REMOTE_ADDR'=>$peer],'offline_proxy',$peer);
foreach (['GB,FR','GB, GB','gb','GB ','ZZ','XX','T1','EU','A1','USA',"GB\r\n",['GB'],''] as $invalid) {
    expect_country('Unknown',['REMOTE_ADDR'=>$peer,'HTTP_X_PHURL_COUNTRY'=>$invalid],'offline_proxy',$peer);
}
expect_country('XK',['REMOTE_ADDR'=>$peer,'HTTP_X_PHURL_COUNTRY'=>'XK'],'offline_proxy',$peer);
echo "Explicit country proxy trust boundary and country code validation passed.\n";
