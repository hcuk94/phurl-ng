<?php
if( !defined('PHURL' ) ) {
    header('HTTP/1.0 404 Not Found');
    exit();
}
?>
<div id="footer">
<p><a href="/report.php">Report a short link</a></p>
<p>&copy; <?php echo date('Y'); ?> <?php echo h(get_phurl_option('site_title')); ?> 


- Proudly powered by <a href="https://github.com/hcuk94/phurl-ng">Phurl-ng</a> <?php echo htmlspecialchars(phurl_ng_version(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>.</p>
</div>
</div>
</body>
</html>
