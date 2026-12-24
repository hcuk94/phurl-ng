<?php
// Synthetic CI deployment only. Never call this against a real database.
if (PHP_SAPI!=='cli' || getenv('PHURL_TEST_RELEASE_CACHE')!=='1') exit(1);
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
if (get_phurl_option('site_url')!=='https://short.example' ||
    !db_fetch_assoc(db_query("SELECT id FROM ".DB_PREFIX."users WHERE uname=? AND email=?",['testadmin','admin@example.invalid']))) exit(1);
$entry=['status'=>'unavailable','latest'=>'99.0.0','checked_at'=>time(),'successful_at'=>time()-3600,'reason'=>'network'];
db_query("INSERT INTO ".DB_PREFIX."options (`option`,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)",['release_check_cache',json_encode($entry,JSON_THROW_ON_ERROR)]);
echo "Seeded synthetic release-cache failure.\n";
