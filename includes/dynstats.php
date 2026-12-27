<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/functions.php';
require_once __DIR__.'/stats-geography.php';
db_connect();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
$alias=request_string($_GET['alias'] ?? '');
$link=get_link($alias);
if (!$link || ($link['password']!=='' && (!is_login() || !hash_equals((string)$link['api'],(string)$_USER['apiKey'])))) {
    http_response_code(404); exit('Link not found.');
}
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=UTF-8');
// JSON is served with nosniff and hex-escaped; the browser creates text nodes.
$summary=phurl_click_summary($link['code']);
$owner=is_login() && hash_equals((string)$link['api'],(string)$_USER['apiKey']);
$summary['countries']=phurl_country_summary($link['code'],$owner,$summary);
$summary['countryScope']=$owner?'all':'listed';
echo json_encode($summary,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
