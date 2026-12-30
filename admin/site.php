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
    $manual=($_POST['automatic'] ?? '')!=='1';
    // Do not serialize other requests from this administrator behind a network call.
    if (($_POST['release_json'] ?? '')==='1') session_write_close();
    $releaseCache = phurl_refresh_release_cache($manual);
    if (($_POST['release_json'] ?? '')==='1') {
        phurl_send_json(phurl_release_status($releaseCache));
    }
}
$WORKING_DIR = '../';
$settingNotice = null;
$settingNoticeClass = 'setting-info';
$availableThemes = phurl_themes();
$shortCodeType = array('r'=>'random', 'c'=>'consecutive');
$db_result = db_query("SELECT * FROM ".DB_PREFIX."options");
while ($db_row = db_fetch_assoc($db_result)) {
	$options[$db_row['option']] = $db_row['value'];
}
if (isset($_POST['form']) && isset($_POST['data'])) {
	require_csrf();
	$form = strtolower(trim(request_string($_POST['form'] ?? "")));
	$data = trim(request_string($_POST['data'] ?? ""));
	if ($form === 'theme_path') {
        $themePath = phurl_theme_path($data, $availableThemes);
        if ($themePath === null) {
            $_ERROR[] = 'Select an available theme.';
        } else {
            $data = $themePath;
            if ($data === ($options['theme_path'] ?? '')) $settingNotice = 'No changes were made.';
        }
    } elseif ($form === 'show_powered_by') {
        if (!in_array($data, ['0', '1'], true)) {
            $_ERROR[] = 'Select whether to show the footer credit.';
        } elseif ($data === (($options['show_powered_by'] ?? '') === '0' ? '0' : '1')) {
            $settingNotice = 'No changes were made.';
        }
    } elseif (in_array($form, array('phurl_version', 'phurl_numericalversion'))) {
		$_ERROR[] = "The options you tried to edit is restricted on this panel. If you need to edit one of these, please do it manually.<br />";
	} elseif (!in_array($form, array('shortcode_type', 'site_url', 'site_title', 'site_slogan', 'api_limit', 'pr_email', 'user_sett'))) {
		$_ERROR[] = "The option you tried to edit is unknown.<br />";
	} elseif ($data == $options[$form]) {
		$settingNotice = "No changes were made.";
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
	if (count($_ERROR) == 0 && $settingNotice === null) {
        if ($form === 'show_powered_by') {
            // Older installations have no row for this optional presentation setting.
            $db_result = db_query("INSERT INTO ".DB_PREFIX."options (`option`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value`=?", [$form, $data, $data]) or die(db_error());
        } else {
            $db_result = db_query("UPDATE ".DB_PREFIX."options SET value=? WHERE ".DB_PREFIX."options.option=?", [$data, $form]) or die(db_error());
        }
		$settingNotice = "Settings updated successfully. You may need to refresh to see changes.";
		$settingNoticeClass = 'setting-success';
		$options[$form] = $data;
        unset($_CACHE['option'][$form]);
	}
}
// Only the authenticated Site Administration page reports schema status.
// Use the shared read-only checker, never a web-triggered normal-site upgrade.
$schemaStatus = 'Unable to verify the database schema. Stop traffic and check with the documented migration CLI.';
try {
    $runnerPath = is_file('/opt/phurl/schema/runner.php') ? '/opt/phurl/schema/runner.php' : __DIR__.'/../scripts/schema/runner.php';
    require_once $runnerPath;
    $schemaResult = (new \Phurl\Schema\Runner())->run($pdo, DB_NAME, DB_PREFIX, false, false);
    if ($schemaResult->status === 0) {
        $schemaStatus = 'Database schema version '.$schemaResult->targetVersion.' is current.';
    } elseif ($schemaResult->status === 2) {
        $schemaStatus = 'Database upgrade pending ('.$schemaResult->currentVersion.' to '.$schemaResult->targetVersion.'). Stop normal traffic and use the documented private maintenance UI or CLI.';
    }
} catch (Throwable $e) {
    error_log('Phurl administrator schema check refused; use the migration CLI.');
}
// Site Settings renders its own single release status panel.
$releaseStatusInPanel = true;
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel" class="site-settings-panel">
<h3>Site admin</h3>
<h4>Phurl-ng version <?php echo htmlspecialchars(phurl_ng_version(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h4>
<p><a href="https://github.com/hcuk94/phurl-ng/releases">GitHub Releases</a></p>
<?php $releaseStatus=phurl_release_status($releaseCache); ?>
<p id="release-status" data-release-due="<?php echo $releaseStatus['due'] ? '1' : '0'; ?>" class="release-status release-<?php echo htmlspecialchars((string)$releaseStatus['state'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" role="status" aria-live="polite"><?php echo htmlspecialchars((string)$releaseStatus['message'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<form id="release-check-form" method="post" action="/admin/site.php">
<input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<button type="submit" name="form" value="check_updates">Check GitHub for updates</button>
</form>
<p>Release notices refresh automatically in the administration area. No updates are installed automatically.</p>
<p id="schema-status" role="status"><?php echo h($schemaStatus); ?> <a href="https://github.com/hcuk94/phurl-ng/blob/master/docs/schema-migrations.md">Migration guide</a></p>
<?php
print_errors();
if ($settingNotice !== null) {
    echo '<p id="setting-notice" class="setting-notice '.h($settingNoticeClass).'" role="status">'.h($settingNotice).'</p>';
}
?>
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-title">Site title:</label> <input id="site-title" type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_title">
</form>
<br />
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-slogan">Site slogan:</label> <input id="site-slogan" type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_slogan'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_slogan">
</form>
<br />
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-url">Site url:</label> <input id="site-url" type="text" name="data" value="<?php echo htmlspecialchars((string)$options['site_url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="site_url">
</form>
<br />
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="theme-select">Theme:</label>
<select id="theme-select" name="data">
<?php foreach ($availableThemes as $id => $theme): ?>
<option value="<?php echo h($id); ?>"<?php if ($id === phurl_theme_id((string)($options['theme_path'] ?? ''), $availableThemes)) echo ' selected'; ?>><?php echo h($theme['name']); ?></option>
<?php endforeach; ?>
</select><br />
<?php if (!in_array((string)($options['theme_path'] ?? ''), array_map(static fn($id) => phurl_theme_path($id, $availableThemes), array_keys($availableThemes)), true)): ?>
<p>Configured theme unavailable: the Classic v3 fallback is active. Select an installed theme to save a new setting.</p>
<?php endif; ?>
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="theme_path">
</form>
<br />
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-shortcode-type">Short URL type:</label>
<select id="site-shortcode-type" name="data">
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
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-api-limit">API Hourly limit:</label> <input id="site-api-limit" aria-describedby="site-api-limit-help" type="text" name="data" value="<?php echo htmlspecialchars((string)$options['api_limit'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="api_limit">
<small id="site-api-limit-help">Set an hourly limit between 1 and 10000.</small>
</form>
<br />

<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-reset-email">Password reset From email:</label> <input id="site-reset-email" aria-describedby="site-reset-email-help" type="text" name="data" value="<?php echo htmlspecialchars((string)$options['pr_email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" size="32"><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="pr_email">
<?php
$site_host = $options['site_url'];
$site_host = str_replace("http://", "", $site_host);
$site_host = str_replace("https://", "", $site_host);
?>
<small id="site-reset-email-help">Password reset requires an explicitly configured sender, e.g. no-reply@<?php echo htmlspecialchars((string)$site_host, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></small>
</form>
<br />

<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="site-user-settings">User settings:</label>
<select id="site-user-settings" name="data">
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
<form method="post" action="/admin/site.php"><input type="hidden" name="csrf" value="<?php echo h(csrf_token()); ?>">
<label for="powered-by-select">Footer credit:</label>
<select id="powered-by-select" name="data">
<option value="1"<?php if (($options['show_powered_by'] ?? '') !== '0') echo ' selected'; ?>>Show powered by Phurl-ng</option>
<option value="0"<?php if (($options['show_powered_by'] ?? '') === '0') echo ' selected'; ?>>Hide powered by Phurl-ng</option>
</select><br />
<input type="submit" name="submit" value="Update">
<input type="hidden" name="form" value="show_powered_by">
</form>
<br />
<h4>Advanced</h4>
<?php
$countrySource = getenv('PHURL_COUNTRY_SOURCE') ?: '';
$countryStatus = $countrySource === ''
    ? 'Country attribution is off.'
    : (phurl_country_attribution_enabled()
        ? 'Country attribution is configured and available. Some clicks may still have an unknown country.'
        : 'Country attribution is configured but unavailable.');
?>
<p id="country-attribution-status" role="status"><?php echo h($countryStatus); ?> Aggregate click counts remain available.</p>
<p id="country-attribution-help">Local MMDB databases are supplied and updated by the operator. Phurl performs no remote country lookup and does not download database updates.</p>

</div>
<?php
include __DIR__.'/../includes/themes/default/footer.php';
?>
