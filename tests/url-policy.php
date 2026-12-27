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
    $assertPolicy(UrlPolicy::validWebDestination($value), $expected, "destination #".$index);
}
foreach ([
    ['mailto:contact+tag@example.invalid', true],
    ['MAILTO:one.two@example.invalid', true],
    ['mailto:one@example.invalid,two@example.invalid', false],
    ['mailto:one@example.invalid?subject=test', false],
    ['mailto:one@example.invalid?bcc=other@example.invalid', false],
    ['mailto:one%0d%0a@example.invalid', false],
    ['mailto://one@example.invalid', false],
    ['mailto:one@example.invalid#fragment', false],
    ["mailto:one@example.invalid\n", false],
    ['mailto:one..two@example.invalid', false],
    ['mailto:one@example..invalid', false],
    ['mailto:one@localhost', false],
    ['mailto:'.str_repeat('a', 256).'@example.invalid', false],
    ['https://example.invalid', false],
    ['mailto:one@éxample.invalid', false],
    ['mailto:one\\@example.invalid', false],
    [null, false], [[], false],
] as $index => [$value, $expected]) {
    $assertPolicy(UrlPolicy::validMailtoDestination($value), $expected, "mailto #".$index);
}
foreach ([
    ['https://SHORT.EXAMPLE./a','https://short.example','',true],
    ['http://www.short.example:8080/a','https://short.example','',true],
    ['https://short.example/a','https://www.short.example','',true],
    ['https://short.example.evil.invalid/a','https://short.example','',false],
    ['https://other.short.example/a','https://short.example','',false],
    ['https://alternate.example/a','https://short.example','alternate.example',true],
    ['https://alternate.example./a','https://short.example','Alternate.Example',true],
    ['https://elsewhere.example/a','https://short.example','*.example',null],
    ['https://[2001:db8::1]/a','https://[2001:0db8:0:0:0:0:0:1]','',true],
    ['https://127.0.0.1/a','https://127.0.0.1','',true],
    ['https://localhost/a','https://localhost:18443','',true],
    ['mailto:admin@short.example','https://short.example','',false],
] as [$destination,$origin,$aliases,$expected]) {
    if (UrlPolicy::selfDestination($destination,$origin,$aliases)!==$expected) {
        fwrite(STDERR,"Self-host fixture failed: ".$destination."\n"); exit(1);
    }
}
echo "Pure URL policy fixtures passed.\n";
