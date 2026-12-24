<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
$username = getenv('PHURL_ADMIN_USER') ?: '';
$email = getenv('PHURL_ADMIN_EMAIL') ?: '';
$site = getenv('PHURL_SITE_URL') ?: '';
$password = rtrim(stream_get_contents(STDIN), "\r\n");
if (!preg_match('/^[A-Za-z0-9_.-]{1,45}$/D',$username) || !filter_var($email,FILTER_VALIDATE_EMAIL) ||
    !valid_site_origin($site) || strlen($password)<12 || strlen($password)>512) {
    fwrite(STDERR, "Set PHURL_ADMIN_USER, PHURL_ADMIN_EMAIL and HTTPS PHURL_SITE_URL, then supply a strong password on stdin.\n");
    exit(1);
}
db_connect();
if (db_num_rows(db_query("SELECT id FROM ".DB_PREFIX."users WHERE type='a' AND id<>1")) > 0) {
    fwrite(STDERR, "Administrator already exists; refusing to overwrite.\n"); exit(1);
}
global $pdo;
$pdo->beginTransaction();
db_query("INSERT INTO ".DB_PREFIX."users (id,uname,fname,lname,email,password,apiKey,type,suspended,salt) VALUES (1, '', '', '', '', '', ?, 'n', '1', '')", [apiKeyGen(32)]);
db_query("INSERT INTO ".DB_PREFIX."users (uname,fname,lname,email,password,apiKey,type) VALUES (?, '', '', ?, ?, ?, 'a')", [$username,$email,hashPassword($password),apiKeyGen(32)]);
db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE `option`='site_url'", [rtrim($site,'/')]);
$pdo->commit();
fwrite(STDOUT, "Administrator created.\n");
