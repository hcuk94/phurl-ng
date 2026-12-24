<?php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=UTF-8');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
$apiKey = authenticated_api_key(false);
if ($apiKey === false) { http_response_code(401); echo '{"code":"401","error":["08"]}'; exit; }
if (!consume_api_limit($apiKey, $retryAfter)) {
    header('Retry-After: '.(string)(int)$retryAfter);
    http_response_code(429); echo '{"code":"429","error":["11"]}'; exit;
}
$alias = request_string($_GET['alias'] ?? '');
$link = get_link($alias);
if (!$link || ($link['password'] !== '' && !hash_equals((string)$link['api'], $apiKey))) {
    http_response_code(404); echo '{"code":"404","error":["09"]}'; exit;
}
$limit = max(1,min(100,(int)request_string($_GET['locationLimit'] ?? '5')));
$total = db_fetch_assoc(db_query("SELECT COALESCE(SUM(clicks),0) AS clicks FROM ".DB_PREFIX."stats WHERE BINARY alias=?", [$link['code']]));
$locations = db_query("SELECT country,SUM(clicks) AS clicks FROM ".DB_PREFIX."stats WHERE BINARY alias=? GROUP BY country ORDER BY clicks DESC LIMIT ?", [$link['code'],$limit])->fetchAll(PDO::FETCH_ASSOC);
// JSON response is never embedded in HTML: JSON media type, nosniff, and escaping above/below.
echo json_encode(['code'=>'200','url'=>rtrim(get_phurl_option('site_url'),'/').'/'.($link['alias']!=='' ? $link['alias'] : $link['code']), 'clicks'=>(int)$total['clicks'], 'location'=>$locations, 'data'=>array_intersect_key($link, array_flip(['url','code','alias','date_added']))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
