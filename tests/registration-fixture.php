<?php
// Use only the authentication workflow's disposable, seeded Compose database.
if (PHP_SAPI !== 'cli' || getenv('PHURL_AUTH_TEST_ISOLATED') !== '1') {
    exit(1);
}
require '/var/www/html/includes/config.php';
require '/var/www/html/includes/functions.php';
db_connect();

function registration_assert(bool $condition, string $label): void {
    if (!$condition) {
        fwrite(STDERR, "Registration fixture assertion failed: ".$label."\n");
        exit(1);
    }
}

$users = DB_PREFIX.'users';
registration_assert(get_phurl_option('site_url') === 'https://short.example', 'synthetic origin');
registration_assert((int)db_query("SELECT COUNT(*) FROM ".$users." WHERE uname=? AND email=? AND type='a'",
    ['testadmin','admin@example.invalid'])->fetchColumn() === 1, 'synthetic administrator');
registration_assert((int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls WHERE code IN (?,?) AND url=?",
    ['AuthCF01','AuthCF02','https://example.invalid/auth-fixture'])->fetchColumn() === 2, 'known fixture URLs');
$phase = getenv('PHURL_REGISTRATION_TEST_PHASE');
if ($phase === 'enable') {
    registration_assert((int)db_query("SELECT COUNT(*) FROM ".$users)->fetchColumn() === 4, 'only original fixture accounts');
    registration_assert(get_phurl_option('user_sett') === '00', 'registration initially disabled');
    db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE `option`=?", ['10','user_sett']);
    exit;
}
if ($phase !== 'verify') {
    exit(1);
}
registration_assert(get_phurl_option('user_sett') === '10', 'enabled for test');
registration_assert((int)db_query("SELECT COUNT(*) FROM ".$users)->fetchColumn() === 6, 'only two new accounts');
foreach (['authfixture','authother'] as $name) {
    $user = db_fetch_assoc(db_query("SELECT uname,email,fname,lname,password,type,suspended FROM ".$users." WHERE uname=?", [$name]));
    registration_assert($user && $user['uname'] === $name && $user['email'] === $name.'@example.invalid'
        && $user['fname'] === 'Synthetic' && $user['lname'] === 'Fixture'
        && verifyPassword('ci-auth-password-only', $user['password'])
        && $user['type'] === 'n' && $user['suspended'] === '0', 'existing account unchanged');
}
$new = db_fetch_assoc(db_query("SELECT email,fname,lname,password,type,suspended FROM ".$users." WHERE uname=?", ['registrationfixture']));
registration_assert($new && $new['email'] === 'registration@example.invalid'
    && $new['fname'] === 'Synthetic' && $new['lname'] === 'Registration'
    && verifyPassword('ci-registration-password-only', $new['password'])
    && $new['type'] === 'n' && $new['suspended'] === '0', 'new account available');
$race = db_fetch_assoc(db_query("SELECT email,password FROM ".$users." WHERE uname=?", ['registrationrace']));
registration_assert($race && in_array($race['email'], ['race-a@example.invalid','race-b@example.invalid'], true)
    && verifyPassword($race['email'] === 'race-a@example.invalid' ? 'ci-registration-race-a' : 'ci-registration-race-b', $race['password']), 'one coherent concurrent registration');
db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE `option`=?", ['00','user_sett']);
echo "Verified isolated registration outcomes and restored registration disabled.\n";
