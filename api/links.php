<?php
// Read-only inventory for an authenticated owner (not a redirect-eligibility test).
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/link-inventory-query.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// Inherited DB/auth/quota diagnostics are plain text; the shared response
// boundary replaces this header only when a JSON payload is emitted.
header('Content-Type: text/plain; charset=UTF-8');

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
$rows = inventory_select($pdo,$owner,$cursor,$query,$limit);
if ($rows === null) { inventory_error(503,'19'); }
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
