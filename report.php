<?php
declare(strict_types=1);
define('PHURL', true);
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/functions.php';
db_connect();
header('Cache-Control: no-store');
$submitted=false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $alias=trim(request_string($_POST['alias'] ?? ''));
    $category=request_string($_POST['category'] ?? '');
    $details=trim(request_string($_POST['details'] ?? ''));
    if (!valid_alias($alias) || !in_array($category,['phishing','malware','spam','illegal','other'],true) ||
        strlen($details)>500 || !preg_match('//u',$details) || preg_match('/[\x00-\x1f\x7f]/',$details)) {
        http_response_code(400); exit('Enter a valid short code, category and optional details of up to 500 bytes.');
    }
    // Consume the global budget first to bound source key growth under abuse.
    // Shared counter rows use hashes and expire; no IP stored in a report.
    if (!consume_auth_attempt('abuse-report:instance',100) ||
        !consume_auth_attempt('abuse-report:source:'.($_SERVER['REMOTE_ADDR'] ?? ''),5)) {
        header('Retry-After: 900');
        http_response_code(429); exit('Report submission temporarily limited. Try again later.');
    }
    // Serialize the total queue cap. The settings lock already exists across
    // installations and remains short; no external resource or URL is fetched.
    $pdo->beginTransaction();
    db_query("SELECT last_number FROM ".DB_PREFIX."settings FOR UPDATE");
    $total=(int)db_query("SELECT COUNT(*) FROM ".DB_PREFIX."abuse_reports")->fetchColumn();
    if ($total>=10000) {
        $pdo->rollBack();
        header('Retry-After: 900');
        http_response_code(503); exit('Report submission temporarily unavailable. Try again later.');
    }
    // Unlike get_link, a quarantined/expired link remains eligible for reporting.
    $matches=db_query("SELECT id FROM ".DB_PREFIX."urls WHERE (BINARY code=? OR BINARY alias=?) AND url<>'' FOR UPDATE",[$alias,$alias])->fetchAll();
    if (count($matches)===1) {
        db_query("INSERT INTO ".DB_PREFIX."abuse_reports (link_id,category,details,created_at) VALUES (?,?,?,UTC_TIMESTAMP())",[(int)$matches[0]['id'],$category,$details]);
    }
    $pdo->commit();
    // No public report ID, destination, status or existence oracle in response.
    header('Location: /report.php?submitted=1',true,303);
    exit;
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405); exit;
}
$submitted=($_GET['submitted'] ?? '') === '1';
include __DIR__.'/includes/themes/default/header.php';
?>
<section class="stats-card">
<h3>Report a short link</h3>
<?php if ($submitted): ?>
<p>Thank you. If this report matched a link, it has been submitted for administrator review.</p>
<?php else: ?>
<p>Report suspected abuse using only the short code or custom alias, not the long URL. Do not enter personal information, credentials or contact details. Reports are reviewed manually; uncertain allegations do not automatically disable links.</p>
<form method="post" action="/report.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<label>Short code or alias <input name="alias" maxlength="40" required></label>
<label>Category <select name="category" required>
<option value="phishing">Phishing</option><option value="malware">Malware</option><option value="spam">Spam</option><option value="illegal">Illegal content</option><option value="other">Other safety concern / appeal</option>
</select></label>
<label>Optional details <input name="details" maxlength="500"></label>
<button type="submit">Submit report</button>
</form>
<?php endif; ?>
</section>
<?php include __DIR__.'/includes/themes/default/footer.php'; ?>
