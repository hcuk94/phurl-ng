<?php
declare(strict_types=1);
define('PHURL', true);
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
require_admin();
header('Cache-Control: no-store');

function report_fail(int $status, string $message): never {
    global $pdo;
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code($status);
    exit(htmlspecialchars($message,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
}
function report_id($value): int {
    $id=filter_var(request_string($value),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>PHP_INT_MAX]]);
    if ($id===false) report_fail(400,'Invalid report identifier.');
    return $id;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    require_csrf();
    $actor=(int)$_USER['id'];
    $id=report_id($_POST['id'] ?? '');
    $action=request_string($_POST['action'] ?? '');
    $reason=trim(request_string($_POST['reason'] ?? ''));
    if (!in_array($action,['review','resolve'],true) || request_string($_POST['confirm'] ?? '')!=='yes' ||
        $reason==='' || strlen($reason)>500 || !preg_match('//u',$reason) || preg_match('/[\x00-\x1f\x7f]/',$reason)) {
        report_fail(400,'Confirm an action and enter a reason of up to 500 bytes.');
    }
    $pdo->beginTransaction();
    $admin=db_fetch_assoc(db_query("SELECT type,suspended FROM ".DB_PREFIX."users WHERE id=? FOR UPDATE",[$actor]));
    if (!$admin || $admin['type']!=='a' || (string)$admin['suspended']!=='0') report_fail(403,'Administrator access required.');
    $report=db_fetch_assoc(db_query("SELECT status FROM ".DB_PREFIX."abuse_reports WHERE report_id=? FOR UPDATE",[$id]));
    if (!$report) report_fail(404,'Report not found.');
    if ($action==='review' && $report['status']==='pending') {
        db_query("UPDATE ".DB_PREFIX."abuse_reports SET status='reviewed',reviewed_by=?,reviewed_at=UTC_TIMESTAMP(),review_reason=? WHERE report_id=?",[$actor,$reason,$id]);
    } elseif ($action==='resolve' && $report['status']==='reviewed') {
        db_query("UPDATE ".DB_PREFIX."abuse_reports SET status='resolved',resolved_by=?,resolved_at=UTC_TIMESTAMP(),resolve_reason=? WHERE report_id=?",[$actor,$reason,$id]);
    } else {
        report_fail(409,'Report already processed or not yet reviewed.');
    }
    $pdo->commit();
    header('Location: /admin/reports.php?status='.($action==='review'?'reviewed':'resolved'),true,303);
    exit;
}
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); exit; }
$status=request_string($_GET['status'] ?? 'pending');
if (!in_array($status,['pending','reviewed','resolved'],true)) report_fail(400,'Invalid status.');
$page=filter_var(request_string($_GET['page'] ?? '1'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>PHP_INT_MAX]]) ?: 1;
$count=(int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports WHERE status=?",[$status])->fetchColumn();
$total=(int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn();
$pages=max(1,(int)ceil($count/25));
$page=min($page,$pages);
$reports=db_query("SELECT r.*,u.code,u.alias FROM ".DB_PREFIX."abuse_reports r LEFT JOIN ".DB_PREFIX."urls u ON u.id=r.link_id WHERE r.status=? ORDER BY r.report_id DESC LIMIT ? OFFSET ?",[$status,25,($page-1)*25])->fetchAll();
include __DIR__.'/../includes/themes/default/header.php';
?>
<section class="stats-card">
<h3>Abuse reports</h3>
<p>Review reports manually. Review and resolve actions record the administrator, time and reason but do not change link access. For actual quarantine or reactivation, select Link moderation.</p>
<p>Total retained reports: <?php echo htmlspecialchars((string)$total,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> of 10000 maximum. Monitor capacity and use explicit operator archive/prune maintenance for eligible resolved cases.</p>
<nav aria-label="Report status"><a href="/admin/reports.php?status=pending">Pending</a> | <a href="/admin/reports.php?status=reviewed">Reviewed</a> | <a href="/admin/reports.php?status=resolved">Resolved</a></nav>
<p><?php echo htmlspecialchars((string)$count,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> report(s). Page <?php echo htmlspecialchars((string)$page,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> of <?php echo htmlspecialchars((string)$pages,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>.</p>
<?php foreach ($reports as $report): ?>
<section class="stats-card">
<h4>Report <?php echo htmlspecialchars((string)$report['report_id'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>: <?php echo htmlspecialchars($report['category'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></h4>
<p>Submitted UTC: <?php echo htmlspecialchars($report['created_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<p>Code / alias: <?php echo htmlspecialchars((string)($report['code'] ?? ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> / <?php echo htmlspecialchars((string)($report['alias'] ?? ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> — <a href="/admin/moderation.php?id=<?php echo htmlspecialchars((string)$report['link_id'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Link moderation</a></p>
<p>Reporter details: <?php echo htmlspecialchars($report['details'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<?php if ($report['reviewed_at'] !== null): ?>
<p>Reviewed UTC <?php echo htmlspecialchars($report['reviewed_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> by admin <?php echo htmlspecialchars((string)$report['reviewed_by'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>: <?php echo htmlspecialchars((string)$report['review_reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<?php endif; ?>
<?php if ($report['resolved_at'] !== null): ?>
<p>Resolved UTC <?php echo htmlspecialchars($report['resolved_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> by admin <?php echo htmlspecialchars((string)$report['resolved_by'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>: <?php echo htmlspecialchars((string)$report['resolve_reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<?php else: ?>
<form method="post" action="/admin/reports.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="id" value="<?php echo htmlspecialchars((string)$report['report_id'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="action" value="<?php echo $status==='pending'?'review':'resolve'; ?>">
<label>Reason (no personal details or secrets) <input name="reason" maxlength="500" required></label>
<label><input type="checkbox" name="confirm" value="yes" required> Confirm</label>
<button type="submit"><?php echo $status==='pending'?'Mark reviewed':'Resolve report'; ?></button>
</form>
<?php endif; ?>
</section>
<?php endforeach; ?>
<nav aria-label="Report pages">
<?php if ($page>1): ?><a href="/admin/reports.php?status=<?php echo htmlspecialchars($status,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>&amp;page=<?php echo htmlspecialchars((string)($page-1),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Previous</a><?php endif; ?>
<?php if ($page<$pages): ?><a href="/admin/reports.php?status=<?php echo htmlspecialchars($status,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>&amp;page=<?php echo htmlspecialchars((string)($page+1),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Next</a><?php endif; ?>
</nav>
</section>
<?php include __DIR__.'/../includes/themes/default/footer.php'; ?>
