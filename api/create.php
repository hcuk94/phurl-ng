<?php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/functions.php';
db_connect();
header('Cache-Control: no-store');
$response = match (request_string($_POST['response'] ?? '')) {'json'=>'json','browser-json'=>'browser-json','html'=>'html',default=>'text'};
$submittedDestination='';
function respond_create($error, $url = null, $status = 400) {
    global $response,$submittedDestination;
    http_response_code($url === null ? $status : 200);
    $settingsMessages=['14'=>'Enter a valid future expiry in UTC.','15'=>'Link password must be 12–512 bytes.','16'=>'Sign in to set a link password or expiry.'];
    if ($response==='html') {
        header('Content-Type: text/html; charset=UTF-8');
        define('PHURL',true);
        include __DIR__.'/../includes/themes/default/header.php';
        $messages=['01'=>'Enter a web address.','02'=>'Enter a supported destination address.','04'=>'You cannot shorten an address from this site.','05'=>'Choose a valid shortening format and alias.','06'=>'This alias is already reserved.','07'=>'Use the shortening form.','08'=>'Sign in to shorten a URL.','11'=>'Shortening limit reached. Please try again later.'];
        $messages['12']='Destination unavailable under the site safety policy.';
        $messages['13']='Link safety checks unavailable. Please try again later.';
        $messages['17']='Unable to allocate a short URL at the moment. Please try again later.';
        ?>
        <section class="stats-panel" id="server-shorten-result">
        <?php if ($url===null): ?>
        <h3>Unable to shorten URL</h3>
        <p><?php echo htmlspecialchars($settingsMessages[$error] ?? $messages[$error] ?? 'Please try again.',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
        <?php else: ?>
        <h3>Short URL has been created!</h3>
        <p>Original address: <?php echo htmlspecialchars($submittedDestination,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> (<?php echo htmlspecialchars((string)(preg_match_all('/./us',$submittedDestination) ?: strlen($submittedDestination)),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> characters)</p>
        <p>Short URL: <a id="server-short-link" href="<?php echo htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"><?php echo htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></a> (<?php echo htmlspecialchars((string)(preg_match_all('/./us',$url) ?: strlen($url)),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?> characters)</p>
        <div class="short-qr"><button type="button" id="server-qr-toggle" class="short-qr-toggle" aria-expanded="false" aria-controls="server-qr-image" hidden>Show QR code</button>
<canvas id="server-qr-image" role="img" aria-label="QR code of the short URL" hidden></canvas><span id="server-qr-message" role="status"></span></div>
        <p><a href="<?php echo htmlspecialchars((string)parse_url($url,PHP_URL_PATH).'-',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">View statistics</a></p>
        <?php endif; ?>
        <p><a href="/">Shorten another URL</a></p>
        </section>
        <?php
        include __DIR__.'/../includes/themes/default/footer.php';
        exit;
    }
    if ($response==='json' || $response==='browser-json') {
        $payload=$url===null ? ['code'=>(string)$status,'error'=>[$error]] : ['code'=>'200','url'=>$url];
        if ($url!==null && $response==='browser-json') { $payload['destination']=$submittedDestination; }
        phurl_send_json($payload);
    }
    header('Content-Type: text/plain; charset=UTF-8');
    echo $url === null ? "error: ".$error."\n" : $url."\n";
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST'); respond_create('07', null, 405);
}
$apiKey = authenticated_api_key(true);
if ($apiKey === false) { respond_create('08', null, 401); }
if (!consume_api_limit($apiKey, $retryAfter)) {
    header('Retry-After: '.(string)(int)$retryAfter);
    respond_create('11', null, 429);
}
$url = trim(request_string($_POST['url'] ?? ''));
$alias = trim(request_string($_POST['a'] ?? ''));
$mode = request_string($_POST['mode'] ?? 'default');
if (!in_array($mode, ['default','short','long','custom'], true) ||
    ($mode === 'custom' && $alias === '') || (in_array($mode, ['short','long'], true) && $alias !== '')) {
    respond_create('05');
}
if ($url === '') { respond_create('01'); }
// Pure normalization: the validated value is only stored and redirected.
$url=\Phurl\Links\UrlPolicy::normalizeDestination($url,PHURL_ALLOW_MAILTO);
if ($url===null) { respond_create('02'); }
$reputation = destination_reputation($url);
if ($reputation === \Phurl\Security\ReputationVerdict::Blocked) { respond_create('12', null, 403); }
if ($reputation === \Phurl\Security\ReputationVerdict::Unavailable) { respond_create('13', null, 503); }
$submittedDestination=$url;
if (valid_web_destination($url) && \Phurl\Links\UrlPolicy::canonicalHost((string)parse_url($url,PHP_URL_HOST))===null) { respond_create('02'); }
$self=\Phurl\Links\UrlPolicy::selfDestination($url,get_phurl_option('site_url'),(string)getenv('PHURL_SITE_ALIASES'));
if ($self===null) { respond_create('13',null,503); }
if ($self) { respond_create('04'); }
if ($alias !== '' && !valid_alias($alias)) { respond_create('05'); }

// Parse optional settings, check ownership and hash before taking the allocation lock.
// The link is inserted with its final protection rather than exposed before a second edit.
$expiryInput = $_POST['expire_date'] ?? '';
$password = $_POST['password'] ?? '';
if (!is_string($expiryInput)) { respond_create('14'); }
if (!is_string($password)) { respond_create('15'); }
try {
    $expiry = parse_link_expiry($expiryInput);
} catch (InvalidArgumentException $e) {
    respond_create('14');
}
if ($expiry !== null && strcmp($expiry, gmdate('Y-m-d H:i:s')) <= 0) { respond_create('14'); }
if ($password !== '' && !valid_link_password($password)) { respond_create('15'); }
$hasSettings = $expiry !== null || $password !== '';
$ownerExists = $hasSettings && db_query("SELECT id FROM ".DB_PREFIX."users WHERE apiKey=? AND id<>1 AND suspended='0'", [$apiKey])->fetchColumn() !== false;
if ($hasSettings && !$ownerExists) { respond_create('16', null, 403); }
$passwordHash = $password === '' ? '' : hashPassword($password);
unset($password, $_POST['password']);

global $pdo;
// Serialize short-code and alias allocation on the existing settings row.
$pdo->beginTransaction();
db_query("SELECT last_number FROM ".DB_PREFIX."settings FOR UPDATE");
if ($alias !== '' && (code_exists($alias) || alias_exists($alias))) {
    $pdo->rollBack(); respond_create('06', null, 409);
}
// 2.4.2 reused an existing destination if no custom alias was requested.
// Limit this to the same authenticated owner, and exclude protected, expired
// or deleted links. An unprotected link must have exactly the requested expiry.
// Never reveal another user's or an anonymous prior link.
if ($mode === 'default' && $alias === '' && $passwordHash === '' && db_query("SELECT id FROM ".DB_PREFIX."users WHERE apiKey=? AND id<>1 AND suspended='0'", [$apiKey])->fetchColumn() !== false) {
    $existing = db_fetch_assoc(db_query("SELECT id,code,alias FROM ".DB_PREFIX."urls WHERE api=? AND BINARY url=? AND url<>'' AND password='' AND expire_date <=> ? AND (expire_date IS NULL OR expire_date>UTC_TIMESTAMP()) ORDER BY id LIMIT 1", [$apiKey,$url,$expiry]));
    if ($existing) {
        // Never return a quarantined short link as a successful duplicate.
        if (link_is_quarantined($existing['id'])) {
            $pdo->rollBack(); respond_create('12', null, 403);
        }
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
if ($code === null) { $pdo->rollBack(); respond_create('17', null, 503); }
insert_url($url, $code, $alias, $apiKey, $expiry, $passwordHash);
$pdo->commit();
respond_create(null, rtrim(get_phurl_option('site_url'), '/').'/'.($alias !== '' ? $alias : $code));
