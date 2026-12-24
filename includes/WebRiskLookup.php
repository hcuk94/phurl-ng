<?php
declare(strict_types=1);

namespace Phurl\Security;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use SensitiveParameter;
use Throwable;

/** Remote provider results deliberately do not certify that a destination is safe. */
enum RemoteReputationStatus
{
    case NoMatch;
    case Match;
    case Unavailable;
    case Disabled;
    case Unsupported;
}

/** Cache metadata for a future local screening store; no URL, credentials or body. */
final readonly class RemoteReputationResult
{
    /** @param list<string> $categories */
    private function __construct(
        public RemoteReputationStatus $status,
        public array $categories = [],
        public ?DateTimeImmutable $cacheUntil = null,
    ) {
    }

    public static function noMatch(): self
    {
        // Lookup responses with no match do not provide a negative-cache expiry.
        return new self(RemoteReputationStatus::NoMatch);
    }

    /** @param list<string> $categories */
    public static function match(array $categories, DateTimeImmutable $cacheUntil): self
    {
        return new self(RemoteReputationStatus::Match, $categories, $cacheUntil);
    }

    public static function unavailable(): self
    {
        return new self(RemoteReputationStatus::Unavailable);
    }

    public static function disabled(): self
    {
        return new self(RemoteReputationStatus::Disabled);
    }

    public static function unsupported(): self
    {
        return new self(RemoteReputationStatus::Unsupported);
    }
}

interface RemoteDestinationReputationProvider
{
    public function lookup(#[SensitiveParameter] string $destination): RemoteReputationResult;
}

/** Fixed-host, bounded request. Never expose request objects in logs. */
final readonly class WebRiskLookupRequest
{
    public const THREAT_TYPES = ['SOCIAL_ENGINEERING', 'MALWARE', 'UNWANTED_SOFTWARE'];
    public const MAX_RESPONSE_BYTES = 16384;
    private const ENDPOINT = 'https://webrisk.googleapis.com/v1/uris:search';

    public function __construct(
        #[SensitiveParameter] private string $destination,
        #[SensitiveParameter] private string $apiKey,
    ) {
        // URL and credential validation are enforced before a request can be constructed.
        if (strlen($destination) > 4096 ||
            preg_match('/[\x00-\x20\x7f\\\\]/', $destination) ||
            filter_var($destination, FILTER_VALIDATE_URL) === false ||
            !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $apiKey)) {
            throw new \InvalidArgumentException('Invalid reputation lookup request.');
        }
        $parts = parse_url($destination);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) ||
            !in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
            isset($parts['user']) || isset($parts['pass']) ||
            strlen($this->url()) > 8192) {
            throw new \InvalidArgumentException('Invalid reputation lookup request.');
        }
    }

    public function url(): string
    {
        $query = 'uri='.rawurlencode($this->destination);
        foreach (self::THREAT_TYPES as $type) {
            $query .= '&threatTypes='.$type;
        }
        return self::ENDPOINT.'?'.$query;
    }

    /** @return list<string> */
    public function headers(): array
    {
        return ['Accept: application/json', 'x-goog-api-key: '.$this->apiKey];
    }

    public function __debugInfo(): array
    {
        return ['endpoint' => self::ENDPOINT, 'destination' => '[redacted]', 'apiKey' => '[redacted]'];
    }
}

final readonly class WebRiskHttpResponse
{
    public function __construct(public int $status, #[SensitiveParameter] public string $body)
    {
    }

    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'body' => '[redacted]'];
    }
}

interface WebRiskTransport
{
    public function fetch(#[SensitiveParameter] WebRiskLookupRequest $request): ?WebRiskHttpResponse;
}

/**
 * Intended only for an explicitly enabled background/creation screening service.
 * It never connects to the submitted destination and never follows redirects.
 */
final class CurlWebRiskTransport implements WebRiskTransport
{
    public function fetch(#[SensitiveParameter] WebRiskLookupRequest $request): ?WebRiskHttpResponse
    {
        if (!function_exists('curl_init') || !defined('CURLOPT_PROTOCOLS_STR')) {
            return null;
        }
        $handle = null;
        $body = '';
        try {
            $handle = @curl_init();
            if ($handle === false || !@curl_setopt_array($handle, [
                CURLOPT_URL => $request->url(),
                CURLOPT_HTTPHEADER => $request->headers(),
                CURLOPT_HTTPGET => true,
                CURLOPT_PROTOCOLS_STR => 'https',
                CURLOPT_REDIR_PROTOCOLS_STR => 'https',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                // Do not silently route customer URLs or API keys through an environment proxy.
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS => 2500,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_HEADER => false,
                CURLOPT_VERBOSE => false,
                CURLOPT_WRITEFUNCTION => static function ($unused, #[SensitiveParameter] string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > WebRiskLookupRequest::MAX_RESPONSE_BYTES) {
                        return 0; // Abort oversized response; never accept a truncated result.
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ])) {
                return null;
            }
            if (@curl_exec($handle) !== true) {
                return null;
            }
            return new WebRiskHttpResponse((int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body);
        } catch (Throwable) {
            // Error strings from HTTP clients can include the full query URL. Do not log or return them.
            return null;
        } finally {
            if ($handle instanceof \CurlHandle) {
                unset($handle);
            }
        }
    }
}

/**
 * Google Web Risk Lookup adapter. Not connected to the application yet: activation
 * requires the persistent cache/recheck and operator privacy/terms workflow.
 */
final class GoogleWebRiskLookup implements RemoteDestinationReputationProvider
{
    public function __construct(
        private readonly WebRiskTransport $transport,
        #[SensitiveParameter] private readonly string $apiKey = '',
        private readonly bool $allowFullUrlDisclosure = false,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['allowFullUrlDisclosure' => $this->allowFullUrlDisclosure, 'apiKey' => '[redacted]'];
    }

    public function lookup(#[SensitiveParameter] string $destination): RemoteReputationResult
    {
        if (!$this->allowFullUrlDisclosure) {
            return RemoteReputationResult::disabled();
        }
        if (!preg_match('/^https?:\/\//i', $destination)) {
            return RemoteReputationResult::unsupported();
        }
        try {
            $request = new WebRiskLookupRequest($destination, $this->apiKey);
            $response = $this->transport->fetch($request);
            if ($response === null || $response->status !== 200 ||
                strlen($response->body) > WebRiskLookupRequest::MAX_RESPONSE_BYTES) {
                return RemoteReputationResult::unavailable();
            }
            return self::decode($response->body);
        } catch (Throwable) {
            return RemoteReputationResult::unavailable();
        }
    }

    private static function decode(#[SensitiveParameter] string $body): RemoteReputationResult
    {
        try {
            $value = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return RemoteReputationResult::unavailable();
        }
        if (!$value instanceof \stdClass) {
            return RemoteReputationResult::unavailable();
        }
        if (get_object_vars($value) === []) {
            return RemoteReputationResult::noMatch();
        }
        if (count(get_object_vars($value)) !== 1 || !isset($value->threat) ||
            !$value->threat instanceof \stdClass ||
            count(get_object_vars($value->threat)) !== 2 ||
            !isset($value->threat->threatTypes, $value->threat->expireTime)) {
            return RemoteReputationResult::unavailable();
        }
        $types = $value->threat->threatTypes;
        $expiry = $value->threat->expireTime;
        if (!is_array($types) || $types === [] || count($types) > count(WebRiskLookupRequest::THREAT_TYPES) ||
            !is_string($expiry) ||
            !preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.[0-9]{1,9})?Z$/D', $expiry, $match)) {
            return RemoteReputationResult::unavailable();
        }
        $seen = [];
        foreach ($types as $type) {
            if (!is_string($type) || !in_array($type, WebRiskLookupRequest::THREAT_TYPES, true) ||
                in_array($type, $seen, true)) {
                return RemoteReputationResult::unavailable();
            }
            $seen[] = $type;
        }
        // PHP has microsecond precision; truncate fractional seconds conservatively
        // rather than caching the provider's unsafe verdict beyond its expiration.
        $seconds = $match[1].'Z';
        $until = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $seconds, new DateTimeZone('UTC'));
        if ($until === false || $until->format('Y-m-d\TH:i:s\Z') !== $seconds ||
            $until->getTimestamp() <= time()) {
            return RemoteReputationResult::unavailable();
        }
        return RemoteReputationResult::match($seen, $until);
    }
}
