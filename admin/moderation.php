<?php
declare(strict_types=1);
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_admin();
header('Cache-Control: no-store');

function moderation_fail(int $status, string $message): never {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    exit(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}
function moderation_id($value): int {
    $id = filter_var(request_string($value), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    if ($id === false) moderation_fail(400, 'Invalid link identifier.');
    return $id;
}
$actor = (int)$_USER['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $id = moderation_id($_POST['id'] ?? '');
    $action = request_string($_POST['action'] ?? '');
    $reason = trim(request_string($_POST['reason'] ?? ''));
    if (!in_array($action, ['quarantine','reactivate'], true) || request_string($_POST['confirm'] ?? '') !== 'yes' ||
        $reason === '' || strlen($reason)>500 || !preg_match('//u', $reason) || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
        moderation_fail(400, 'Confirm a valid action and enter a reason of up to 500 bytes.');
    }
    $pdo->beginTransaction();
    // Lock acting account and target link. Parallel moderators serialize on
    // the link row; role revocation and deletion cannot race this mutation.
    $admin = db_fetch_assoc(db_query("SELECT type,suspended FROM ".DB_PREFIX."users WHERE id=? FOR UPDATE", [$actor]));
    if (!$admin || $admin['type'] !== 'a' || (string)$admin['suspended'] !== '0') moderation_fail(403, 'Administrator access required.');
    $target = db_fetch_assoc(db_query("SELECT id FROM ".DB_PREFIX."urls WHERE id=? AND url<>'' FOR UPDATE", [$id]));
    if (!$target) moderation_fail(404, 'Link not found.');
    $last = db_query("SELECT action FROM ".DB_PREFIX."link_moderation WHERE link_id=? ORDER BY event_id DESC LIMIT 1 FOR UPDATE", [$id])->fetchColumn();
    if (($action==='quarantine') === ($last==='quarantine')) moderation_fail(409, 'The link is already in that moderation state.');
    db_query("INSERT INTO ".DB_PREFIX."link_moderation (link_id,actor_id,action,reason,occurred_at) VALUES (?,?,?,?,UTC_TIMESTAMP())", [$id,$actor,$action,$reason]);
    $pdo->commit();
    header('Location: /admin/moderation.php?id='.rawurlencode((string)$id), true, 303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
$link = null;
$alias = trim(request_string($_GET['alias'] ?? ''));
if (isset($_GET['id'])) {
    $id = moderation_id($_GET['id']);
    $link = db_fetch_assoc(db_query("SELECT id,code,alias,url FROM ".DB_PREFIX."urls WHERE id=?", [$id]));
} elseif ($alias !== '') {
    if (!valid_alias($alias)) moderation_fail(400, 'Invalid code or alias.');
    $matches = db_query("SELECT id,code,alias,url FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?", [$alias,$alias])->fetchAll();
    if (count($matches)===1) $link=$matches[0];
}
if (!$link && (isset($_GET['id']) || $alias !== '')) moderation_fail(404, 'Link not found.');
include __DIR__.'/../includes/themes/default/header.php';
?>
<section class="stats-card">
<h3>Link moderation</h3>
<p>Find a link by its exact code or custom alias. Quarantine disables public redirects and statistics without changing ownership, expiry, password or statistics. Reactivation restores ordinary eligibility rules; expired links still do not resolve.</p>
<form method="get" action="/admin/moderation.php">
<label>Code or alias <input name="alias" maxlength="40" required></label>
<button type="submit">Find link</button>
</form>
<?php if ($link):
    $id=(int)$link['id'];
    $quarantined=link_is_quarantined($id);
    $deleted=$link['url']==='';
    $history=db_query("SELECT event_id,actor_id,action,reason,occurred_at FROM ".DB_PREFIX."link_moderation WHERE link_id=? ORDER BY event_id DESC LIMIT 100", [$id])->fetchAll();
?>
<h4>Code <?php echo htmlspecialchars($link['code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> / Alias <?php echo htmlspecialchars($link['alias'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></h4>
<p>Destination (not a clickable link): <?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<p>Status: <?php echo $deleted ? 'Deleted (cannot reactivate)' : ($quarantined ? 'Quarantined' : 'Not quarantined'); ?></p>
<?php if (!$deleted): ?>
<form method="post" action="/admin/moderation.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)$id,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="action" value="<?php echo $quarantined ? 'reactivate' : 'quarantine'; ?>">
<label>Moderation reason (do not include personal details or secrets) <input name="reason" maxlength="500" required></label>
<label><input type="checkbox" name="confirm" value="yes" required> Confirm this moderation action</label>
<button type="submit"><?php echo $quarantined ? 'Reactivate link' : 'Quarantine link'; ?></button>
</form>
<?php endif; ?>
<h4>Most recent 100 moderation events (UTC)</h4>
<table class="stats-table"><thead><tr><th scope="col">Time</th><th scope="col">Actor ID</th><th scope="col">Action</th><th scope="col">Reason</th></tr></thead><tbody>
<?php foreach ($history as $event): ?>
<tr><td><?php echo htmlspecialchars($event['occurred_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td><td><?php echo htmlspecialchars((string)$event['actor_id'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td><td><?php echo htmlspecialchars($event['action'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td><td><?php echo htmlspecialchars($event['reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</section>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
