<?php
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_login();
$WORKING_DIR = '../';
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel"><h2>Developer options</h2>
Your API key: <?php echo h($_USER['apiKey']); ?><br />
<p>Keep this key private. Send it in the Authorization header, never in a URL.</p>
<h3>POST /api/create.php</h3>
<blockquote>Form fields: url (required), a (optional alias), response (json or text).</blockquote>
<pre>curl -X POST -H "Authorization: Bearer YOUR_KEY" -d "url=https://example.org&amp;response=json" <?php echo h(get_phurl_option('site_url')); ?>/api/create.php</pre>
<h3>GET /api/stats.php</h3>
<blockquote>Query parameters: alias (required), locationLimit (optional).</blockquote>
<pre>curl -H "Authorization: Bearer YOUR_KEY" "<?php echo h(get_phurl_option('site_url')); ?>/api/stats.php?alias=example"</pre>
</div>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
