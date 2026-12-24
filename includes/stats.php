<?php
if (!defined("PHURL")) { http_response_code(404); exit; }
require_once __DIR__."/config.php";
error_reporting(0);
db_connect();
if (empty($alias)) {
	echo 'Please specify an alias.';
	die;
}
if (!valid_alias($alias)) { http_response_code(404); exit; }
$url   = get_url($alias);
$url   = htmlspecialchars($url);
$result = db_query("SELECT * from ".DB_PREFIX."urls WHERE BINARY alias=? OR BINARY code=?", [$alias, $alias]);
$num_rows = db_num_rows($result);
if ($num_rows !== 1 || $url === "") {
	echo "<div id=\"staterror_title\"><h2>Sad Panda.</h2></div><div id=\"staterror_text\"><p style=\"font-size: 10pt;\">The URL you requested doesn't exist.<br/>So we can't provide any stats for it, sadly.<br/>You could always <a href=\"". get_phurl_option('site_url') ."\" >shorten a new URL</a>.<br/>:(</p></div><br/>";
	include get_phurl_option('theme_path').'footer.php';
	die();
}
$db_row = db_fetch_assoc($result);
$apiKey = $db_row['api'];
if ($db_row['password'] != "" && (!is_login() || $apiKey != $_USER['apiKey'])) {
	header('Location: '.get_phurl_option('site_url'));
	exit();
}
$expire_date = $db_row['expire_date'];
$result = db_query("SELECT * from ".DB_PREFIX."stats WHERE BINARY alias=?", [$db_row["code"]]);
$num_rows = db_num_rows($result);
?>
<h3>Statistics for <a href="<?php echo get_phurl_option('site_url'); ?>/<?php echo h($alias); ?>"><?php echo get_phurl_option('site_url'); ?>/<?php echo h($alias); ?></a></h3>
<?php 
if ($db_row['password'] != "") {
	?>
<h4>This url is password protected, only you can view the stats.</h4>
	<?php
}
?>
<table width="60%" align="center">
<tr>
<td align="center">
<br/><b>Long URL: </b><a href="<?php echo get_phurl_option('site_url')."/".$alias; ?>"><?php echo $url ?></a>
<div id="dynamicdiv" data-alias="<?php echo h($alias); ?>" width="100%">
</div>
<?php 
if (is_login() && $apiKey === $_USER['apiKey']) {
?>
<tr><td>
<form method="post" action="update_url.php">
<h4>Update url expire time</h4>
Expire: <input type="text" value="<?php echo h($expire_date); ?>" name="expire_date"><br />
<input type="submit" value="Set expire time" name="submit">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="hidden" name="form" value="expire_date">
<input type="hidden" name="alias" value="<?php echo h($alias); ?>">
</form>
</td></tr>
<?php 
if ($db_row['password'] != "") {
?>
<tr><td>
<br />
This url already has a password set, if you change it, the old password will become invalid.
</tr></td>
<?php
}
?>
<tr><td>
<form method="post" action="update_url.php">
<h4>Set/Update url password</h4>
Password: <input type="password" name="password"><br />
<input type="submit" value="Set url password" name="submit">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<input type="hidden" name="form" value="url_password">
<input type="hidden" name="alias" value="<?php echo h($alias); ?>">
</form>
<small>*This will disable stats to everyone except you!</small>
</tr></td>
<?php
}
?>
</table>
<?php

?>
