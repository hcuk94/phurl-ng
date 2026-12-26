<?php
declare(strict_types=1);
require __DIR__ . '/../scripts/redirect-benchmark.php';

function bench_check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

$alias = 'bench-' . str_repeat('a', 32);
$options = bench_options($alias);
bench_check($options[CURLOPT_URL] === 'http://127.0.0.1:18280/' . $alias, 'fixed loopback URL');
bench_check($options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_MAXREDIRS] === 0, 'never follow redirects');
bench_check($options[CURLOPT_PROTOCOLS_STR] === 'http' && $options[CURLOPT_PROXY] === '' && $options[CURLOPT_NOPROXY] === '*', 'never proxy or change scheme');
bench_check($options[CURLOPT_HTTPGET] && $options[CURLOPT_FRESH_CONNECT] && $options[CURLOPT_FORBID_REUSE], 'fresh GET each time');
bench_check($options[CURLOPT_TIMEOUT_MS] === 2000 && $options[CURLOPT_CONNECTTIMEOUT_MS] === 2000, 'bounded transport');
foreach (['http://public.example/', '../test', 'bench-' . str_repeat('a', 32) . "\n"] as $bad) {
    try {
        bench_url($bad);
        throw new RuntimeException('accepted invalid alias');
    } catch (InvalidArgumentException) {
    }
}
bench_check(bench_classify(302, [BENCH_DESTINATION], CURLE_OK, 2.0)[0] === 'ok', 'valid exact redirect');
bench_check(bench_classify(200, [BENCH_DESTINATION], CURLE_OK, 2.0)[0] === 'wrong_status', 'wrong status');
foreach ([[], ['https://other.invalid/'], [BENCH_DESTINATION, BENCH_DESTINATION]] as $badLocations) {
    bench_check(bench_classify(302, $badLocations, CURLE_OK, 2.0)[0] === 'wrong_location', 'wrong or duplicate Location');
}
bench_check(bench_classify(302, [BENCH_DESTINATION], CURLE_OPERATION_TIMEDOUT, null)[0] === 'transport_error', 'timeout');
$results = array_map(static fn(int $i): array => ['ok', (float) $i], range(1, 100));
$results[] = ['wrong_status', 9999];
$results[] = ['deadline_skipped', null];
$summary = bench_summary($results, 2.0, 4);
bench_check($summary['latency_ms_success_only'] === ['p50' => 50.0, 'p95' => 95.0, 'p99' => 99.0], 'nearest rank on successes only');
bench_check($summary['attempted'] === 101 && $summary['errors'] === 2 && $summary['successful_requests_per_second'] === 50.0, 'error and throughput accounting');
bench_check(bench_summary([['transport_error', null]], 1.0, 1)['latency_ms_success_only']['p99'] === null, 'no successes');
foreach ([[1000000, 4], [100, 1000]] as [$samples, $concurrency]) {
    try {
        bench_phase($alias, $samples, $concurrency);
        throw new RuntimeException('accepted unbounded load');
    } catch (InvalidArgumentException) {
    }
}
$calls = [];
$failure = static function (string $alias, int $samples, int $concurrency) use (&$calls): array {
    $calls[] = [$samples, $concurrency];
    return ['errors' => 1];
};
bench_check(!bench_run($alias, $failure)['all_phases_passed'] && $calls === [[10, 1]], 'failed warmup aborts');
$calls = [];
$failureAfterWarmup = static function (string $alias, int $samples, int $concurrency) use (&$calls): array {
    $calls[] = [$samples, $concurrency];
    return ['errors' => count($calls) === 1 ? 0 : 1];
};
bench_check(!bench_run($alias, $failureAfterWarmup)['all_phases_passed'] && $calls === [[10, 1], [100, 1]], 'failed phase aborts');
echo "PHP benchmark no-network checks passed\n";
