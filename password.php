<?php
define('PHURL', true);
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/functions.php';
db_connect();
$aliasP = request_string($_GET['alias'] ?? '');
$link = get_link($aliasP);
if (!$link) { http_response_code(404); exit('Link not found.'); }
if ($link['password'] === '') { resolve_link($link); }
$incorrect = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (strlen(request_string($_POST['urlPass'] ?? '')) > 512 || !throttle_password_link($link['code'])) { http_response_code(429); exit('Try again later.'); }
    if (verifyPassword($_POST['urlPass'] ?? '', $link['password'])) {
        resolve_link($link);
    }
    $incorrect = true;
}
include __DIR__.'/includes/themes/default/header.php';
?>
<section class="entry-card">
<h3>The URL you have navigated to is password protected!</h3>
<p>You must enter the password below before you can continue.</p>
<?php if ($incorrect) { ?><h4 role="alert">Error, incorrect password.</h4><?php } ?>
<form class="entry-form" action="/password.php?alias=<?php echo htmlspecialchars((string)$aliasP, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" method="post">
<label for="protected-link-password">Password</label>
<input id="protected-link-password" type="password" name="urlPass">
<input type="submit" value="Submit">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
</form>
</section>
<?php include __DIR__.'/includes/themes/default/footer.php'; ?>
