<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/DestinationReputation.php';
use Phurl\Security\LocalHostDenylist;
use Phurl\Security\ReputationVerdict;

function expectVerdict(string $policy, string $destination, ReputationVerdict $expected): void
{
    if (LocalHostDenylist::fromConfiguration($policy)->evaluate($destination) !== $expected) {
        throw new RuntimeException('Unexpected reputation verdict for fixture: '.$destination);
    }
}

$list = ' BLOCKED.example.invalid. , other.invalid';
foreach ([
    'https://blocked.example.invalid/',
    'http://BLOCKED.example.invalid.:8080/path',
    'https://one.two.blocked.example.invalid/?secret=fixture',
    'https://other.invalid/',
] as $url) {
    expectVerdict($list, $url, ReputationVerdict::Blocked);
}
foreach ([
    'https://notblocked.example.invalid/',
    'https://blocked.example.invalid.unrelated.invalid/',
    'https://allowed.invalid/blocked.example.invalid',
    'https://allowed.invalid/?next=https://blocked.example.invalid/',
    'https://192.0.2.1/',
    'https://[2001:db8::1]/',
    'mailto:test@blocked.example.invalid',
] as $url) {
    expectVerdict($list, $url, ReputationVerdict::Allowed);
}
foreach ([
    'https://blocked.example.invalid@allowed.invalid/',
    'https://%62locked.example.invalid/',
    'https://blocked.example.invalid../',
    'https://127.1/',
    'https://0x7f000001/',
    'https://singlelabel/',
    'https://blocked。example.invalid/',
] as $url) {
    expectVerdict($list, $url, ReputationVerdict::Unavailable);
}
foreach ([
    ' ', ',', 'one.invalid,', 'one.invalid,,two.invalid', 'https://blocked.example.invalid',
    '*.example.invalid', 'blocked.example.invalid/path', 'blocked.example.invalid:443',
    'bad_label.invalid', '1.2.3.4', 'one.0x7f01', 'one.123', '::1',
    'example.invalid..', '-example.invalid', str_repeat('x', 64).'.invalid',
    str_repeat('a', 16385), implode(',', array_fill(0, 257, 'fixture.invalid')),
    "one.invalid,\ntwo.invalid",
] as $configuration) {
    expectVerdict($configuration, 'https://allowed.invalid/', ReputationVerdict::Unavailable);
}
expectVerdict('', 'https://blocked.example.invalid/', ReputationVerdict::Allowed);
expectVerdict('', 'https://singlelabel/', ReputationVerdict::Allowed);
echo "Local reputation fixtures passed.\n";
