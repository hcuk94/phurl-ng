<?php
declare(strict_types=1);

namespace Phurl\Security;

enum ReputationVerdict
{
    case Allowed;
    case Blocked;
    case Unavailable;
}

interface DestinationReputationProvider
{
    public function evaluate(string $destination): ReputationVerdict;
}

/**
 * A locally configured DNS-host policy, not proof of a destination's safety.
 * No requests, DNS resolution, persistence or third-party disclosure.
 */
final class LocalHostDenylist implements DestinationReputationProvider
{
    /** @param list<string> $hosts */
    private function __construct(private readonly array $hosts, private readonly bool $valid)
    {
    }

    public static function fromConfiguration(string $configuration): self
    {
        if ($configuration === '') {
            return new self([], true);
        }
        if (strlen($configuration) > 16384) {
            return new self([], false);
        }
        $entries = explode(',', $configuration);
        if (count($entries) > 256) {
            return new self([], false);
        }
        $hosts = [];
        foreach ($entries as $entry) {
            $host = self::canonicalDnsHost(trim($entry, ' '));
            if ($host === null || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return new self([], false);
            }
            $hosts[] = $host;
        }
        return new self(array_values(array_unique($hosts)), true);
    }

    private static function canonicalDnsHost(string $host): ?string
    {
        $host = strtolower($host);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253 ||
            !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) ||
            preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D', $host)) {
            return null;
        }
        return $host;
    }

    public function evaluate(string $destination): ReputationVerdict
    {
        if (!$this->valid) {
            return ReputationVerdict::Unavailable;
        }
        if ($this->hosts === []) {
            return ReputationVerdict::Allowed;
        }
        $parts = parse_url($destination);
        if (!is_array($parts) || !isset($parts['scheme'])) {
            return ReputationVerdict::Unavailable;
        }
        // Non-web schemes are outside this DNS-host policy. Syntax policy remains separate.
        if (strtolower($parts['scheme']) === 'mailto') {
            return ReputationVerdict::Allowed;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
            !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return ReputationVerdict::Unavailable;
        }
        $host = $parts['host'];
        // Canonical address literals are not DNS names and aren't covered by this list.
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']')
            ? substr($host, 1, -1) : $host;
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return ReputationVerdict::Allowed;
        }
        $host = self::canonicalDnsHost($host);
        if ($host === null) {
            return ReputationVerdict::Unavailable;
        }
        foreach ($this->hosts as $rule) {
            if ($host === $rule || str_ends_with($host, '.'.$rule)) {
                return ReputationVerdict::Blocked;
            }
        }
        return ReputationVerdict::Allowed;
    }
}
