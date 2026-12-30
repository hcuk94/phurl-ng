<?php
 if( !defined('PHURL' ) ) {
 header('HTTP/1.0 404 Not Found');
     exit();
 }

require_once __DIR__.'/../../theme-assets.php';
$activeTheme = phurl_theme_id((string)get_phurl_option('theme_path'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<title><?php echo h(get_phurl_option('site_title')); ?> | <?php echo h(get_phurl_option('site_slogan')); ?></title>
<?php
if (isset( $WORKING_DIR )) {
?>
<base href="<?php echo h($WORKING_DIR); ?>">
<?php
}
?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
	<link rel="stylesheet" type="text/css" href="<?php echo h(phurl_theme_asset('style')['url']); ?>" />
	<?php if ($activeTheme !== 'default' && ($overlay = phurl_theme_asset('style', $activeTheme)) !== null): ?>
    <link rel="stylesheet" href="<?php echo h($overlay['url']); ?>">
<?php endif; ?>
    <meta name="phurl-qr-asset" content="<?php echo h(phurl_theme_asset('qr')['url'] ?? ''); ?>" />
    <meta name="csrf-token" content="<?php echo h(csrf_token()); ?>" />
    <script src="<?php echo h(phurl_theme_asset('script')['url']); ?>" defer></script>
</head>
<body data-theme="<?php echo h($activeTheme); ?>">
<div id="container">
 <div id="header">
    <div id="logo"><h1><a href="/"><?php echo h(get_phurl_option('site_title')); ?></a></h1></div>
 	<span id="slogan">- <?php echo h(get_phurl_option('site_slogan')); ?></span>
 		<ul id="menu">
 			<li><a href="/">Home</a></li>
<?php //<li><a href="/api/create.php?url=http://example.org/">API</a></li> ?>
	<?php if (is_login()) { ?>
<li>
        <a href="#">My Account</a>
        <ul>
            <li><a href="/admin/">My URLs</a></li>
            <li><a href="/admin/api.php">Developer</a></li>
            <li><a href="/admin/account.php">Account Settings</a></li>
        </ul>
    </li>
	<?php if (is_admin_login()) { ?>
<li>
        <a href="#">Site Administration</a>

        <ul>
            <li><a href="/admin/?list=all">Site URLs</a></li>
            <li><a href="/admin/moderation.php">Link moderation</a></li>
            <li><a href="/admin/reports.php">Abuse reports</a></li>
            <li><a href="/admin/users.php">Site Users</a></li>
            <li><a href="/admin/site.php">Site Settings</a></li>
        </ul>

    </li>
	<?php } ?>
 			<li><form action="/admin/logout.php" method="post"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>"><button type="submit">Logout</button></form></li>
	<?php } else { ?>
 			<li><a href="/admin/login.php">Login/Signup</a></li>
	<?php } ?>


            <li><button type="button" id="colour-mode-toggle" aria-pressed="false" hidden>Dark mode</button></li>
 		</ul>
 	<div class="clear"></div>
 	
 </div>
<div id="content">
<?php if (empty($releaseStatusInPanel) && is_admin_login() && str_starts_with(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/admin')):
    $releaseStatus=phurl_release_status(phurl_release_cache()); ?>
<p id="release-notice" data-release-due="<?php echo $releaseStatus['due'] ? '1' : '0'; ?>" class="release-status release-<?php echo h($releaseStatus['state']); ?>"<?php echo $releaseStatus['available'] ? '' : ' hidden'; ?>><a href="/admin/site.php" id="release-notice-link"><?php echo h($releaseStatus['message']); ?></a></p>
<?php endif; ?>
