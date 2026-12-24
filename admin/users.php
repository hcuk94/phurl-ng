<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Define PHURL to allow includes
define('PHURL', true);

require_once("../includes/config.php");
require_once("../includes/functions.php");
db_connect();

require_admin();
$WORKING_DIR = '../';
if (file_exists("../".get_phurl_option('theme_path') . "header.php")) {
        include ("../".get_phurl_option('theme_path') . "header.php");

} else {
        die ("<h2>Could not load theme</h2>");
}
?>
<?php

if (isset($_POST['suspend'])) {
	require_csrf();
	$sId = trim(request_string($_POST['suspend'] ?? ""));
	if ($sId == $_USER['id'] || $sId === '1') {
		$_ERROR[] = "You can't suspend yourself!<br />";
	} else {
		$db_result = db_query("SELECT id,type FROM ".DB_PREFIX."users WHERE id=?", [$sId]);
		if (db_num_rows($db_result) != 1) {
			$_ERROR[] = "Users not found.<br />";
		} else {
			$db_row = db_fetch_assoc($db_result);
			if ($db_row['type'] == "a") {
				$_ERROR[] = "User is of type admin!<br />";
			} else {
				$_ERROR[] = "User suspened<br />";
				db_query("UPDATE ".DB_PREFIX."users SET suspended='1' WHERE id=?", [$sId]);
				db_query("DELETE FROM ".DB_PREFIX."session WHERE uId=?", [$sId]);
				header('Location: '.get_phurl_option('site_url').'/admin/users.php');
			}
		}
	}
} elseif (isset($_POST['unsuspend'])) {
	require_csrf();
	$sId = trim(request_string($_POST['unsuspend'] ?? ""));
	if ($sId == $_USER['id']) {
		$_ERROR[] = "You can't unsuspend yourself! Please dont do these hacks! If you were suspended, you wouldn't be logged in!<br />";
	} else {
		$db_result = db_query("SELECT id,type FROM ".DB_PREFIX."users WHERE id=?", [$sId]);
		if (db_num_rows($db_result) != 1) {
			$_ERROR[] = "Users not found.<br />";
		} else {
			$db_row = db_fetch_assoc($db_result);
			if ($db_row['type'] == "a") {
				$_ERROR[] = "User is of type admin!<br />";
			} else {
				$_ERROR[] = "User unsuspened<br />";
				db_query("UPDATE ".DB_PREFIX."users SET suspended='0' WHERE id=?", [$sId]);
				header('Location: '.get_phurl_option('site_url').'/admin/users.php');
			}
		}
	}
}


?>
<div id="panel">
<?php
print_errors();
?>
<h3>Listing all users</h3>
<table>
<tr>
<th>ID</th>
<th>Username</th>
<th>First name</th>
<th>Last name</th>
<th>User type</th>
<th>Edit</th>

</tr>
<?php
$page = 1;
if (isset($_GET['page'])) {
	$page = (int)trim(request_string($_GET['page'] ?? ""));
}
if ($page < 1) {
	$page = 1;
}
$db_result = db_query("SELECT COUNT(id) FROM ".DB_PREFIX."users") or db_die(__FILE__, __LINE__, db_error());
$db_row    = db_fetch_row($db_result);
$db_count  = (int) $db_row[0];
$db_start  = ($page - 1) * 25;
$db_pages  = ceil($db_count / 25);

$db_result = db_query("SELECT * FROM ".DB_PREFIX."users ORDER BY id ASC LIMIT ?, 25", [$db_start]);
while ($row = db_fetch_assoc($db_result)) {
if ($row['id'] != 1) {
	echo "<tr>";
	echo "<td>".htmlspecialchars((string)(int)$row['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</td>\n";
	echo "<td>".htmlspecialchars((string)$row['uname'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</td>\n";
	echo "<td>".htmlspecialchars((string)$row['fname'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</td>\n";
	echo "<td>".htmlspecialchars((string)$row['lname'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</td>\n";
	if ($row['type'] == "a") {
		echo "<td>Admin</td>\n";
	} else {
		echo "<td>Normal</td>\n";
	}
	if ($row['id'] != $_USER['id'] && $row['suspended'] == 0) {
		echo "<td><form method=\"post\" action=\"/admin/users.php\"><input type=\"hidden\" name=\"csrf\" value=\"".h(csrf_token())."\"><button name=\"suspend\" value=\"".htmlspecialchars((string)$row['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."\">Suspend account</button></form></td>\n";
	} elseif ($row['id'] != $_USER['id'] && $row['suspended'] == 1) {
		echo "<td><form method=\"post\" action=\"/admin/users.php\"><input type=\"hidden\" name=\"csrf\" value=\"".h(csrf_token())."\"><button name=\"unsuspend\" value=\"".htmlspecialchars((string)$row['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."\">Un-Suspend</button></form></td>\n";
	} else {
		echo "<td></td>\n";
	}
	echo "</tr>";
}
}

?>
</table>
</div>
<?php
if (file_exists("../".get_phurl_option('theme_path') . "footer.php")) {
        include ("../".get_phurl_option('theme_path') . "footer.php");
} else {
        die ("<h2>Could not load theme</h2>");
}
?>
