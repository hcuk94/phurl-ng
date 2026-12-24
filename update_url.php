<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/functions.php';
db_connect();
require_login();
require_csrf();
$alias = request_string($_POST['alias'] ?? '');
$link = get_link($alias);
if (!$link || !hash_equals((string)$link['api'], (string)$_USER['apiKey'])) {
    http_response_code(404);
    exit('Link not found.');
}
$form = request_string($_POST['form'] ?? '');
if ($form === 'expire_date') {
    try {
        $expiry = parse_link_expiry(request_string($_POST['expire_date'] ?? ''));
    } catch (InvalidArgumentException $e) {
        http_response_code(400); exit('Invalid expiry date.');
    }
    db_query("UPDATE ".DB_PREFIX."urls SET expire_date=? WHERE id=? AND api=? AND url<>''", [$expiry, $link['id'], $_USER['apiKey']]);
} elseif ($form === 'url_password') {
    $password = request_string($_POST['password'] ?? '');
    if (strlen($password) < 12 || strlen($password) > 512) { http_response_code(400); exit('Password must be 12–512 characters.'); }
    db_query("UPDATE ".DB_PREFIX."urls SET password=? WHERE id=? AND api=?", [hashPassword($password), $link['id'], $_USER['apiKey']]);
} elseif ($form === 'url_unprotect') {
    if (request_string($_POST['confirm'] ?? '') !== 'yes') { http_response_code(400); exit('Confirm password removal first.'); }
    db_query("UPDATE ".DB_PREFIX."urls SET password='' WHERE id=? AND api=?", [$link['id'], $_USER['apiKey']]);
} else {
    http_response_code(400); exit('Invalid request.');
}
$canonicalAlias=$link['alias']!=='' ? $link['alias'] : $link['code'];
header('Location: /'.rawurlencode($canonicalAlias).'-', true, 303);
