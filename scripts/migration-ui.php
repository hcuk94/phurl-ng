<?php
declare(strict_types=1);

// Private PHP-FPM entry point. Never copied into the public document root.
// The normal site cannot enable this: it requires the operator's maintenance
// Compose overlay, its separate route, and an explicit process-level flag.
if (PHP_SAPI !== 'fpm-fcgi' || getenv('PHURL_MIGRATION_UI') !== '1') {
    http_response_code(404); exit('Not found.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!is_string($host) || !preg_match('/^(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?$/D', $host) ||
    !is_string($origin) || ($origin !== '' && $origin !== 'http://'.$host) ||
    ($_SERVER['REQUEST_URI'] ?? '') !== '/') {
    http_response_code(403); exit('Invalid maintenance request.');
}

define('PHURL', true);
session_name('PHURLMIGRATION');
require_once '/var/www/html/includes/config.php';
require_once '/var/www/html/includes/functions.php';
require_once __DIR__.'/schema/runner.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','HEAD','POST'],true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405); exit('Method not allowed.');
}
if ($method === 'POST') { require_csrf(); }

const MAINTENANCE_SESSION_TTL = 600;
const MAINTENANCE_REFUSED = 'Schema check refused. Leave normal traffic stopped and consult the documented migration CLI.';

function maintenance_fail(int $status, string $message): never
{
    http_response_code($status);
    exit($message);
}

function maintenance_admin_by_id(int $id): ?array
{
    if ($id <= 1) return null;
    $row = db_fetch_assoc(db_query('SELECT id, type, suspended, password FROM '.DB_PREFIX.'users WHERE id=?', [$id]));
    if (!$row || $row['type'] !== 'a' || (string)$row['suspended'] !== '0') return null;
    return $row;
}

function maintenance_session_admin(): ?array
{
    $id = $_SESSION['migration_admin'] ?? null;
    if (!is_int($id) || !is_int($_SESSION['migration_expiry'] ?? null) ||
        $_SESSION['migration_expiry'] <= time()) return null;
    $row = maintenance_admin_by_id($id);
    $credential = $_SESSION['migration_credential'] ?? null;
    if ($row === null || !is_string($credential) ||
        !hash_equals(hash('sha256', $row['password']), $credential)) {
        return null;
    }
    return $row;
}

function maintenance_rotate_session(?array $row): void
{
    session_regenerate_id(true);
    $_SESSION = [];
    if ($row !== null) {
        $_SESSION['migration_admin'] = (int)$row['id'];
        $_SESSION['migration_expiry'] = time()+MAINTENANCE_SESSION_TTL;
        $_SESSION['migration_credential'] = hash('sha256', $row['password']);
    }
}

function maintenance_preflight(\Phurl\Schema\Runner $runner, PDO $pdo): \Phurl\Schema\Result
{
    try {
        return $runner->run($pdo, DB_NAME, DB_PREFIX, false, false);
    } catch (Throwable $e) {
        // Do not print driver, schema, connection or user details to visitors.
        error_log('Phurl maintenance schema check refused; use the operator CLI.');
        maintenance_fail(503, MAINTENANCE_REFUSED);
    }
}

$action = $method === 'POST' ? request_string($_POST['action'] ?? '') : '';
// Logging out remains available even if a migration failed.
if ($action === 'logout') {
    maintenance_rotate_session(null);
    header('Location: /',true,303); exit;
}

if (in_array(DB_USERNAME, ['root','phurl'],true)) maintenance_fail(503, 'Use a dedicated migration database account.');
db_connect();
try {
    $runner = new \Phurl\Schema\Runner();
} catch (Throwable $e) {
    error_log('Phurl migration catalogue unavailable.');
    maintenance_fail(503, MAINTENANCE_REFUSED);
}
$schema = maintenance_preflight($runner, $pdo);
$admin = maintenance_session_admin();
if ($admin === null && isset($_SESSION['migration_admin'])) maintenance_rotate_session(null);

if ($action === 'login') {
    // This reuses the existing atomic auth throttle, isolated in a separate
    // namespace. No application login session, registration or password reset.
    $uname = trim(request_string($_POST['uname'] ?? ''));
    $password = request_string($_POST['password'] ?? '');
    if (strlen($uname) > 45 || strlen($password) > 512 ||
        !consume_auth_attempt('migration-login-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 30) ||
        !consume_auth_attempt('migration-login-user:'.strtolower($uname), 8)) {
        maintenance_fail(429, 'Try again later.');
    }
    $row = db_fetch_assoc(db_query('SELECT id, type, suspended, password FROM '.DB_PREFIX.'users WHERE uname=? AND id<>1', [$uname]));
    if (!$row) hashPassword($password);
    $authenticated = $row && verifyPassword($password, $row['password']);
    if (!$authenticated || $row['type'] !== 'a' || (string)$row['suspended'] !== '0') {
        maintenance_rotate_session(null);
        maintenance_fail(403, 'Administrator sign-in failed. Return to the maintenance page and try again.');
    }
    maintenance_rotate_session($row);
    header('Location: /',true,303); exit;
}

if ($action === 'apply') {
    if ($admin === null) maintenance_fail(403, 'Administrator sign-in required.');
    // A stale form must not authorize a different source/target state.
    if ($schema->status !== 2 ||
        request_string($_POST['current_version'] ?? '') !== (string)$schema->currentVersion ||
        request_string($_POST['target_version'] ?? '') !== (string)$schema->targetVersion) {
        maintenance_fail(409, 'Migration state changed. Return to the maintenance page and check again.');
    }
    if (request_string($_POST['backup'] ?? '') !== 'yes' ||
        request_string($_POST['offline'] ?? '') !== 'yes' ||
        ($schema->currentVersion === 0 && request_string($_POST['adopt'] ?? '') !== 'yes')) {
        maintenance_fail(400, 'Confirm the backup, restore rehearsal, stopped traffic and (if applicable) modern schema provenance first.');
    }
    $password = request_string($_POST['password'] ?? '');
    if (strlen($password) === 0 || strlen($password) > 512 ||
        !consume_auth_attempt('migration-apply-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 15) ||
        !consume_auth_attempt('migration-apply-admin:'.(int)$admin['id'], 5)) {
        maintenance_fail(429, 'Try again later.');
    }
    // Re-read role, suspension and credentials immediately before dispatch.
    // All ordinary writers must already be stopped by the operator.
    $fresh = maintenance_session_admin();
    if ($fresh === null || !verifyPassword($password, $fresh['password'])) {
        maintenance_fail(403, 'Fresh administrator authentication failed.');
    }
    unset($password);
    try {
        $result = $runner->run($pdo, DB_NAME, DB_PREFIX, true, $schema->currentVersion === 0);
        if ($result->status !== 0) maintenance_fail(503, MAINTENANCE_REFUSED);
    } catch (Throwable $e) {
        error_log('Phurl maintenance migration failed; use the operator CLI to inspect.');
        maintenance_fail(503, MAINTENANCE_REFUSED);
    }
    // Rotate CSRF/session after a destructive-capable action. The next GET
    // verifies the full schema again, rather than trusting the POST result.
    maintenance_rotate_session($fresh);
    $_SESSION['migration_complete'] = true;
    header('Location: /',true,303); exit;
}
if ($method === 'POST') maintenance_fail(400, 'Unknown maintenance action.');
$complete = ($_SESSION['migration_complete'] ?? false) === true;
unset($_SESSION['migration_complete']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Phurl database maintenance</title>
</head>
<body>
<main>
<h1>Phurl database maintenance</h1>
<p>This private maintenance mode does not serve shortened links or the regular admin area.</p>
<?php if ($admin === null): ?>
<h2>Administrator sign-in</h2>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="hidden" name="action" value="login">
<p><label for="uname">Username</label> <input id="uname" name="uname" maxlength="45" autocomplete="username" required></p>
<p><label for="password">Password</label> <input id="password" name="password" type="password" maxlength="512" autocomplete="current-password" required></p>
<button type="submit">Sign in to maintenance</button>
</form>
<?php else: ?>
<h2>Database schema</h2>
<?php if ($complete && $schema->status === 0): ?>
<p role="status">Migration completed and the schema check passed.</p>
<?php endif; ?>
<?php if ($schema->status === 2): ?>
<p>Database version <?php echo h($schema->currentVersion); ?> needs an upgrade to <?php echo h($schema->targetVersion); ?>.</p>
<p>Keep normal application traffic and workers stopped. MariaDB schema changes cannot always be rolled back by a transaction. Review the deployment and migration documentation before proceeding.</p>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="hidden" name="action" value="apply">
<input type="hidden" name="current_version" value="<?php echo h($schema->currentVersion); ?>">
<input type="hidden" name="target_version" value="<?php echo h($schema->targetVersion); ?>">
<p><label><input type="checkbox" name="backup" value="yes" required> I have a consistent backup and verified its restore on an isolated database.</label></p>
<p><label><input type="checkbox" name="offline" value="yes" required> Normal application traffic and workers are stopped, and I have rehearsed this migration.</label></p>
<?php if ($schema->currentVersion === 0): ?>
<p><label><input type="checkbox" name="adopt" value="yes" required> This is the recognized modern Phurl-ng schema, not a historical database import.</label></p>
<?php endif; ?>
<p><label for="confirm-password">Re-enter your administrator password</label> <input id="confirm-password" name="password" type="password" maxlength="512" autocomplete="current-password" required></p>
<button type="submit">Run pending migrations</button>
</form>
<?php else: ?>
<p>Database schema version <?php echo h($schema->targetVersion); ?> is current. No migration is needed.</p>
<p>Exit maintenance, remove temporary migration credentials, and restart the normal application using its documented configuration. Verify a fresh schema check and application smoke test before restoring traffic.</p>
<?php endif; ?>
<form method="post" action="/">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<button type="submit">Sign out of maintenance</button>
</form>
<?php endif; ?>
</main>
</body>
</html>
