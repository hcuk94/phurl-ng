<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Define PHURL to allow includes
define('PHURL', true);

require_once("../includes/config.php");
require_once("../includes/functions.php");
db_connect();

require_login();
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
if (file_exists("../".get_phurl_option('theme_path') . "header.php")) {
        include ("../".get_phurl_option('theme_path') . "header.php");

} else {
        die ("<h2>Could not load theme</h2>");
}
?>
<div id="panel">
<strong>You will be able to change your account password and other details later.</strong><br /><br />
<?php
print_errors();
echo "Username: ".h($_USER['uname'])."<br />\n";
echo "First name: ".h($_USER['fname'])."<br />\n";
echo "Last name: ".h($_USER['lname'])."<br />\n";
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
<h3>Change your password</h3>
<form method="post" action="admin/account.php">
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
<small>By changing your passwords, all of your current sessions will become invalid, and therefor you will have to login again with the new password.</small>
</div>

<input type="hidden" name="form" value="passwordChange">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
</form>
</div>
<?php
if (file_exists("../".get_phurl_option('theme_path') . "footer.php")) {
        include ("../".get_phurl_option('theme_path') . "footer.php");
} else {
        die ("<h2>Could not load theme</h2>");
}
?>
