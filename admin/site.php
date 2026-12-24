<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Define PHURL to allow includes
define('PHURL', true);

require_once("../includes/config.php");
require_once("../includes/functions.php");
db_connect();

require_admin();
$releaseCache = phurl_release_cache();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'check_updates') {
    require_csrf();
    if (!consume_auth_attempt('release-check-global', 3)) { http_response_code(429); exit('Try again later.'); }
    $releaseCache = phurl_refresh_release_cache();
}
$WORKING_DIR = '../';
if (file_exists("../".get_phurl_option('theme_path') . "header.php")) {
        include ("../".get_phurl_option('theme_path') . "header.php");

} else {
        die ("<h2>Could not load theme</h2>");
}
$shortCodeType = array('r'=>'random', 'c'=>'consecutive');
$db_result = db_query("SELECT * FROM ".DB_PREFIX."options");
while ($db_row = db_fetch_assoc($db_result)) {
	$options[$db_row['option']] = $db_row['value'];
}
if (isset($_POST['form']) && isset($_POST['data'])) {
	require_csrf();
	$form = strtolower(trim(request_string($_POST['form'] ?? "")));
	$data = trim(request_string($_POST['data'] ?? ""));
	if (in_array($form, array('theme_path','phurl_version', 'phurl_numericalversion'))) {
		$_ERROR[] = "The options you tried to edit is restricted on this panel. If you need to edit one of these, please do it manually.<br />";
	} elseif (!in_array($form, array('shortcode_type', 'site_url', 'site_title', 'site_slogan', 'api_limit', 'pr_email', 'user_sett'))) {
		$_ERROR[] = "The option you tried to edit is unknown.<br />";
	} elseif ($data == $options[$form]) {
		$_ERROR[] = "No changes were made<br />";
	} elseif ($form == "shortcode_type" && $data != "r" && $data != "c") {
		$_ERROR[] = "Not a valid shortcode type<br />";
	} elseif ($form == "site_url" && !valid_site_origin($data)) {
        $_ERROR[] = "Enter a valid HTTPS origin.";
    } elseif ($form == "api_limit" && (!ctype_digit($data) || (int)$data < 1 || (int)$data > 10000)) {
        $_ERROR[] = "Invalid API limit.";
    } elseif ($form == "pr_email" && !filter_var($data, FILTER_VALIDATE_EMAIL)) {
		$_ERROR[] = "Not a valid email!<br />";
	} elseif ($form == "user_sett" && !in_array($data, array('00', '01', '10', '11'))) {
		$_ERROR[] = "Unknown user setting.<br />";
	}
	if (count($_ERROR) == 0) {
		$db_result = db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE ".DB_PREFIX."options.option=?", [$data, $form]) or die(db_error());
		$_ERROR[] = $form." has been updated. You may need to refresh to see changes.<br />";
		$options[$form] = $data;
	}
}
?>
<div id="panel">
<h3>Site admin</h3>
<h4>Phurl-ng version <?php echo htmlspecialchars(phurl_ng_version(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h4>
<p><a href="https://github.com/hcuk94/phurl-ng/releases">GitHub Releases</a></p>
<?php if ($releaseCache): ?>
<p>Last checked: <?php echo htmlspecialchars(gmdate('Y-m-d H:i', $releaseCache['checked_at']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> UTC.
<?php if ($releaseCache['status'] === 'ok'): ?>
Latest eligible release: <?php echo htmlspecialchars($releaseCache['latest'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>.
<?php echo phurl_compare_versions(phurl_parse_version($releaseCache['latest']),phurl_parse_version(phurl_ng_version()))>0 ? 'An update is available.' : 'No newer release found.'; ?>
<?php elseif ($releaseCache['status'] === 'none'): ?>No published release found for this release channel.
<?php else: ?>Unable to contact GitHub. The site continues to operate normally.<?php endif; ?></p>
<?php endif; ?>
<form method="post" action="/admin/site.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<button type="submit" name="form" value="check_updates">Check GitHub for updates</button>
</form>
<p>This sends a bounded HTTPS request only when requested by a site administrator; no automatic updates are installed.</p>
<?php
// Historical manual updater retired; use the fixed GitHub release source.
echo "<p>Regional lookup is currently disabled; aggregate click counts remain available.</p>";
print_errors();
?>
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Site title: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_title">
</form>
<br />
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Site slogan: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_slogan'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_slogan">
</form>
<br />
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Site url: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_url">
</form>
<br />
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Theme path: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['theme_path'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32" disabled="disabled"><br />
<input type="submit" name="submit" value="Update" disabled="disabled">
<input type="hidden" name="form" value="theme_path">
</form>
<br />
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Short url type: 
<select name="data">
<?php
foreach ($shortCodeType as $value => $name) {
	$selected = "";
	if ($value == $options['shortcode_type']) {
		$selected = "selected=\"selected\" ";
	}
	echo "<option value=\"".$value."\"".$selected.">".$name."</option>\n";
}
?>
</select><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="shortcode_type">
</form>
<br />
<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
API Hourly limit: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['api_limit'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="api_limit">
<small>Set an hourly limit between 1 and 10000.</small>
</form>
<br />

<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
Password reset From email: <input type="text" name="data" value="<?php echo htmlspecialchars((string)$options['pr_email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="pr_email">
<?php
$site_host = $options['site_url'];
$site_host = str_replace("http://", "", $site_host);
$site_host = str_replace("https://", "", $site_host);
?>
<small>Password reset requires an explicitly configured sender, e.g. no-reply@<?php echo htmlspecialchars((string)$site_host, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></small>
</form>
<br />

<form method="post" action="admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
User settings: 
<select name="data">
<?php
$userSett = array(
'11'=>'User sign up and public api enabled',
'10'=>'User sign up enabled, public api disabled',
'01'=>'User sign up disabled, public api enabled',
'00'=>'User sign up and public api disabled',);
foreach ($userSett as $value => $name) {
	$selected = "";
	if ($value == $options['user_sett']) {
		$selected = "selected=\"selected\" ";
	}
	echo "<option value=\"".$value."\"".$selected.">".$name."</option>\n";
}
?>
</select><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="user_sett">
</form>
<br />
<h4>Advanced</h4>
<p>Regional database updates are disabled pending a safe replacement.</p>

</div>
<?php
if (file_exists("../".get_phurl_option('theme_path') . "footer.php")) {
        include ("../".get_phurl_option('theme_path') . "footer.php");
} else {
        die ("<h2>Could not load theme</h2>");
}
?>
