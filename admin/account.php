<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Define PHURL to allow includes
define('PHURL', true);

require_once("../includes/config.php");
require_once("../includes/functions.php");
db_connect();

require_login();
$profileSaved = !empty($_SESSION['profile_saved']);
unset($_SESSION['profile_saved']);
if (($_POST['form'] ?? '') === 'profileChange') {
    require_csrf();
    $firstName = trim(request_string($_POST['fname'] ?? ''));
    $lastName = trim(request_string($_POST['lname'] ?? ''));
    $current = request_string($_POST['profilePassword'] ?? '');
    // Match the existing registration size limits; do not change identity or recovery details.
    if ($firstName === '' || $lastName === '' || strlen($firstName) > 45 || strlen($lastName) > 45 ||
        preg_match('/[\\x00-\\x1f\\x7f]/', $firstName.$lastName) ||
        !preg_match('//u', $firstName) || !preg_match('//u', $lastName)) {
        $_ERROR[] = 'Please enter a first and last name of up to 45 bytes each.';
    } elseif (strlen($current) > 512 || !consume_auth_attempt('password-change:'.$_USER['id'], 10)) {
        http_response_code(429);
        $_ERROR[] = 'Too many attempts. Please try again later.';
    } else {
        global $pdo;
        $pdo->beginTransaction();
        $row = db_fetch_assoc(db_query("SELECT password FROM ".DB_PREFIX."users WHERE id=? AND suspended='0' FOR UPDATE", [$_USER['id']]));
        if (!$row || !verifyPassword($current, $row['password'])) {
            $pdo->rollBack();
            $_ERROR[] = 'Your password was incorrect.';
        } else {
            db_query("UPDATE ".DB_PREFIX."users SET fname=?, lname=? WHERE id=?", [$firstName, $lastName, $_USER['id']]);
            $pdo->commit();
            $_SESSION['profile_saved'] = true;
            header('Location: /admin/account.php', true, 303);
            exit;
        }
    }
}
if (($_POST['form'] ?? '') === 'passwordChange') {
    require_csrf();
    $current = request_string($_POST['curPassword'] ?? '');
    $first = request_string($_POST['newPassword1'] ?? '');
    $second = request_string($_POST['newPassword2'] ?? '');
    if (strlen($current)>512 || !consume_auth_attempt('password-change:'.$_USER['id'], 10)) { http_response_code(429); exit('Try again later.'); }
    global $pdo;
    $pdo->beginTransaction();
    $row = db_fetch_assoc(db_query("SELECT password FROM ".DB_PREFIX."users WHERE id=? AND suspended='0' FOR UPDATE", [$_USER['id']]));
    if (!$row || !verifyPassword($current, $row['password'])) {
        $_ERROR[] = 'Your password was incorrect.';
    } elseif ($first !== $second || strlen($first) < 12 || strlen($first) > 512) {
        $_ERROR[] = 'Passwords must match and be 12–512 characters.';
    } else {
        db_query("UPDATE ".DB_PREFIX."users SET password=?, salt='', api_token_hash=NULL WHERE id=?", [hashPassword($first), $_USER['id']]);
        db_query("DELETE FROM ".DB_PREFIX."session WHERE uId=?", [$_USER['id']]);
        db_query("DELETE FROM ".DB_PREFIX."passReset WHERE uId=?", [$_USER['id']]);
        $pdo->commit();
        session_destroy();
        header('Location: /admin/login.php', true, 303);
        exit;
    }
    $pdo->rollBack();
}
$WORKING_DIR = '../';
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel">
<h2>Account details</h2>
<?php
print_errors();
if ($profileSaved) {
    echo '<p id="profile-notice" class="setting-notice setting-success" role="status">Your account details have been updated.</p>';
}
echo "Username: ".h($_USER['uname'])."<br />\n";
echo "Email: ".h($_USER['email'])."<br />\n";
switch ($_USER['type']) {
	case 'n':
		echo "User type: Normal<br />\n";
		break;
	case 'a':
		echo "User type: Admin<br />\n";
		break;
}
echo '<br>Manage API credentials on the <a href="/admin/api.php">Developer</a> page.';
?>
<h3>Edit your name</h3>
<p>Your username, email address and account type are not changed by this form.</p>
<form method="post" action="/admin/account.php" id="profile-form">
<table width="360"><tr>
<td><label for="profile-first">First name:</label></td><td><input id="profile-first" type="text" size="32" name="fname" maxlength="45" autocomplete="given-name" required value="<?php echo h($_USER['fname']); ?>"></td>
</tr><tr>
<td><label for="profile-last">Last name:</label></td><td><input id="profile-last" type="text" size="32" name="lname" maxlength="45" autocomplete="family-name" required value="<?php echo h($_USER['lname']); ?>"></td>
</tr><tr>
<td><label for="profile-password">Current password:</label></td><td><input id="profile-password" type="password" size="32" name="profilePassword" maxlength="512" autocomplete="current-password" required></td>
</tr><tr>
<td></td><td class="account-password-submit"><input type="submit" value="Save name"></td>
</tr></table>
<input type="hidden" name="form" value="profileChange">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
</form>
<h3>Change your password</h3>
<form method="post" action="/admin/account.php">
<table width="360"><tr>
<td>Current password: </td><td><input type="password" size="32" name="curPassword"></td>
</tr><tr>
<td>New password: </td><td><input type="password" size="32" name="newPassword1"></td>
</tr><tr>
<td>New password again: </td><td><input type="password" size="32" name="newPassword2"></td>
</tr><tr>
<td></td><td class="account-password-submit"><input type="submit" value="Change password"></td>
</tr></table>
<div class="account-password-hint">
<small>Changing your password signs you out of all current sessions. You will need to log in again with the new password.</small>
</div>

<input type="hidden" name="form" value="passwordChange">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
</form>
</div>
<?php
include __DIR__.'/../includes/themes/default/footer.php';
?>
