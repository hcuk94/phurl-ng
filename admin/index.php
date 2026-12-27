<?php
if (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)==='/admin') {
    $query=$_SERVER['QUERY_STRING'] ?? '';
    if (preg_match('/[\x00-\x20\x7f]/',$query)) $query='';
    header('Location: /admin/'.($query!=='' ? '?'.$query : ''),true,308);
    exit;
}
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_login();

$admin = $_USER['type'] === 'a';
$all = $admin && ($_GET['list'] ?? '') === 'all';
$owner = (string)$_USER['apiKey'];
$baseParams = $all ? ['list'=>'all'] : [];
$searchAlias = trim(request_string($_GET['search_alias'] ?? ''));
$searchUrl = trim(request_string($_GET['search_url'] ?? ''));
if (strlen($searchAlias)>40 || strlen($searchUrl)>4096) {
    http_response_code(400); exit('Search is too long.');
}
$filters = array_merge($baseParams, array_filter(['search_alias'=>$searchAlias,'search_url'=>$searchUrl], fn($v)=>$v !== ''));
function listing_url(array $params): string {
    return '/admin/'.($params ? '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}
function link_id($value): int {
    $value = request_string($value);
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    if ($id === false) { http_response_code(400); exit('Invalid link identifier.'); }
    return $id;
}
$scopeSql = $all ? '' : ' AND api=?';
$scopeArgs = $all ? [] : [$owner];
// Public eligibility is independent of management ownership. Never turn a
// policy-blocked destination into a clickable link in administration.
function management_link_status(array $link): string {
    if (!valid_destination($link['url']) ||
        \Phurl\Links\UrlPolicy::selfDestination($link['url'], get_phurl_option('site_url'), (string)getenv('PHURL_SITE_ALIASES')) !== false ||
        destination_reputation($link['url']) !== \Phurl\Security\ReputationVerdict::Allowed) {
        return 'Unavailable under site safety policy';
    }
    return phurl_link_expired($link['expire_date']) ? 'Expired' : 'Available';
}

// Delete is deliberately a confirm-then-POST workflow, never a GET mutation.
// Keep only the reserved identifiers as a tombstone, preventing link takeover.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $form = request_string($_POST['form'] ?? '');
    if (in_array($form, ['edit_expiry','edit_password','remove_password'], true)) {
        $id = link_id($_POST['id'] ?? '');
        $expiry = null;
        $passwordHash = null;
        if ($form === 'edit_expiry') {
            try {
                $expiry = parse_link_expiry(request_string($_POST['expire_date'] ?? ''));
            } catch (InvalidArgumentException $e) {
                http_response_code(400); exit('Invalid expiry date.');
            }
        } elseif ($form === 'edit_password') {
            $password = request_string($_POST['password'] ?? '');
            if (!valid_link_password($password)) { http_response_code(400); exit('Password must be 12–512 bytes.'); }
            // Verify ownership before charging the shared hash budget, then
            // revalidate under the row lock after hashing outside the transaction.
            if (!db_fetch_assoc(db_query("SELECT id FROM ".DB_PREFIX."urls WHERE id=? AND api=? AND url<>''", [$id,$owner]))) {
                http_response_code(404); exit('Link not found.');
            }
            if (!consume_auth_attempt('link-password-change:'.$_USER['id'], 30)) {
                http_response_code(429); exit('Try again later.');
            }
            $passwordHash = hashPassword($password);
        } elseif (request_string($_POST['confirm'] ?? '') !== 'yes') {
            http_response_code(400); exit('Confirm password removal first.');
        }
        // Management lookup deliberately includes expired and blocked links, but
        // never tombstones or other owners' links (even in an admin's all-links list).
        // An administrator may inspect and delete other accounts' links, not reset
        // their password or expiry. No reputation/quarantine override is written.
        global $pdo;
        $pdo->beginTransaction();
        $link = db_fetch_assoc(db_query("SELECT id FROM ".DB_PREFIX."urls WHERE id=? AND api=? AND url<>'' FOR UPDATE", [$id,$owner]));
        if (!$link) { $pdo->rollBack(); http_response_code(404); exit('Link not found.'); }
        if ($form === 'edit_expiry') {
            db_query("UPDATE ".DB_PREFIX."urls SET expire_date=? WHERE id=? AND api=? AND url<>''", [$expiry,$id,$owner]);
        } else {
            $passwordHash = $form === 'edit_password' ? $passwordHash : '';
            db_query("UPDATE ".DB_PREFIX."urls SET password=? WHERE id=? AND api=? AND url<>''", [$passwordHash,$id,$owner]);
        }
        $pdo->commit();
        header('Location: '.listing_url(array_merge($filters,['edit_expiry'=>$id])), true, 303);
        exit;
    }
    if ($form !== 'delete_url' || request_string($_POST['confirm'] ?? '') !== '1') {
        http_response_code(400); exit('Confirm the deletion first.');
    }
    $id = link_id($_POST['id'] ?? '');
    global $pdo;
    $pdo->beginTransaction();
    $link = db_fetch_assoc(db_query("SELECT id,code FROM ".DB_PREFIX."urls WHERE id=? AND url<>''".$scopeSql." FOR UPDATE", array_merge([$id],$scopeArgs)));
    if (!$link) {
        $pdo->rollBack(); http_response_code(404); exit('Link not found.');
    }
    db_query("UPDATE ".DB_PREFIX."urls SET url='',api='',password='',ip='',expire_date='1970-01-01 00:00:01',date_added=NOW() WHERE id=?", [$id]);
    db_query("DELETE FROM ".DB_PREFIX."stats WHERE BINARY alias=?", [$link['code']]);
    $pdo->commit();
    header('Location: '.listing_url($filters), true, 303);
    exit;
}
$delete = null;
if (isset($_GET['delete'])) {
    $id = link_id($_GET['delete']);
    $delete = db_fetch_assoc(db_query("SELECT id,code,alias,url FROM ".DB_PREFIX."urls WHERE id=? AND url<>''".$scopeSql, array_merge([$id],$scopeArgs)));
    if (!$delete) { http_response_code(404); exit('Link not found.'); }
}
$editExpiry = null;
if (isset($_GET['edit_expiry'])) {
    $id = link_id($_GET['edit_expiry']);
    $editExpiry = db_fetch_assoc(db_query("SELECT id,code,alias,url,expire_date,(password<>'') AS protected FROM ".DB_PREFIX."urls WHERE id=? AND api=? AND url<>''", [$id,$owner]));
    if (!$editExpiry) { http_response_code(404); exit('Link not found.'); }
}
$WORKING_DIR = '../';
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel">
<?php if ($editExpiry): ?>
<h3>Manage link: <?php echo htmlspecialchars((string)($editExpiry['alias'] !== '' ? $editExpiry['alias'] : $editExpiry['code']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h3>
<p>Destination: <span class="managed-destination"><?php echo htmlspecialchars((string)($editExpiry['url']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span></p>
<p class="link-management-status" role="status"><?php echo htmlspecialchars((string)(management_link_status($editExpiry)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
<p>Changes to expiry or password do not override the site safety policy. The destination and statistics remain unchanged.</p>
<form method="post" action="<?php echo htmlspecialchars((string)(listing_url($filters)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<label for="edit-expire-date">Expire at (UTC)</label>
<input id="edit-expire-date" type="datetime-local" step="1" name="expire_date" value="<?php echo htmlspecialchars((string)($editExpiry['expire_date'] === null || $editExpiry['expire_date'] === '0000-00-00 00:00:00' ? '' : str_replace(' ','T',$editExpiry['expire_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars((string)(csrf_token()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="form" value="edit_expiry">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)((string)(int)$editExpiry['id']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<button type="submit">Save expiry</button>
</form>
<form method="post" action="<?php echo htmlspecialchars((string)(listing_url($filters)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<label for="manage-link-password">Set or replace link password</label>
<input id="manage-link-password" name="password" type="password" minlength="12" maxlength="512" autocomplete="new-password" required>
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars((string)(csrf_token()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="form" value="edit_password">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)((string)(int)$editExpiry['id']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<button type="submit">Save password</button>
</form>
<?php if ((int)$editExpiry['protected'] === 1): ?>
<form method="post" action="<?php echo htmlspecialchars((string)(listing_url($filters)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars((string)(csrf_token()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="form" value="remove_password">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)((string)(int)$editExpiry['id']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<label><input type="checkbox" name="confirm" value="yes" required> Confirm removing the link password</label>
<button type="submit">Remove password</button>
</form>
<?php endif; ?>
<p><a href="<?php echo htmlspecialchars((string)(listing_url($filters)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Return to URLs</a></p>
<?php elseif ($delete): ?>
<h3>Delete shortened URL?</h3>
<p><strong><?php echo htmlspecialchars($delete['alias'] !== '' ? $delete['alias'] : $delete['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong> points to <?php echo htmlspecialchars($delete['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>.</p>
<p>Deleting removes the destination, ownership and statistics and disables both the code and alias permanently. The identifiers will remain reserved.</p>
<form method="post" action="<?php echo htmlspecialchars(listing_url($filters), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<input type="hidden" name="form" value="delete_url">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)(int)$delete['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<button type="submit" name="confirm" value="1">Delete URL</button>
<a href="<?php echo htmlspecialchars(listing_url($filters), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Cancel</a>
</form>
<?php else:
    $pageValue = request_string($_GET['page'] ?? '1');
    $page = filter_var($pageValue,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>PHP_INT_MAX]]) ?: 1;
    $where = ["u.url<>''"];
    $args = [];
    if (!$all) { $where[] = 'u.api=?'; $args[]=$owner; }
    if ($searchAlias !== '') { $where[]='(BINARY u.code=? OR BINARY u.alias=?)'; $args[]=$searchAlias; $args[]=$searchAlias; }
    if ($searchUrl !== '') { $where[]='LOCATE(?,u.url)>0'; $args[]=$searchUrl; }
    $conditions = implode(' AND ', $where);
    $count = (int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."urls u WHERE ".$conditions,$args)->fetchColumn();
    $pages = max(1,(int)ceil($count/25));
    $page = min($pages,$page);
    $rows = db_query("SELECT u.id,u.code,u.alias,u.url,u.date_added,u.expire_date,u.api,usr.uname,usr.id AS owner_id FROM ".DB_PREFIX."urls u LEFT JOIN ".DB_PREFIX."users usr ON usr.apiKey=u.api WHERE ".$conditions." ORDER BY u.date_added DESC,u.id DESC LIMIT ? OFFSET ?",array_merge($args,[25,($page-1)*25]));
?>
<p>Listing urls created by <?php echo htmlspecialchars($all ? 'everyone' : $_USER['uname'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>.</p>
<form method="get" action="/admin/">
<?php if ($all): ?><input type="hidden" name="list" value="all"><?php endif; ?>
<label for="search_alias">By code or custom alias:</label>
<input id="search_alias" type="text" name="search_alias" maxlength="40" value="<?php echo htmlspecialchars($searchAlias, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<label for="search_url">By part of URL:</label>
<input id="search_url" type="text" name="search_url" maxlength="4096" value="<?php echo htmlspecialchars($searchUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
<button type="submit">Search</button>
<a href="<?php echo htmlspecialchars(listing_url($baseParams), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Clear</a>
</form>
<p><?php echo htmlspecialchars((string)$count, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> URL(s) found. Page <?php echo htmlspecialchars((string)$page, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> of <?php echo htmlspecialchars((string)$pages, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>.</p>
<table id="url_list">
<thead><tr>
<?php if ($admin): ?><th scope="col">ID</th><?php endif; ?>
<th scope="col">Code</th><th scope="col">Alias</th><th scope="col">Long URL</th><th scope="col">Date added</th><th scope="col">Expire date</th><th scope="col">View</th>
<?php if ($all): ?><th scope="col">User</th><?php endif; ?><th scope="col">Delete</th>
</tr></thead>
<tbody>
<?php while ($row = db_fetch_assoc($rows)):
    $alias = $row['alias'] !== '' ? $row['alias'] : $row['code'];
    $never = $row['expire_date'] === null || $row['expire_date'] === '0000-00-00 00:00:00';
    $expired = phurl_link_expired($row['expire_date']);
    $linkStatus = management_link_status($row);
?>
<tr>
<?php if ($admin): ?><td><?php echo htmlspecialchars((string)(int)$row['id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td><?php endif; ?>
<td><?php echo htmlspecialchars($row['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['alias'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['date_added'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($never ? 'Never' : $row['expire_date'].($expired ? ' (expired)' : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
<td><?php if ($linkStatus === 'Available'): ?><a href="/<?php echo htmlspecialchars((string)(rawurlencode($alias)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Open</a> | <a href="/<?php echo htmlspecialchars((string)(rawurlencode($alias)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>-">Stats</a><?php else: ?><span class="link-management-status"><?php echo htmlspecialchars((string)($linkStatus), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span><?php endif; ?>
<?php if (hash_equals((string)$row['api'], $owner)): ?> | <a href="<?php echo htmlspecialchars((string)(listing_url(array_merge($filters,['edit_expiry'=>(int)$row['id']]))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Edit expiry / password</a><?php endif; ?></td>
<?php if ($all): ?><td><?php echo htmlspecialchars((int)$row['owner_id']===1 ? 'User not logged in' : ($row['uname'] ?? 'Unknown'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td><?php endif; ?>
<td><a href="<?php echo htmlspecialchars(listing_url(array_merge($filters,['delete'=>(int)$row['id']])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Delete</a></td>
</tr>
<?php endwhile; ?>
</tbody></table>
<nav aria-label="URL pages">
<?php if ($page>1): ?><a href="<?php echo htmlspecialchars(listing_url(array_merge($filters,['page'=>$page-1])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">&laquo; Prev</a><?php endif; ?>
<?php if ($page<$pages): ?><a href="<?php echo htmlspecialchars(listing_url(array_merge($filters,['page'=>$page+1])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Next &raquo;</a><?php endif; ?>
</nav>
<?php endif; ?>
</div>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
