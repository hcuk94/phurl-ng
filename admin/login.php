<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Define PHURL to allow includes
define('PHURL', true);

require_once("../includes/config.php");
require_once("../includes/functions.php");
db_connect();
$registrationNotice = null;
if (is_login()) {
	header('Location: '.get_phurl_option('site_url').'/admin/');
	exit;
}

if (isset($_POST['form']) && $_POST['form'] == "login") {
	require_csrf();
	// Remove some unwanted characters
	$uname = trim(request_string($_POST['uname'] ?? ""));
	$password = request_string($_POST['password'] ?? "");
    if (strlen($uname)>45 || strlen($password)>512 || !throttle_login($uname)) { http_response_code(429); exit('Try again later.'); }

	if (
	(!isset($uname) || $uname == "") || 
	(!isset($password) || $password == "")) {
		if (!isset($uname) || $uname == "") {
			$_ERROR[] = "Please enter your username.<br />";
		} 
		if (!isset($password) || $password == "") {
			$_ERROR[] = "Please enter your password.<br />";
		}
	} else {
		global $pdo;
        $pdo->beginTransaction();
        $db_result = db_query("SELECT id,uname,email,suspended,password FROM ".DB_PREFIX."users WHERE uname=? AND id<>1 FOR UPDATE", [$uname]);
        $db_row = db_fetch_assoc($db_result);
        if (!$db_row) { hashPassword($password); }
        if ($db_row && verifyPassword($password, $db_row['password'])) {
            if ((string)$db_row['suspended'] === '0') {
				$dbId = $db_row['id'];
				$dbUname = $db_row['uname'];
				$dbEmail = $db_row['email'];
				$_ERROR[] = "Login complete";
				$session = bin2hex(random_bytes(32));
				session_regenerate_id(true);
                unset($_SESSION['csrf']);
				$_SESSION[base64_encode('user')] = $session;
				$ipAddr = $_SERVER['REMOTE_ADDR'];
				clean_old_sessions();
				db_query("INSERT INTO ".DB_PREFIX."session (session, uId, ip, time) VALUES (?, ?, ?, ?)", [hash('sha256', $session), $dbId, '', time()]) or die(db_error());
                $pdo->commit();
				header('Location: '.get_phurl_option('site_url').'/admin/');
				exit;
			} else {
				$_ERROR[] = "Account unavalible!<br />";
			}
		} else {
			$_ERROR[] = "There was an error with your username/password.<br />";
		}
        $pdo->rollBack();
	}

} elseif (isset($_POST['form']) && $_POST['form'] === "register") {
	require_csrf();
    if (!consume_auth_attempt('register-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 10)) { http_response_code(429); exit('Try again later.'); }

	// Remove some unwanted characters
	$uname = trim(request_string($_POST['uname'] ?? ""));
	$email = trim(request_string($_POST['email'] ?? ""));
	$fname = trim(request_string($_POST['fname'] ?? ""));
	$lname = trim(request_string($_POST['lname'] ?? ""));
	$password = request_string($_POST['password'] ?? "");

	// Make sure everything has been set
	if (
	(!preg_match('/^[A-Za-z0-9_.-]{1,45}$/D', $uname)) ||
    (strlen($email)>45 || strlen($fname)>45 || strlen($lname)>45) ||
	(!isset($email) || $email == "") || 
	(!isset($fname) || $fname == "") || 
	(!isset($lname) || $lname == "") || 
	(strlen($password) < 12 || strlen($password) > 512) ||
	(!filter_var($email, FILTER_VALIDATE_EMAIL)) || 
	(user_sett('signup') == false)) {
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$_ERROR[] = "Please enter a valid email.<br />";
		} elseif (user_sett('signup') == false) {
			$_ERROR[] = "User sign up has been disabled the the site adminsitrator, please try again later.<br />";
		} else {
			$_ERROR[] = "Please complete the whole form.<br />";
		}
	} else {
        // Keep the public response and password hashing the same for all
        // valid submissions. Let the database enforce uniqueness atomically.
        $passwordNew = hashPassword($password);
        $apiKey = apiKeyGen(32);
        try {
            $registration = $pdo->prepare("INSERT INTO ".DB_PREFIX."users (uname, fname, lname, email, password, apikey, salt) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $registration->execute([$uname, $fname, $lname, $email, $passwordNew, $apiKey, '']);
        } catch (PDOException $e) {
            // MariaDB unique-key conflicts include concurrent registrations.
            // Never disclose SQL messages, identifiers or submitted values.
            if (($e->errorInfo[0] ?? '') !== '23000' || (int)($e->errorInfo[1] ?? 0) !== 1062) {
                error_log('Phurl registration database error SQLSTATE '.(string)$e->getCode());
                db_die(__FILE__, __LINE__, '');
            }
            error_log('Phurl registration not created: uniqueness constraint.');
        }
        $registrationNotice = "If your registration details were available, your account has been created. Try signing in or use password recovery if needed.";
	}
} 
?>
<?php
//require_once("header.php");
$WORKING_DIR = '../';
include __DIR__.'/../includes/themes/default/header.php';
print_errors();
if ($registrationNotice !== null) {
    // Same acknowledged-request presentation for every accepted submission.
    echo '<p id="registration-notice" class="setting-notice setting-success" role="status">'.h($registrationNotice).'</p>';
}
?>
<section class="account-entry" aria-label="Account access">
<div id="login" class="entry-card">
<h2>User Login</h2>
<p><a href="/password_reset.php">Forgot your password?</a></p>
<form class="entry-form" method="post" action="/admin/login.php">
<input type="hidden" name="form" value="login">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="login-username">Username</label>
<input id="login-username" type="text" name="uname" maxlength="45" autocomplete="username" required>
<label for="login-password">Password</label>
<input id="login-password" type="password" name="password" maxlength="512" autocomplete="current-password" required>
<input type="submit" value="Login">
</form>
</div>
<div id="register" class="entry-card">
<h2>Create an account</h2>
<?php if (!user_sett('signup')): ?>
<p>Account registration is disabled by the site administrator.</p>
<?php else: ?>
<form class="entry-form" method="post" action="/admin/login.php">
<input type="hidden" name="form" value="register">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="register-username">Username</label>
<input id="register-username" type="text" name="uname" maxlength="45" autocomplete="username" required>
<label for="register-email">Email</label>
<input id="register-email" type="email" name="email" maxlength="45" autocomplete="email" required>
<label for="register-first">First name</label>
<input id="register-first" type="text" name="fname" maxlength="45" autocomplete="given-name" required>
<label for="register-last">Last name</label>
<input id="register-last" type="text" name="lname" maxlength="45" autocomplete="family-name" required>
<label for="register-password">Password</label>
<input id="register-password" type="password" name="password" minlength="12" maxlength="512" autocomplete="new-password" required>
<p class="entry-hint">Choose at least 12 characters.</p>
<input type="submit" value="Create account">
</form>
<?php endif; ?>
</div>
</section>
<br clear="all">
<?php
include __DIR__.'/../includes/themes/default/footer.php';
?>
