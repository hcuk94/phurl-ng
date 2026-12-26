<?php
// Read-only inventory for an authenticated owner (not a redirect-eligibility test).
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=UTF-8');

function inventory_error(int $status, string $error): never {
    http_response_code($status);
    phurl_send_json(['code'=>(string)$status,'error'=>[$error]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    inventory_error(405,'07');
}
db_connect();
$owner = authenticated_api_key(false);
if ($owner === false) { inventory_error(401,'08'); }
if (!consume_api_limit($owner, $retryAfter)) {
    header('Retry-After: '.(string)(int)$retryAfter);
    inventory_error(429,'11');
}

$limitInput = $_GET['limit'] ?? '20';
$cursor = $_GET['cursor'] ?? '';
$query = $_GET['q'] ?? '';
// Avoid coercion of malformed, overflowing or non-scalar parameters.
if (!is_string($limitInput) || !preg_match('/^(?:[1-9]|[1-4][0-9]|50)$/D',$limitInput)
    || !is_string($cursor) || ($cursor !== '' && !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,19}$/D',$cursor))
    || !is_string($query) || ($query !== '' && !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,39}$/D',$query))
    || array_diff_key($_GET, ['limit'=>true,'cursor'=>true,'q'=>true]) !== []) {
    inventory_error(400,'18');
}
$limit = (int)$limitInput;
// code is unique and binary-collated. A cursor is only a lower bound, not a
// lookup of another owner's row, and no global IDs or total counts are exposed.
// No destination or hash is selected. Expired and policy-blocked records are
// inventory, not a claim that the corresponding redirect is available.
// The baseline lacks an owner index: constrain execution time as well as
// returned rows until a separately reviewed owner-index migration is available.
$sql = "SET STATEMENT max_statement_time=0.25 FOR SELECT code,alias,date_added,expire_date,(password<>'') AS password_protected FROM ".DB_PREFIX."urls WHERE BINARY api=? AND url<>'' AND code>?";
$params = [$owner,$cursor];
if ($query !== '') {
    $prefix = str_replace('_','=_',$query).'%';
    $sql .= " AND (code LIKE ? ESCAPE '=' OR alias LIKE ? ESCAPE '=')";
    $params[] = $prefix;
    $params[] = $prefix;
}
$sql .= " ORDER BY code ASC LIMIT ?";
$params[] = $limit+1;
$rows = db_query($sql,$params)->fetchAll(PDO::FETCH_ASSOC);
$hasMore = count($rows) > $limit;
if ($hasMore) { array_pop($rows); }
foreach ($rows as &$row) {
    $row['password_protected'] = (bool)$row['password_protected'];
    if ($row['expire_date'] === '0000-00-00 00:00:00') { $row['expire_date'] = null; }
}
unset($row);
phurl_send_json([
    'code'=>'200',
    'links'=>$rows,
    'next_cursor'=>$hasMore ? $rows[count($rows)-1]['code'] : null
]);
