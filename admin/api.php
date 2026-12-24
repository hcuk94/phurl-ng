<?php
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_login();
$token = null;
if (($_POST['form'] ?? '') === 'rotate_token') {
    require_csrf();
    $token = bin2hex(random_bytes(32));
    db_query("UPDATE ".DB_PREFIX."users SET api_token_hash=? WHERE id=?", [hash('sha256',$token),$_USER['id']]);
}
$WORKING_DIR = '../';
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel"><h2>Developer options</h2>
<?php if ($token !== null) { ?>
<p>Save this new API key now. It will not be displayed again. Any previous key is revoked.</p>
<code id="new-api-key"><?php echo h($token); ?></code>
<?php } else { ?>
<p>Generate an API key when needed. Existing keys are never displayed again.</p>
<?php } ?>
<form method="post" action="/admin/api.php">
<input type="hidden" name="form" value="rotate_token">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<button type="submit">Generate / replace API key</button>
</form>
<p>Keep this key private. Send it in the Authorization header, never in a URL. Password changes and resets invalidate the API key.</p>
<h3>POST /api/create.php</h3>
<blockquote>Form fields: url (required), a (optional alias), response (json or text).</blockquote>
<pre>curl -X POST -H "Authorization: Bearer YOUR_KEY" -d "url=https://example.org&amp;response=json" <?php echo h(get_phurl_option('site_url')); ?>/api/create.php</pre>
<h3>GET /api/stats.php</h3>
<blockquote>Query parameters: alias (required), locationLimit (optional).</blockquote>
<pre>curl -H "Authorization: Bearer YOUR_KEY" "<?php echo h(get_phurl_option('site_url')); ?>/api/stats.php?alias=example"</pre>
</div>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
