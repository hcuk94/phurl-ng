<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/WebRiskLookup.php';

use Phurl\Security\GoogleWebRiskLookup;
use Phurl\Security\RemoteReputationResult;
use Phurl\Security\RemoteReputationStatus;
use Phurl\Security\WebRiskHttpResponse;
use Phurl\Security\WebRiskLookupRequest;
use Phurl\Security\WebRiskTransport;

/** Fake responses only. Never build or use the cURL transport in this test. */
final class FixtureTransport implements WebRiskTransport
{
    public int $calls = 0;
    public ?WebRiskLookupRequest $last = null;
    public bool $throw = false;

    public function __construct(public ?WebRiskHttpResponse $response)
    {
    }

    public function fetch(WebRiskLookupRequest $request): ?WebRiskHttpResponse
    {
        $this->calls++;
        $this->last = $request;
        if ($this->throw) {
            throw new RuntimeException('synthetic transport failure');
        }
        return $this->response;
    }
}

function verify(bool $passed, string $name): void
{
    if (!$passed) {
        throw new RuntimeException('Web Risk fixture failed: '.$name);
    }
}

// Verify the CI fixture is actually running with its defensive restrictions.
if (getenv('PHURL_WEBRISK_OFFLINE_TEST') === '1') {
    verify(!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN), 'URL stream wrappers disabled');
    foreach ([
        'curl_init', 'curl_multi_init', 'fsockopen', 'pfsockopen',
        'stream_socket_client', 'socket_create', 'socket_create_listen',
        'socket_create_pair', 'exec', 'shell_exec', 'system', 'passthru',
        'proc_open', 'popen', 'pcntl_exec',
    ] as $function) {
        verify(!function_exists($function), 'fixture restriction: '.$function);
    }
}

$key = 'fixture_key_NOT_A_REAL_CREDENTIAL';
$url = 'https://destination.example.invalid/path?token=synthetic%26value&x=1#fragment';
$transport = new FixtureTransport(new WebRiskHttpResponse(200, '{}'));
$disabled = new GoogleWebRiskLookup($transport, $key);
verify($disabled->lookup($url)->status === RemoteReputationStatus::Disabled, 'disabled by default');
verify($transport->calls === 0, 'disabled never calls transport');
$noKey = new GoogleWebRiskLookup($transport, '', true);
verify($noKey->lookup($url)->status === RemoteReputationStatus::Unavailable, 'missing key');
$invalidKey = new GoogleWebRiskLookup($transport, "fixture\r\nheader:test", true);
verify($invalidKey->lookup($url)->status === RemoteReputationStatus::Unavailable, 'invalid key');
$lookup = new GoogleWebRiskLookup($transport, $key, true);
verify($lookup->lookup('mailto:test@example.invalid')->status === RemoteReputationStatus::Unsupported, 'non-web scheme');
foreach ([
    'https://user:pass@destination.example.invalid/',
    "https://destination.example.invalid/\nfixture",
    'https://destination.example.invalid/'.str_repeat('a', 4096),
    'https://destination.example.invalid/'.str_repeat('%', 2800),
] as $invalid) {
    verify($lookup->lookup($invalid)->status === RemoteReputationStatus::Unavailable, 'invalid web destination');
}
verify($transport->calls === 0, 'invalid inputs never call transport');
$result = $lookup->lookup($url);
verify($result->status === RemoteReputationStatus::NoMatch && $result->categories === [] && $result->cacheUntil === null, 'empty object is no match, not safe');
verify($transport->calls === 1 && $transport->last !== null, 'exactly one opt-in lookup');
$requestUrl = $transport->last->url();
verify($requestUrl === 'https://webrisk.googleapis.com/v1/uris:search?uri='.rawurlencode($url).'&threatTypes=SOCIAL_ENGINEERING&threatTypes=MALWARE&threatTypes=UNWANTED_SOFTWARE', 'fixed HTTPS endpoint and escaped query');
verify(!str_contains($requestUrl, $key), 'no key in request URL');
verify(in_array('x-goog-api-key: '.$key, $transport->last->headers(), true), 'credential header');
ob_start();
var_dump($lookup, $transport->last, new WebRiskHttpResponse(200, $url));
$debug = ob_get_clean();
verify(!str_contains($debug, $key) && !str_contains($debug, $url), 'redacted debug output');

$future = gmdate('Y-m-d\TH:i:s', time()+3600);
$body = json_encode(['threat'=>['threatTypes'=>['SOCIAL_ENGINEERING','MALWARE'], 'expireTime'=>$future.'.123456789Z']], JSON_THROW_ON_ERROR);
$transport->response = new WebRiskHttpResponse(200, $body);
$result = $lookup->lookup($url);
verify($result->status === RemoteReputationStatus::Match, 'listed threat');
verify($result->categories === ['SOCIAL_ENGINEERING','MALWARE'], 'matching categories');
verify($result->cacheUntil?->format('Y-m-d\TH:i:s\Z') === $future.'Z', 'cache expiry conservatively truncated');
foreach ([
    null,
    new WebRiskHttpResponse(302, '{}'),
    new WebRiskHttpResponse(429, '{}'),
    new WebRiskHttpResponse(500, '{}'),
    new WebRiskHttpResponse(200, ''),
    new WebRiskHttpResponse(200, 'null'),
    new WebRiskHttpResponse(200, '[]'),
    new WebRiskHttpResponse(200, '{"error":{}}'),
    new WebRiskHttpResponse(200, '{} trailing'),
    new WebRiskHttpResponse(200, str_repeat(' ', WebRiskLookupRequest::MAX_RESPONSE_BYTES).'{}'),
    new WebRiskHttpResponse(200, '{"threat":{}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":[],"expireTime":"'.$future.'Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["UNRECOGNIZED"],"expireTime":"'.$future.'Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE","MALWARE"],"expireTime":"'.$future.'Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":[{}],"expireTime":"'.$future.'Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE"],"expireTime":"2020-02-30T10:00:00Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE"],"expireTime":"2020-01-01T10:00:00Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE"],"expireTime":"'.$future.'+00:00"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE"],"expireTime":"'.$future.'.1234567890Z"}}'),
    new WebRiskHttpResponse(200, '{"threat":{"threatTypes":["MALWARE"],"expireTime":"'.$future.'Z","extra":true}}'),
] as $response) {
    $transport->response = $response;
    $result = $lookup->lookup($url);
    verify($result->status === RemoteReputationStatus::Unavailable && $result->categories === [] && $result->cacheUntil === null, 'malformed/unavailable response fails closed');
}
$transport->throw = true;
verify($lookup->lookup($url)->status === RemoteReputationStatus::Unavailable, 'transport exception becomes generic unavailable');
echo "Web Risk adapter fixtures passed (fake transport only).\n";
