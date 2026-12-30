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
<p>Form-encoded POST fields: <code>url</code> (required), <code>mode</code> (<code>default</code>, <code>short</code>, <code>long</code>, <code>custom</code>), <code>a</code> (alias, required for custom mode), <code>expire_date</code> (optional UTC date/time), <code>password</code> (optional 12–512 bytes) and <code>response</code> (<code>json</code> or <code>text</code>). Omitting the optional settings creates an unprotected link without expiry. An expiry must be in the future, in <code>YYYY-MM-DD HH:MM:SS</code> or <code>YYYY-MM-DDTHH:MM[:SS]</code> format, interpreted as UTC.</p>
<p>Only active accounts can set a password or expiry at creation. Both are saved before the first redirect. The same-owner default-mode reuse applies only to unprotected links with matching expiry; protected requests never reuse an existing link. A conflicting alias is HTTP 409. Invalid expiry returns HTTP 400/error 14, invalid password HTTP 400/error 15, and an anonymous browser request for protection HTTP 403/error 16.</p>
<pre>curl -X POST -H "Authorization: Bearer YOUR_KEY" -d "url=https://example.org&amp;response=json" <?php echo h(get_phurl_option('site_url')); ?>/api/create.php</pre>
<p>Example with synthetic link protection (do not put real passwords or API tokens in command history or query parameters):</p>
<pre>curl -X POST -H "Authorization: Bearer YOUR_KEY" \
  --data-urlencode "url=https://example.invalid/demo" \
  --data-urlencode "mode=custom" --data-urlencode "a=private-demo" \
  --data-urlencode "expire_date=2099-01-01T12:00:00" \
  --data-urlencode "password=SYNTHETIC-TEST-ONLY" -d "response=json" \
  <?php echo h(get_phurl_option('site_url')); ?>/api/create.php</pre>
<h3>GET /api/stats.php</h3>
<blockquote>Query parameters: alias (required), locationLimit (optional).</blockquote>
<pre>curl -H "Authorization: Bearer YOUR_KEY" "<?php echo h(get_phurl_option('site_url')); ?>/api/stats.php?alias=example"</pre>
<h3>GET /api/links.php</h3>
<p>List your own stored, non-deleted links (including expired links); this does not certify that their redirects are available. The response contains generated code, alias, creation/expiry timestamps and a password-protected flag, not destinations, password hashes or owner details.</p>
<blockquote>Optional query parameters: limit (1–50, default 20), q (case-sensitive literal code or alias prefix), cursor (the previous response's next_cursor). Keep q unchanged between pages. A null next_cursor means no further page was found.</blockquote>
<pre>curl -H "Authorization: Bearer YOUR_KEY" "<?php echo h(get_phurl_option('site_url')); ?>/api/links.php?limit=20"</pre>
</div>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
