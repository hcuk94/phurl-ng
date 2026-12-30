<?php
define('PHURL', true);
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/functions.php';
db_connect();
$message = '';
$messageIsError = false;
$token = request_string($_GET['rs'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $form = request_string($_POST['form'] ?? '');
    if ($form === 'passreset1') {
        $email = strtolower(trim(request_string($_POST['email'] ?? '')));
        $message = 'If the account is eligible, a reset link will be sent.';
        // Do not expose account existence, store raw reset tokens, or send passwords.
        if (filter_var($email,FILTER_VALIDATE_EMAIL) && strlen($email) <= 254 &&
            consume_auth_attempt('reset-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 30) &&
            consume_auth_attempt('reset-email:'.$email, 3)) {
            $from = get_phurl_option('pr_email');
            $user = db_fetch_assoc(db_query("SELECT id,email FROM ".DB_PREFIX."users WHERE email=? AND id<>1 AND suspended='0'", [$email]));
            if ($user && filter_var($from, FILTER_VALIDATE_EMAIL) && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                $secret = bin2hex(random_bytes(32));
                $hash = hash('sha256', $secret);
                db_query("INSERT INTO ".DB_PREFIX."passReset (uId,temp_pass,create_time,ip,hash) VALUES (?, '', NOW(), '', ?) ON DUPLICATE KEY UPDATE create_time=NOW(), hash=VALUES(hash)", [$user['id'],$hash]);
                $link = rtrim(get_phurl_option('site_url'),'/').'/password_reset.php?rs='.$secret;
                $body = "A password reset was requested. If you requested it, use this one-time link within an hour:\n".$link."\nIf you did not request it, ignore this email.";
                if (!mail($user['email'], 'Phurl password reset', $body, ['From'=>$from])) {
                    db_query("DELETE FROM ".DB_PREFIX."passReset WHERE uId=? AND hash=?", [$user['id'],$hash]);
                }
            }
        }
    } elseif ($form === 'passreset2') {
        $messageIsError = true;
        $token = request_string($_POST['rs'] ?? '');
        $first = request_string($_POST['newPassword1'] ?? '');
        $second = request_string($_POST['newPassword2'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || $first !== $second || strlen($first)<12 || strlen($first)>512 ||
            !consume_auth_attempt('reset-confirm:'.($_SERVER['REMOTE_ADDR'] ?? ''), 30)) {
            $message = 'Invalid or expired reset request.';
        } else {
            global $pdo;
            $pdo->beginTransaction();
            $row = db_fetch_assoc(db_query("SELECT uId FROM ".DB_PREFIX."passReset WHERE hash=? AND create_time > NOW() - INTERVAL 1 HOUR", [hash('sha256',$token)]));
            if ($row) {
                $user = db_fetch_assoc(db_query("SELECT id FROM ".DB_PREFIX."users WHERE id=? AND suspended='0' AND id<>1 FOR UPDATE", [$row['uId']]));
                // Lock in the same user-first order as authenticated password changes.
                $stillValid = $user && db_fetch_assoc(db_query("SELECT uId FROM ".DB_PREFIX."passReset WHERE uId=? AND hash=? AND create_time > NOW() - INTERVAL 1 HOUR FOR UPDATE", [$user['id'],hash('sha256',$token)]));
                if ($stillValid) {
                    db_query("UPDATE ".DB_PREFIX."users SET password=?, salt='', api_token_hash=NULL WHERE id=?", [hashPassword($first),$user['id']]);
                    db_query("DELETE FROM ".DB_PREFIX."session WHERE uId=?", [$user['id']]);
                    db_query("DELETE FROM ".DB_PREFIX."passReset WHERE uId=?", [$user['id']]);
                    $pdo->commit();
                    $message = 'Password reset. You can log in with your new password.';
                    $messageIsError = false;
                    $token = '';
                } else {
                    $pdo->rollBack(); $message = 'Invalid or expired reset request.';
                }
            } else {
                $pdo->rollBack(); $message = 'Invalid or expired reset request.';
            }
        }
    }
}
include __DIR__.'/includes/themes/default/header.php';
?>
<section class="entry-card">
<h3>Password reset</h3>
<?php if ($message !== ''): ?>
<?php if ($messageIsError): ?>
<p id="error" role="alert"><?php echo h($message); ?></p>
<?php else: ?>
<p id="reset-notice" class="setting-notice setting-success" role="status"><?php echo h($message); ?></p>
<?php endif; ?>
<?php endif; ?>
<?php if (preg_match('/^[a-f0-9]{64}$/D', $token)) { ?>
<form class="entry-form" action="/password_reset.php" method="post">
<label for="reset-new-password">New password</label>
<input id="reset-new-password" type="password" name="newPassword1" autocomplete="new-password" required>
<label for="reset-confirm-password">Confirm password</label>
<input id="reset-confirm-password" type="password" name="newPassword2" autocomplete="new-password" required>
<input type="hidden" name="rs" value="<?php echo htmlspecialchars((string)$token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="form" value="passreset2">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="submit" value="Reset password">
</form>
<?php } else { ?>
<p>Enter your email address to receive a one-time reset link.</p>
<form class="entry-form" action="/password_reset.php" method="post">
<label for="reset-email">Email</label>
<input id="reset-email" type="email" name="email" autocomplete="email" required>
<input type="hidden" name="form" value="passreset1">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="submit" value="Reset password">
</form>
<?php } ?>
</section>
<?php include __DIR__.'/includes/themes/default/footer.php'; ?>
