<?php
declare(strict_types=1);

// Disposable CI database only. No deletion operation or HTTP entry point.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require getcwd().'/includes/config.php';
require getcwd().'/includes/functions.php';
require getcwd().'/includes/account-deletion-impact.php';

function deletion_impact_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

db_connect();
global $pdo;
$pdo->beginTransaction();
try {
    // Existing synthetic provisioned admin and guest; all additional rows are
    // rolled back whether assertions pass or fail.
    $admin = (int)db_query("SELECT id FROM ".DB_PREFIX."users WHERE id<>1 AND type='a' AND suspended='0'")->fetchColumn();
    $guestKey = (string)db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE id=1")->fetchColumn();
    deletion_impact_test($admin > 1 && $guestKey !== '', 'isolated baseline fixture');
    $makeUser = static function (string $name, string $key, string $type = 'n', string $suspended = '0'): int {
        db_query("INSERT INTO ".DB_PREFIX."users (uname,email,fname,lname,password,apiKey,type,suspended,salt) VALUES (?,?,?,?,?,?,?,?,?)",
            [$name, $name.'@example.invalid', 'Synthetic', 'Fixture', hashPassword('ci-impact-fixture-only'), $key, $type, $suspended, '']);
        return (int)db_insert_id();
    };
    $ownerKey = 'a'.str_repeat('1', 31);
    $owner = $makeUser('impact-owner', $ownerKey);
    $otherKey = apiKeyGen(32);
    $other = $makeUser('impact-other', $otherKey);
    $suspended = $makeUser('impact-suspended', apiKeyGen(32), 'n', '1');

    $link = static function (string $code, string $key, ?string $expiry = null, string $hash = ''): int {
        return (int)insert_url('https://example.invalid/'.$code, $code, $code.'-alias', $key, $expiry, $hash);
    };
    $link('impact-active', $ownerKey);
    $link('impact-expired', $ownerKey, '2000-01-01 00:00:00');
    $link('impact-protected', $ownerKey, null, hashPassword('ci-protected-fixture-only'));
    $quarantined = $link('impact-quarantine', $ownerKey);
    db_query("INSERT INTO ".DB_PREFIX."link_moderation (link_id,actor_id,action,reason,occurred_at) VALUES (?,?, 'quarantine', 'Synthetic fixture', UTC_TIMESTAMP())",
        [$quarantined, $admin]);
    insert_url('', 'impact-tombstone', 'impact-tombstone-alias', '');
    $link('impact-other', $otherKey);
    $link('impact-guest', $guestKey);

    $expected = ['affected_links' => 4, 'last_active_admin' => false, 'ownership_conflict' => false];
    deletion_impact_test(account_deletion_impact($pdo, $owner, $owner) === $expected, 'self impact includes expired, protected and quarantined links only');
    deletion_impact_test(account_deletion_impact($pdo, $admin, $owner) === $expected, 'active admin sees same count');
    deletion_impact_test(account_deletion_impact($pdo, $other, $owner) === null, 'ordinary account cannot see another account');
    deletion_impact_test(account_deletion_impact($pdo, $owner, $admin) === null, 'ordinary account cannot inspect administrator');
    deletion_impact_test(account_deletion_impact($pdo, $suspended, $suspended) === null, 'suspended account cannot inspect self');
    deletion_impact_test(account_deletion_impact($pdo, $admin, $suspended) === [
        'affected_links' => 0, 'last_active_admin' => false, 'ownership_conflict' => false,
    ], 'admin can inspect suspended account with zero links');
    foreach ([0, 1, -1, 2147483647] as $missing) {
        deletion_impact_test(account_deletion_impact($pdo, $admin, $missing) === null, 'reserved/missing target denied');
        deletion_impact_test(account_deletion_impact($pdo, $missing, $owner) === null, 'reserved/missing actor denied');
    }
    deletion_impact_test(account_deletion_impact($pdo, $admin, $admin)['last_active_admin'] === true, 'last active admin identified');
    $makeUser('impact-second-admin', apiKeyGen(32), 'a');
    deletion_impact_test(account_deletion_impact($pdo, $admin, $admin)['last_active_admin'] === false, 'other active admin exists');

    // Legacy imports with collated-but-not-exact ownership must block
    // confirmation, even though the existing UI could list the link.
    $link('impact-key-variant', strtoupper($ownerKey));
    deletion_impact_test(account_deletion_impact($pdo, $owner, $owner) === [
        'affected_links' => 5, 'last_active_admin' => false, 'ownership_conflict' => true,
    ], 'ambiguous legacy ownership identified');
    db_query("UPDATE ".DB_PREFIX."users SET type='n' WHERE id=?", [$admin]);
    deletion_impact_test(account_deletion_impact($pdo, $admin, $owner) === null, 'demoted actor cannot inspect another account');

    // The helper must not turn a PDO failure into a valid zero count or leak
    // the underlying database diagnostic.
    $failing = new class extends PDO {
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false {
            throw new PDOException('synthetic diagnostic');
        }
    };
    deletion_impact_test(account_deletion_impact($failing, $owner, $owner) === null, 'query failure is unavailable');
} finally {
    $pdo->rollBack();
}
echo "Read-only deletion impact: scope, retained links, last-admin snapshot, ambiguous ownership and unavailable query passed.\n";
