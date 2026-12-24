<?php
declare(strict_types=1);

require_once __DIR__.'/../includes/UrlPolicy.php';

use Phurl\Links\UrlPolicy;

$assertPolicy = static function (bool $actual, bool $expected, string $fixture): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "URL policy test failed: ".$fixture."\n");
        exit(1);
    }
};

foreach ([
    ['a', true], ['Ab_12-custom', true], ['_', true], [str_repeat('x', 40), true],
    [str_repeat('x', 41), false], ['Admin', false], ['API', false],
    ['a-', false], ['-a', false], ['bad/path', false], ['bad alias', false],
    ["a\n", false], ['', false], [null, false], [12, false], [[], false],
] as $index => [$value, $expected]) {
    $assertPolicy(UrlPolicy::validAlias($value), $expected, "alias #".$index);
}
foreach ([
    ['https://example.org/a?x=one%20two', true], ['http://example.org:8080/a#b', true],
    ['HTTPS://example.org/', true], ['https://example.org/'.str_repeat('a', 4076), true],
    ['https://example.org/'.str_repeat('a', 4077), false],
    ['javascript:alert(1)', false], ['file:///etc/passwd', false], ['mailto:a@example.org', false],
    ['https://name:pass@example.org', false], ['https://example.org/a b', false],
    ["https://example.org/\r\nX: test", false], ['https://example.org\\@example.net/', false],
    ['//example.org', false], ['https://', false], [null, false], [[], false],
] as $index => [$value, $expected]) {
    $assertPolicy(UrlPolicy::validDestination($value), $expected, "destination #".$index);
}
echo "Pure URL policy fixtures passed.\n";
