<?php
require_once __DIR__.'/UrlPolicy.php';
require_once __DIR__.'/country-attribution.php';
require_once __DIR__.'/DestinationReputation.php';
require_once __DIR__.'/ClickBudget.php';
require_once __DIR__.'/theme-registry.php';
// Session defaults apply before any HTML is sent.
ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax'
]);
if (!defined('PHURL_STATELESS_REDIRECT') || PHURL_STATELESS_REDIRECT !== true) {
    session_start();
}
if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'none'; img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'");
}
$_CACHE = ['option' => []];

function request_string($value) {
    if (!is_string($value)) {
        http_response_code(400);
        exit('Invalid request.');
    }
    return $value;
}

function db_die($filename, $line, $message) {
    http_response_code(503);
    if (PHP_SAPI === 'cli') { fwrite(STDERR, 'Database unavailable.\n'); exit(1); }
    exit('Database unavailable.');
}

function db_ins_die($filename, $line, $message) {
    db_die($filename, $line, $message);
}

function db_connect() {
    global $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        return;
    }
    if (DB_USERNAME === '' || DB_PASSWORD === '') {
        db_die(__FILE__, __LINE__, '');
    }
    try {
        $pdo = new PDO('mysql:host='.DB_HOSTNAME.';dbname='.DB_NAME.';charset=utf8mb4',
            DB_USERNAME, DB_PASSWORD, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false
            ]);
    } catch (PDOException $e) {
        error_log('Phurl database error SQLSTATE '.(string)$e->getCode());
        db_die(__FILE__, __LINE__, '');
    }
}

function db_ins_connect() {
    db_connect();
}

// Bind values as data, not SQL. The only identifier interpolation is the
// operator-controlled, validated table prefix.
function db_query($sql, array $parameters = []) {
    global $pdo, $last_db_statement;
    db_connect();
    try {
        $statement = $pdo->prepare($sql);
        foreach ($parameters as $index => $parameter) {
            $type = is_int($parameter) ? PDO::PARAM_INT : ($parameter === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $statement->bindValue($index + 1, $parameter, $type);
        }
        $statement->execute();
        $last_db_statement = $statement;
        return $statement;
    } catch (PDOException $e) {
        error_log('Phurl database error SQLSTATE '.(string)$e->getCode());
        db_die(__FILE__, __LINE__, '');
    }
}

function db_fetch_assoc($statement) { return $statement->fetch(PDO::FETCH_ASSOC); }
function db_fetch_row($statement) { return $statement->fetch(PDO::FETCH_NUM); }
function db_fetch_array($statement) { return $statement->fetch(PDO::FETCH_BOTH); }
function db_num_rows($statement) { return $statement->rowCount(); }
function db_affected_rows() { global $last_db_statement; return $last_db_statement->rowCount(); }
function db_insert_id() { global $pdo; return $pdo->lastInsertId(); }
function db_error() { return 'Database operation failed.'; }

function get_last_number() {
	$db_result = db_query("SELECT last_number FROM ".DB_PREFIX."settings") or db_die(__FILE__, __LINE__, db_error());
	$db_row    = db_fetch_row($db_result);

	return $db_row[0];
}

function get_phurl_option($option) {
	global $_CACHE;
	if (isset($_CACHE['option'][$option])) {
		return $_CACHE['option'][$option];
	} else {
		$db_result	=	db_query("SELECT `value` FROM `".DB_PREFIX."options` WHERE `option` = ?", [$option]) or db_die(__FILE__, __LINE__, db_error());
		$db_row		=	db_fetch_row($db_result);
		$value = $db_row[0] ?? '';
        if ($option === 'site_url' && !valid_site_origin($value)) {
            http_response_code(503); exit('Configure an HTTPS site URL.');
        }
        $_CACHE['option'][$option] = $value;
        return $value;
	}
}

function increase_last_number() {
	db_query("UPDATE ".DB_PREFIX."settings SET last_number = (last_number + 1)") or db_die(__FILE__, __LINE__, db_error());
	return (db_affected_rows() > 0) ? true : false;
}

function code_exists($code) {
	$db_result = db_query("SELECT COUNT(id) FROM ".DB_PREFIX."urls WHERE BINARY code = ?", [$code]) or db_die(__FILE__, __LINE__, db_error());
	$db_row    = db_fetch_row($db_result);
	return ($db_row[0] > 0) ? true : false;
}

function alias_exists($alias) {
	$db_result = db_query("SELECT COUNT(id) FROM ".DB_PREFIX."urls WHERE BINARY alias = ?", [$alias]) or db_die(__FILE__, __LINE__, db_error());
	$db_row    = db_fetch_row($db_result);
	return ($db_row[0] > 0) ? true : false;
}

function url_exists($url) {
	$db_result = db_query("SELECT id, code, alias FROM ".DB_PREFIX."urls WHERE url = ?", [$url]) or db_die(__FILE__, __LINE__, db_error());
	if (db_num_rows($db_result) > 0) {
		return db_fetch_row($db_result);
	}
	return false;
}

function generate_code($number) {
	$out   = "";
	$codes = "abcdefghjkmnpqrstuvwxyz23456789ABCDEFGHJKMNPQRSTUVWXYZ";
	while ($number >= strlen($codes)) {
		$key = $number % strlen($codes);
	        $number = intdiv((int)$number, strlen($codes)) - 1;
	        $out = $codes[$key].$out;
	}
	return $codes[$number].$out;
}

function generate_code_rand() {
	$len = 5;
	$short = "";
	$chars = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
	$charslen = strlen($chars);
	for ($i=0; $i<$len; $i++) {
		$rnd = random_int(0, $charslen - 1);
		$short .= substr($chars, $rnd, 1);
	}
	return $short;
}
function insert_url($url, $code, $alias, $apiKey, ?string $expiry = null, string $passwordHash = '') {
	db_query("INSERT INTO ".DB_PREFIX."urls (url, code, alias, date_added, api, password, ip, expire_date) VALUES (?, ?, ?, NOW(), ?, ?, '', ?)", [$url, $code, $alias, $apiKey, $passwordHash, $expiry]) or db_die(__FILE__, __LINE__, db_error());
	return db_insert_id();
}
function update_url($id, $alias) {
	db_query("UPDATE ".DB_PREFIX."urls SET alias = ? WHERE id = ?", [$alias, $id]) or db_die(__FILE__, __LINE__, db_error());
}
function get_url($alias) {
    $link = get_link($alias);
    return $link ? $link['url'] : false;
}
function check_expire($alias) {
    return get_link($alias) === false;
}
function redirect_expired($alias) {
	if (check_expire($alias) == true) {
		header('Location: '.get_phurl_option('site_url'));
		die();
	}
}
function get_hostname() {
	$data = parse_url(get_phurl_option('site_url'));
	return $data['host'];
}
function print_errors() {
	global $_ERROR;
	if (count($_ERROR) > 0) {
        	echo "<span id=\"error\">\n";
	        foreach ($_ERROR as $key => $value) {
		    echo htmlspecialchars(str_replace('<br />','',(string)$value),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."<br>\n";
        	}
		echo "</span>\n";
	}
}
function valid_link_password(string $password): bool {
    $length = strlen($password);
    return $length >= 12 && $length <= 512;
}
function hashPassword($password, $customSalt = '') {
    return password_hash(request_string($password), PASSWORD_ARGON2ID);
}
function verifyPassword($password, $hash) {
    return is_string($hash) && password_verify(request_string($password), $hash);
}
function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
// All dynamic JSON endpoints share explicit media type and safe escaping.
// No request strings are ever emitted as executable HTML.
function phurl_encode_json(array $payload): string {
    return json_encode($payload,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
}
function phurl_send_json(array $payload): never {
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo phurl_encode_json($payload);
    exit;
}
function csrf_token() {
    if (!isset($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}
function require_csrf() {
    $token = $_POST['csrf'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(403);
        exit('Invalid request.');
    }
}
function valid_alias($alias) {
    return \Phurl\Links\UrlPolicy::validAlias($alias);
}
function valid_web_destination($url) {
    return \Phurl\Links\UrlPolicy::validWebDestination($url);
}
function valid_mailto_destination($url) {
    return \Phurl\Links\UrlPolicy::validMailtoDestination($url);
}
function valid_destination($url) {
    return valid_web_destination($url) || (PHURL_ALLOW_MAILTO && valid_mailto_destination($url));
}
function valid_site_origin($url) {
    if (!valid_web_destination($url)) { return false; }
    $parts = parse_url($url);
    return $parts['scheme'] === 'https' && !isset($parts['query'], $parts['fragment']) &&
        !isset($parts['query']) && !isset($parts['fragment']) &&
        (!isset($parts['path']) || $parts['path'] === '/');
}
// Validate and normalize the UTC value used by both expiry settings entry points.
function parse_link_expiry(string $value): ?string {
    $value = trim($value);
    if ($value === '') { return null; }
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $value)) {
        $value = str_replace('T', ' ', $value).':00';
    } elseif (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) {
        $value = str_replace('T', ' ', $value);
    }
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) {
        throw new InvalidArgumentException('Invalid expiry date.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s') !== $value || $date->format('Y') < '1000') {
        throw new InvalidArgumentException('Invalid expiry date.');
    }
    return $date->format('Y-m-d H:i:s');
}
// Read-only pending-review input for the separate interstitial policy (#183).
// Derive from accepted reports, not a second flag; reviewed is unresolved.
// The existing link_id/report_id index scopes the bounded lookup to one link.
// No caller may use this result to override get_link or resolve_link eligibility.
function phurl_link_has_unresolved_reports(int $linkId): bool {
    if ($linkId <= 0) { throw new InvalidArgumentException('Invalid stored link identifier.'); }
    return db_query("SELECT 1 FROM ".DB_PREFIX."abuse_reports WHERE link_id=? AND status IN ('pending','reviewed') LIMIT 1", [$linkId])->fetchColumn() !== false;
}
// A link's latest moderation event controls all public access. The table is
// intentionally separate from link settings, so owner edits cannot clear it.
function link_is_quarantined($id): bool {
    $event = db_query("SELECT action FROM ".DB_PREFIX."link_moderation WHERE link_id=? ORDER BY event_id DESC LIMIT 1", [(int)$id])->fetchColumn();
    return $event === 'quarantine';
}
// MariaDB DATETIME values are UTC wall-clock values, not PHP local times.
// Preserve the legacy no-expiry sentinel, but fail closed on malformed values.
function phurl_link_expired(?string $expiry, ?int $now = null): bool {
    if ($expiry === null || $expiry === '0000-00-00 00:00:00') { return false; }
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $expiry)) { return true; }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $expiry, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s') !== $expiry || $date->format('Y') < '1000') { return true; }
    return $date->getTimestamp() <= ($now ?? time());
}
function get_link($alias) {
    if (!valid_alias($alias)) { return false; }
    $result = db_query("SELECT * FROM ".DB_PREFIX."urls WHERE BINARY code=? OR BINARY alias=?", [$alias,$alias]);
    if (db_num_rows($result) !== 1) { return false; }
    $link = db_fetch_assoc($result);
    if (!$link || $link['url'] === '' || phurl_link_expired($link['expire_date'])) { return false; }
    if (link_is_quarantined($link['id'])) { return false; }
    if (destination_reputation($link['url']) !== \Phurl\Security\ReputationVerdict::Allowed) { return false; }
    return $link;
}
function destination_reputation(string $destination): \Phurl\Security\ReputationVerdict {
    static $policy = null;
    if ($policy === null) {
        $raw = getenv('PHURL_REPUTATION_DENY_HOSTS');
        $policy = \Phurl\Security\LocalHostDenylist::fromConfiguration($raw === false ? '' : $raw);
    }
    return $policy->evaluate($destination);
}
function record_click($code) {
    // Best-effort analytics must not block an otherwise valid redirect. The
    // local budget contains no visitor identities and bounds write attempts.
    global $pdo;
    $limit=\Phurl\Analytics\ClickBudget::limit(getenv('PHURL_ANALYTICS_WRITES_PER_SECOND'));
    $directory=sys_get_temp_dir().'/phurl-ng-clicks-'.hash('sha256',__DIR__."\0".DB_HOSTNAME."\0".DB_NAME."\0".DB_PREFIX);
    try {
        if (!\Phurl\Analytics\ClickBudget::admit($directory,$limit)) { return; }
        $country=phurl_click_country($_SERVER);
        // code uses the binary collation and UNIQUE index in the qualified
        // schema. No scan of unrelated links is needed for a click.
        $statement=$pdo->prepare("SET STATEMENT max_statement_time=0.25, innodb_lock_wait_timeout=1 FOR INSERT INTO ".DB_PREFIX."stats (alias,country,clicks) SELECT code, ?, 1 FROM ".DB_PREFIX."urls WHERE code=? AND url<>'' ON DUPLICATE KEY UPDATE clicks=clicks+1");
        $statement->execute([$country,$code]);
    } catch (\Throwable) {
        // A full budget, temporary I/O or database failure drops the estimate
        // without retrying, logging request data, or changing link eligibility.
    }
}
function phurl_click_summary(string $code): array {
    $rows=db_query("SELECT country,SUM(clicks) AS clicks,SUM(SUM(clicks)) OVER () AS total FROM ".DB_PREFIX."stats WHERE BINARY alias=? GROUP BY country ORDER BY clicks DESC,country ASC LIMIT 5", [$code]);
    $total=0; $regions=[];
    while ($row=db_fetch_assoc($rows)) {
        $total=max(0,(int)$row['total']);
        $country=(string)$row['country'];
        $regions[]=['country'=>$country==='Unknown' ? 'Unknown (location not recorded)' : $country,'clicks'=>max(0,(int)$row['clicks'])];
    }
    return ['clicks'=>$total,'regions'=>$regions];
}
function resolve_link($link) {
    // Recheck moderation and local reputation after password verification.
    if (!$link || !valid_destination($link['url']) ||
        \Phurl\Links\UrlPolicy::selfDestination($link['url'],get_phurl_option('site_url'),(string)getenv('PHURL_SITE_ALIASES')) !== false ||
        link_is_quarantined($link['id']) ||
        destination_reputation($link['url']) !== \Phurl\Security\ReputationVerdict::Allowed) {
        http_response_code(404);
        exit('Link not found.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') { record_click($link['code']); }
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: '.$link['url'], true, 302);
    exit;
}
function is_admin_login() {
	is_login();
	global $_USER;
	if (is_login() && $_USER['type'] == 'a') {
		return true;
	} else {
		return false;
	}
}
function require_admin() {
	if (is_admin_login() == false) {
		if (!is_login()) {
			header("Location: ".get_phurl_option("site_url")."/admin/login.php");
		} else {
			header("Location: ".get_phurl_option("site_url")."/admin/");
		}
		exit();
	} else {
		return true;
	}
}
function is_login() {
	if (isset($_SESSION[base64_encode('user')])) {
		$session = $_SESSION[base64_encode('user')];
        if (!is_string($session) || !preg_match('/^[a-f0-9]{64}$/D', $session)) { return false; }
		clean_old_sessions();
		$db_result = db_query("SELECT uId,ip,time FROM ".DB_PREFIX."session WHERE session=?", [hash('sha256', $session)]);
		if (db_num_rows($db_result) != 1) {
			// User's session has expired.
			return false;
			session_destroy();
		} else {
			$db_row = db_fetch_assoc($db_result);
			$db_result = db_query("SELECT * FROM ".DB_PREFIX."users WHERE id=?", [$db_row['uId']]);
			$db_row = db_fetch_assoc($db_result);
			global $_USER;
			if (!$db_row || (string)$db_row['suspended'] !== '0' || (int)$db_row['id'] === 1) { return false; }
			$_USER = array();
			$_USER['id'] = $db_row['id'];
			$_USER['uname'] = $db_row['uname'];
			$_USER['fname'] = $db_row['fname'];
			$_USER['lname'] = $db_row['lname'];
			$_USER['email'] = $db_row['email'];
			$_USER['type'] = $db_row['type'];
			$_USER['apiKey'] = $db_row['apiKey'];
			return true;
		}
	} else {
		// No client side session
		return false;
	}
}
function require_login() {
	if (is_login() == false) {
		header("Location: ".get_phurl_option("site_url")."/admin/login.php");
		exit();
	} else {
		return true;
	}
}
function clean_old_sessions() {
	db_query("DELETE FROM ".DB_PREFIX."session WHERE time<=?", [time() - 86400]);
}
function logout() {
	if (isset($_SESSION[base64_encode('user')])) {
		$session = $_SESSION[base64_encode('user')];
        if (!is_string($session) || !preg_match('/^[a-f0-9]{64}$/D', $session)) { return false; }
		db_query("DELETE FROM ".DB_PREFIX."session WHERE session=?", [hash('sha256', $session)]);
		clean_old_sessions();
		$_SESSION = [];
        setcookie(session_name(), '', ['expires'=>time()-3600, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax']);
        session_destroy();
		header("Location: ".get_phurl_option('site_url'), true, 303);
        exit;
	}
}

function apiKeyGen($len = 32) {
    return substr(bin2hex(random_bytes((int)ceil($len / 2))), 0, $len);
}


function user_sett($type) {
	$setting = get_phurl_option('user_sett');
	if ($type == 'api') {
		$setting = substr($setting, -1);
	} elseif ($type == 'signup') {
		$setting = substr($setting, 0, 1);
	} 
	if ($setting == 1) {
		return true;
	} elseif ($setting == 0) {
		return false;
	}
}



function authenticated_api_key($allowBrowser) {
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($authorization !== '') {
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization, $match)) { return false; }
        $user = db_fetch_assoc(db_query("SELECT id,apiKey FROM ".DB_PREFIX."users WHERE api_token_hash=? AND suspended='0' AND id<>1", [hash('sha256',$match[1])]));
        return $user ? $user['apiKey'] : false;
    }
    if (!$allowBrowser) { return false; }
    require_csrf();
    if (is_login()) {
        global $_USER;
        return $_USER['apiKey'];
    }
    if (user_sett('api')) {
        $user = db_fetch_assoc(db_query("SELECT apiKey FROM ".DB_PREFIX."users WHERE id=1"));
        return $user ? $user['apiKey'] : false;
    }
    return false;
}
// Use the transport peer selected by the web server, not request headers.
// A trusted reverse proxy may resolve the client address at the web-server
// boundary. IPv4-mapped IPv6 shares the IPv4 bucket; IPv6 is grouped per /64.
// Missing/invalid peer addresses share an intentionally conservative bucket.
function api_rate_source(array $server): string {
    $address = $server['REMOTE_ADDR'] ?? '';
    $packed = is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_pton($address) : false;
    if ($packed === false) { return 'unknown'; }
    if (strlen($packed) === 4) { return 'v4:'.bin2hex($packed); }
    if (substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
        return 'v4:'.bin2hex(substr($packed, 12));
    }
    return 'v6-64:'.bin2hex(substr($packed, 0, 8));
}

function api_rate_bucket(string $bucket): string {
    return hash('sha256', 'phurl:api-rate:v1:'.$bucket);
}

function api_rate_setting(string $name, int $default): int {
    $value = getenv($name);
    if ($value === false || $value === '') { return $default; }
    // Invalid operator settings must not silently turn limits into unlimited ones.
    if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 100000) {
        http_response_code(503); exit('Invalid rate-limit configuration.');
    }
    return (int)$value;
}

// An account retains its existing configurable hourly allowance, shared
// across browser sessions, API tokens and both API endpoints. Guest traffic
// has an additional global ceiling and per-source limit, so one guest
// cannot exhaust the guest allowance and guests cannot take every slot.
function consume_api_limit($key, &$retryAfter = null): bool {
    $id = db_query("SELECT id FROM ".DB_PREFIX."users WHERE apiKey=? AND (id=1 OR suspended='0')", [$key])->fetchColumn();
    $retryAfter = 1;
    if ($id === false) { return false; }
    $accountLimit = max(1, min(10000, (int)get_phurl_option('api_limit')));
    $globalLimit = api_rate_setting('PHURL_RATE_GLOBAL_LIMIT', 10000);
    $guestGlobalLimit = api_rate_setting('PHURL_RATE_GUEST_GLOBAL_LIMIT', 1000);
    $guestSourceLimit = api_rate_setting('PHURL_RATE_GUEST_SOURCE_LIMIT', 20);
    if ($guestGlobalLimit >= $globalLimit || $guestSourceLimit > $guestGlobalLimit) {
        http_response_code(503); exit('Invalid rate-limit configuration.');
    }
    $buckets = ['instance' => $globalLimit];
    if ((int)$id === 1) {
        $buckets['guest-global'] = $guestGlobalLimit;
        $buckets['guest-source:'.api_rate_source($_SERVER)] = min($accountLimit, $guestSourceLimit);
    } else {
        $buckets['account:'.(int)$id] = $accountLimit;
    }
    return consume_api_rate_buckets($buckets, $retryAfter);
}

// Keep PDO exceptions visible to this small transaction so a deadlock or
// serialization failure can be retried safely. The shared db_query helper
// deliberately terminates on database errors and is unchanged elsewhere.
function api_rate_query(string $sql, array $parameters = []): PDOStatement {
    global $pdo;
    $statement = $pdo->prepare($sql);
    foreach ($parameters as $index => $parameter) {
        $statement->bindValue($index+1, $parameter, is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->execute();
    return $statement;
}

function api_rate_retryable(PDOException $e): bool {
    return (string)$e->getCode() === '40001';
}

// Reuse the indexed expiry table (separate, hashed API namespace). Lock the
// instance bucket first on every request, so concurrent requests cannot
// bypass a ceiling. All increments commit together, or none do.
function consume_api_rate_buckets(array $buckets, &$retryAfter): bool {
    return consume_rate_buckets($buckets, $retryAfter, 'phurl:api-rate:v1:', 3600);
}

function abuse_report_rate_bucket(string $bucket): string {
    return hash('sha256', 'phurl:abuse-rate:v1:'.$bucket);
}

function consume_report_limit(array $server, &$retryAfter): bool {
    return consume_rate_buckets(
        ['instance' => 100, 'source:'.api_rate_source($server) => 5],
        $retryAfter, 'phurl:abuse-rate:v1:', 900
    );
}

// Namespaces and window sizes are internal constants, not request input.
function consume_rate_buckets(array $buckets, &$retryAfter, string $namespace, int $windowSeconds): bool {
    global $pdo;
    db_connect();
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $now = time();
        $expires = (intdiv($now, $windowSeconds)+1)*$windowSeconds;
        $retryAfter = max(1, $expires-$now);
        try {
            // No phantom reads are needed: the upsert locks each unique
            // bucket. READ COMMITTED avoids gap locks from unrelated expiry
            // scans and concurrent creation of previously unseen buckets.
            api_rate_query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $pdo->beginTransaction();
            foreach ($buckets as $bucket => $limit) {
                $hash = hash('sha256', $namespace.$bucket);
                api_rate_query("INSERT INTO ".DB_PREFIX."auth_attempts (bucket,expires,attempts) VALUES (?,?,0) ON DUPLICATE KEY UPDATE bucket=bucket", [$hash,$expires]);
                $row = api_rate_query("SELECT attempts,expires FROM ".DB_PREFIX."auth_attempts WHERE bucket=? FOR UPDATE", [$hash])->fetch(PDO::FETCH_ASSOC);
                if (!$row) { $pdo->rollBack(); return false; }
                $attempts = (int)$row['expires'] <= $now ? 0 : (int)$row['attempts'];
                if ($attempts >= $limit) {
                    $retryAfter = max(1, (int)$row['expires']-time());
                    $pdo->rollBack();
                    return false;
                }
                $bucketExpires = (int)$row['expires'] <= $now ? $expires : (int)$row['expires'];
                api_rate_query("UPDATE ".DB_PREFIX."auth_attempts SET attempts=?,expires=? WHERE bucket=?", [$attempts+1,$bucketExpires,$hash]);
            }
            $pdo->commit();
            $retryAfter = 0;
            break;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($attempt === 2 || !api_rate_retryable($e)) {
                error_log('Phurl API rate limit database error SQLSTATE '.(string)$e->getCode());
                db_die(__FILE__, __LINE__, '');
            }
            usleep(random_int(1000, 20000));
        }
    }
    // Cleanup only after a successful quota commit; denial never creates
    // buckets, and cleanup contention cannot invalidate a successful charge.
    // READ COMMITTED avoids expiry-range gap locks. The row limit bounds work.
    try {
        api_rate_query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $pdo->beginTransaction();
        api_rate_query("DELETE FROM ".DB_PREFIX."auth_attempts WHERE expires<=? ORDER BY expires LIMIT 256", [$now]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        // Opportunistic cleanup can be retried on a later accepted request.
        error_log('Phurl API rate limit cleanup deferred SQLSTATE '.(string)$e->getCode());
    }
    return true;
}

// Retry only a known pre-commit deadlock or InnoDB lock timeout. A failed
// commit may have taken effect, so never replay that transaction.
function auth_rate_retryable(PDOException $e): bool {
    return api_rate_retryable($e) ||
        ((string)$e->getCode() === 'HY000' && (int)($e->errorInfo[1] ?? 0) === 1205);
}

function consume_auth_attempt($bucket, $limit) {
    global $pdo;
    db_connect();
    $key = hash('sha256', $bucket);
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $now = time();
        $committing = false;
        try {
            api_rate_query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $pdo->beginTransaction();
            api_rate_query("INSERT INTO ".DB_PREFIX."auth_attempts (bucket,expires,attempts) VALUES (?,?,0) ON DUPLICATE KEY UPDATE bucket=bucket", [$key,$now+900]);
            $row = api_rate_query("SELECT attempts,expires FROM ".DB_PREFIX."auth_attempts WHERE bucket=? FOR UPDATE", [$key])->fetch(PDO::FETCH_ASSOC);
            if (!$row) { $pdo->rollBack(); return false; }
            $expired = (int)$row['expires'] <= $now;
            $attempts = $expired ? 0 : (int)$row['attempts'];
            if ($attempts >= $limit) { $pdo->rollBack(); return false; }
            $expires = $expired ? $now+900 : (int)$row['expires'];
            api_rate_query("UPDATE ".DB_PREFIX."auth_attempts SET attempts=?,expires=? WHERE bucket=?", [$attempts+1,$expires,$key]);
            $committing = true;
            $pdo->commit();
            break;
        } catch (PDOException $e) {
            try {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
            } catch (PDOException $rollbackError) {
                // Transaction outcome is now uncertain; fail closed.
                db_die(__FILE__, __LINE__, '');
            }
            if ($committing || $attempt === 2 || !auth_rate_retryable($e)) {
                error_log('Phurl authentication rate limit database error SQLSTATE '.(string)$e->getCode());
                db_die(__FILE__, __LINE__, '');
            }
            usleep(random_int(1000, 20000));
        }
    }
    // Expiry cleanup is bounded and cannot undo a successfully charged
    // attempt. It must not hold unrelated range locks before quota charging.
    try {
        api_rate_query("DELETE FROM ".DB_PREFIX."auth_attempts WHERE expires<=? ORDER BY expires LIMIT 256", [$now]);
    } catch (PDOException $e) {
        error_log('Phurl authentication rate limit cleanup deferred SQLSTATE '.(string)$e->getCode());
    }
    return true;
}
function throttle_login($username) {
    // REMOTE_ADDR only: do not trust client-controlled forwarded headers.
    return consume_auth_attempt('login-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 60)
        && consume_auth_attempt('login-user:'.strtolower($username), 12);
}
function throttle_password_link($code) {
    return consume_auth_attempt('link-source:'.($_SERVER['REMOTE_ADDR'] ?? ''), 60)
        && consume_auth_attempt('link-code:'.$code, 15);
}
