<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_admin();
header('Cache-Control: no-store');

function user_admin_target($value): int {
    $value=request_string($value);
    return preg_match('/^[0-9]{1,10}$/D',$value) && (int)$value>1 && (int)$value<=2147483647 ? (int)$value : 0;
}
function user_admin_page($value,int $pages): int {
    $value=request_string($value);
    return preg_match('/^[0-9]{1,10}$/D',$value) ? max(1,min($pages,(int)$value)) : 1;
}
function user_admin_fail(int $status,string $message): never {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    exit(htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
}
function user_admin_reauth(int $actor,string $password): void {
    if (strlen($password)>512 || !consume_auth_attempt('admin-user-change:'.$actor,20)) user_admin_fail(429,'Too many attempts. Try again later.');
}
function user_admin_action_allowed(array $target,string $action): bool {
    $type=$target['type']; $suspended=(string)$target['suspended'];
    return match($action) {
        'promote' => $type==='n' && $suspended==='0',
        'demote' => $type==='a',
        'suspend' => $type==='n' && $suspended==='0',
        'unsuspend' => $type==='n' && $suspended==='1',
        default => false
    };
}
$actor=(int)$_USER['id'];
$action=request_string($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    // Old suspend buttons are accepted only via the same validated POST path.
    if ($action==='' && isset($_POST['suspend'])) { $action='suspend'; $_POST['target']=$_POST['suspend']; }
    if ($action==='' && isset($_POST['unsuspend'])) { $action='unsuspend'; $_POST['target']=$_POST['unsuspend']; }
    if (!in_array($action,['promote','demote','suspend','unsuspend','create_admin'],true)) user_admin_fail(400,'Invalid user action.');
    $privileged=in_array($action,['promote','demote','create_admin'],true);
    $password=request_string($_POST['current_password'] ?? '');
    if ($privileged) {
        if (request_string($_POST['confirm'] ?? '')!=='yes') user_admin_fail(400,'Confirm the administrator change first.');
        user_admin_reauth($actor,$password);
    }
    $target=$action==='create_admin' ? 0 : user_admin_target($_POST['target'] ?? '');
    if ($action!=='create_admin' && (!$target || $actor===$target)) user_admin_fail(400,'You cannot modify your own or the reserved account.');
    $pdo->beginTransaction();
    // Ordered row locks serialize account changes and avoid demoting the last
    // active administrator via concurrent requests. The acting admin must still
    // hold an active role, and cannot change their own account here.
    $rows=db_query("SELECT id,uname,type,suspended FROM ".DB_PREFIX."users WHERE id IN (?,?) ORDER BY id FOR UPDATE",[$actor,$target])->fetchAll(PDO::FETCH_ASSOC);
    $accounts=[]; foreach ($rows as $row) $accounts[(int)$row['id']]=$row;
    $acting=$accounts[$actor] ?? null;
    if (!$acting || $acting['type']!=='a' || (string)$acting['suspended']!=='0') user_admin_fail(403,'Administrator access required.');
    if ($privileged) {
        $stored=db_query("SELECT password FROM ".DB_PREFIX."users WHERE id=?",[$actor])->fetchColumn();
        if (!is_string($stored) || !verifyPassword($password,$stored)) user_admin_fail(403,'Current administrator password is incorrect.');
    }
    if ($action==='create_admin') {
        $username=trim(request_string($_POST['username'] ?? ''));
        $email=trim(request_string($_POST['email'] ?? ''));
        $first=trim(request_string($_POST['first_name'] ?? ''));
        $last=trim(request_string($_POST['last_name'] ?? ''));
        $newPassword=request_string($_POST['new_password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{1,45}$/D',$username) || strlen($email)>45 || !filter_var($email,FILTER_VALIDATE_EMAIL)
            || strlen($first)>45 || strlen($last)>45 || strlen($newPassword)<16 || strlen($newPassword)>512) user_admin_fail(400,'Enter valid account details and an initial password of at least 16 characters.');
        if (db_query("SELECT id FROM ".DB_PREFIX."users WHERE uname=? OR email=? FOR UPDATE",[$username,$email])->fetchColumn()!==false) user_admin_fail(409,'That username or email is already in use.');
        db_query("INSERT INTO ".DB_PREFIX."users (uname,email,fname,lname,password,apiKey,type,suspended,salt) VALUES (?,?,?,?,?,?,?,?,?)",[$username,$email,$first,$last,hashPassword($newPassword),apiKeyGen(32),'a','0','']);
    } else {
        $account=$accounts[$target] ?? null;
        if (!$account || !user_admin_action_allowed($account,$action)) user_admin_fail(409,'This action is not available for that account.');
        if ($action==='promote' || $action==='demote') {
            db_query("UPDATE ".DB_PREFIX."users SET type=? WHERE id=?",[$action==='promote'?'a':'n',$target]);
        } else {
            db_query("UPDATE ".DB_PREFIX."users SET suspended=? WHERE id=?",[$action==='suspend'?'1':'0',$target]);
        }
        // Fresh sign-in after permission changes and no outstanding reset grants.
        db_query("DELETE FROM ".DB_PREFIX."session WHERE uId=?",[$target]);
        db_query("DELETE FROM ".DB_PREFIX."passReset WHERE uId=?",[$target]);
    }
    $pdo->commit();
    header('Location: /admin/users.php',true,303);
    exit;
}
$count=(int)db_query("SELECT COUNT(id) FROM ".DB_PREFIX."users WHERE id<>1")->fetchColumn();
$pages=max(1,(int)ceil($count/25));
$page=user_admin_page($_GET['page'] ?? '1',$pages);
$offset=($page-1)*25;
$rows=db_query("SELECT id,uname,fname,lname,type,suspended FROM ".DB_PREFIX."users WHERE id<>1 ORDER BY id ASC LIMIT ?,25",[$offset])->fetchAll(PDO::FETCH_ASSOC);
$role=request_string($_GET['role'] ?? '');
$confirmAccount=null;
if (in_array($role,['promote','demote'],true)) {
    $id=user_admin_target($_GET['target'] ?? '');
    if ($id && $id!==$actor) {
        $candidate=db_query("SELECT id,uname,type,suspended FROM ".DB_PREFIX."users WHERE id=?",[$id])->fetch(PDO::FETCH_ASSOC);
        if ($candidate && user_admin_action_allowed($candidate,$role)) $confirmAccount=$candidate;
    }
    if (!$confirmAccount) user_admin_fail(404,'This administrator action is not available.');
}
include __DIR__.'/../includes/themes/default/header.php';
?>
<div id="panel" class="user-admin">
<h3>Site users</h3>
<?php if ($confirmAccount): ?>
<section class="stats-card" aria-labelledby="role-confirm-title">
<h4 id="role-confirm-title"><?php echo $role==='promote'?'Promote to administrator':'Demote to ordinary user'; ?>: <?php echo htmlspecialchars($confirmAccount['uname'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></h4>
<p><?php echo $role==='promote'?'Administrators can manage all site links, user accounts and settings.':'This account will lose site administration access.'; ?> Existing sessions and reset requests will be revoked.</p>
<form method="post" action="/admin/users.php" class="user-admin-form">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="action" value="<?php echo htmlspecialchars($role,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="target" value="<?php echo htmlspecialchars((string)(int)$confirmAccount['id'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<label>Current administrator password <input name="current_password" type="password" autocomplete="current-password" required maxlength="512"></label>
<label><input type="checkbox" name="confirm" value="yes" required> Confirm this role change</label>
<button type="submit">Confirm role change</button> <a href="/admin/users.php">Cancel</a>
</form>
</section>
<?php else: ?>
<p><?php echo htmlspecialchars((string)$count,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> user(s) found. Page <?php echo htmlspecialchars((string)$page,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> of <?php echo htmlspecialchars((string)$pages,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>.</p>
<div class="user-table-scroll"><table id="user-list" class="stats-table">
<thead><tr><th scope="col">ID</th><th scope="col">Username</th><th scope="col">First name</th><th scope="col">Last name</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
<tbody>
<?php foreach ($rows as $row): $id=(int)$row['id']; ?>
<tr data-user-id="<?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<td><?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['uname'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['fname'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td>
<td><?php echo htmlspecialchars($row['lname'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td>
<td><?php echo $row['type']==='a'?'Administrator':'User'; ?></td>
<td><?php echo (string)$row['suspended']==='0'?'Active':'Suspended'; ?></td>
<td class="user-actions">
<?php if ($id===$actor): ?>Current account
<?php elseif ($row['type']==='a'): ?>
<a href="/admin/users.php?role=demote&amp;target=<?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Demote</a>
<?php else: ?>
<?php if ((string)$row['suspended']==='0'): ?><a href="/admin/users.php?role=promote&amp;target=<?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Promote to admin</a><?php endif; ?>
<form method="post" action="/admin/users.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="target" value="<?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<?php if ((string)$row['suspended']==='0'): ?><button name="action" value="suspend">Suspend</button>
<?php else: ?><button name="action" value="unsuspend">Reactivate</button><?php endif; ?>
</form>
<?php endif; ?>
</td></tr>
<?php endforeach; ?>
</tbody></table></div>
<nav class="user-pages" aria-label="User pagination">
<?php if ($page>1): ?><a rel="prev" href="/admin/users.php?page=<?php echo htmlspecialchars((string)($page-1),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Previous</a><?php endif; ?>
<?php if ($page<$pages): ?><a rel="next" href="/admin/users.php?page=<?php echo htmlspecialchars((string)($page+1),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Next</a><?php endif; ?>
</nav>
<details class="stats-card">
<summary>Create administrator</summary>
<p>Only create accounts for trusted operators. Give the initial password securely to the person and ask them to change it immediately; it is not emailed or displayed again.</p>
<form method="post" action="/admin/users.php" class="user-admin-form">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="action" value="create_admin">
<label>Username <input name="username" maxlength="45" pattern="[A-Za-z0-9_.-]+" required autocomplete="off"></label>
<label>Email <input name="email" type="email" maxlength="45" required autocomplete="off"></label>
<label>First name <input name="first_name" maxlength="45"></label>
<label>Last name <input name="last_name" maxlength="45"></label>
<label>Initial password <input name="new_password" type="password" minlength="16" maxlength="512" autocomplete="new-password" required></label>
<label>Current administrator password <input name="current_password" type="password" maxlength="512" autocomplete="current-password" required></label>
<label><input type="checkbox" name="confirm" value="yes" required> Confirm creating an administrator</label>
<button type="submit">Create administrator</button>
</form>
</details>
<?php endif; ?>
</div>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
