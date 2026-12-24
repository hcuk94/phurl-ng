<?php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
header('Cache-Control: no-store');
$response = ($_POST['response'] ?? '') === 'json' ? 'json' : 'text';
function respond_create($error, $url = null, $status = 400) {
    global $response;
    http_response_code($url === null ? $status : 200);
    header('Content-Type: '.($response === 'json' ? 'application/json' : 'text/plain').'; charset=UTF-8');
    echo $response === 'json'
        ? json_encode($url === null ? ['code'=>(string)$status,'error'=>[$error]] : ['code'=>'200','url'=>$url])
        : ($url === null ? "error: ".$error."\n" : $url."\n");
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST'); respond_create('07', null, 405);
}
$apiKey = authenticated_api_key(true);
if ($apiKey === false) { respond_create('08', null, 401); }
if (!consume_api_limit($apiKey)) { respond_create('11', null, 429); }
$url = trim(request_string($_POST['url'] ?? ''));
$alias = trim(request_string($_POST['a'] ?? ''));
$mode = request_string($_POST['mode'] ?? 'default');
if (!in_array($mode, ['default','short','long','custom'], true) ||
    ($mode === 'custom' && $alias === '') || (in_array($mode, ['short','long'], true) && $alias !== '')) {
    respond_create('05');
}
if ($url === '') { respond_create('01'); }
// This URL is stored and used only for a client redirect, never a server-side request.
if (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) { $url = 'https://'.$url; } // nosemgrep: php.lang.security.injection.tainted-url-host.tainted-url-host
if (!valid_destination($url)) { respond_create('02'); }
if (strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)get_hostname()) === 0) { respond_create('04'); }
if ($alias !== '' && !valid_alias($alias)) { respond_create('05'); }

global $pdo;
// Serialize short-code and alias allocation on the existing settings row.
$pdo->beginTransaction();
db_query("SELECT last_number FROM ".DB_PREFIX."settings FOR UPDATE");
if ($alias !== '' && (code_exists($alias) || alias_exists($alias))) {
    $pdo->rollBack(); respond_create('06', null, 409);
}
// 2.4.2 reused an existing destination if no custom alias was requested.
// Limit this to the same authenticated owner, and exclude protected, expired
// or deleted links. Never reveal another user's or an anonymous prior link.
if ($mode === 'default' && $alias === '' && db_query("SELECT id FROM ".DB_PREFIX."users WHERE apiKey=? AND id<>1 AND suspended='0'", [$apiKey])->fetchColumn() !== false) {
    $existing = db_fetch_assoc(db_query("SELECT code,alias FROM ".DB_PREFIX."urls WHERE api=? AND BINARY url=? AND url<>'' AND password='' AND (expire_date IS NULL OR expire_date>NOW()) ORDER BY id LIMIT 1", [$apiKey,$url]));
    if ($existing) {
        $pdo->commit();
        $code = $existing['alias'] !== '' ? $existing['alias'] : $existing['code'];
        respond_create(null, rtrim(get_phurl_option('site_url'), '/').'/'.$code);
    }
}
$sctype = $mode === 'short' ? 'c' : ($mode === 'long' ? 'r' : get_phurl_option('shortcode_type'));
for ($attempt = 0; $attempt < 100; $attempt++) {
    if ($sctype === 'c') {
        $code = generate_code((int)get_last_number());
        increase_last_number();
    } else {
        $code = generate_code_rand();
    }
    if (valid_alias($code) && !code_exists($code) && !alias_exists($code) && $code !== $alias) { break; }
    $code = null;
}
if ($code === null) { $pdo->rollBack(); respond_create('06', null, 503); }
insert_url($url, $code, $alias, $apiKey);
$pdo->commit();
respond_create(null, rtrim(get_phurl_option('site_url'), '/').'/'.($alias !== '' ? $alias : $code));
