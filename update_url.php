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
    $value = trim(request_string($_POST['expire_date'] ?? ''));
    // datetime-local uses a literal T; accept historical UTC database-format values too.
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D',$value)) $value=str_replace('T',' ',$value).':00';
    elseif (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)) $value=str_replace('T',' ',$value);
    $date = $value === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if ($value !== '' && (!$date || $date->format('Y-m-d H:i:s') !== $value)) {
        http_response_code(400); exit('Invalid expiry date.');
    }
    db_query("UPDATE ".DB_PREFIX."urls SET expire_date=? WHERE id=? AND api=?", [$date ? $date->format('Y-m-d H:i:s') : null, $link['id'], $_USER['apiKey']]);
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
