<?php
// Disposable database test fixture. Invoked only by CI against its isolated DB.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
db_connect();
$hash=hashPassword('ci-inert-pagination-password');
for($n=1;$n<=26;$n++) {
    $name=sprintf('page-user-%02d',$n);
    db_query("INSERT INTO ".DB_PREFIX."users (uname,email,fname,lname,password,apiKey,type,suspended,salt) VALUES (?,?,?,?,?,?,?,?,?)",[$name,$name.'@example.invalid','Page','Fixture',$hash,apiKeyGen(32),'n','0','']);
}
echo "26 synthetic user rows created.\n";
