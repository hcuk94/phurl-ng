<?php
declare(strict_types=1);

/** Bounded synthetic-only benchmark; invoked only by the disposable CI fixture. */
const BENCH_DESTINATION = 'https://benchmark-target.example.invalid/synthetic';
const BENCH_WARMUP = 10;
const BENCH_SAMPLES = 100;
const BENCH_CONCURRENCIES = [1, 4];
const BENCH_PHASE_SECONDS = 30;

function bench_alias(string $alias): bool
{
    return preg_match('/\Abench-[0-9a-f]{32}\z/', $alias) === 1;
}

function bench_url(string $alias): string
{
    if (!bench_alias($alias)) {
        throw new InvalidArgumentException('Invalid synthetic alias');
    }
    return 'http://127.0.0.1:18280/' . $alias;
}

function bench_classify(int $status, array $locations, int $result, ?float $elapsed): array
{
    if ($result !== CURLE_OK || $elapsed === null) {
        return ['transport_error', $elapsed];
    }
    if ($status !== 302) {
        return ['wrong_status', $elapsed];
    }
    if ($locations !== [BENCH_DESTINATION]) {
        return ['wrong_location', $elapsed];
    }
    return ['ok', $elapsed];
}

function bench_options(string $alias): array
{
    return [
        CURLOPT_URL => bench_url($alias),
        CURLOPT_PROTOCOLS_STR => 'http',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Connection: close'],
        CURLOPT_FRESH_CONNECT => true,
        CURLOPT_FORBID_REUSE => true,
        CURLOPT_CONNECTTIMEOUT_MS => 2000,
        CURLOPT_TIMEOUT_MS => 2000,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_WRITEFUNCTION => static fn(CurlHandle $handle, string $body): int => strlen($body),
    ];
}

/**
 * Issue up to four GETs. One new connection each; record elapsed time to the
 * terminating response-header line. Discard bodies and never resolve Location.
 */
function bench_batch(string $alias, int $size): array
{
    if ($size < 1 || $size > max(BENCH_CONCURRENCIES)) {
        throw new InvalidArgumentException('Invalid batch size');
    }
    $multi = curl_multi_init();
    $requests = [];
    $results = [];
    try {
        for ($i = 0; $i < $size; $i++) {
            $handle = curl_init();
            $state = (object) ['start' => hrtime(true), 'locations' => [], 'elapsed' => null];
            $options = bench_options($alias);
            $options[CURLOPT_HEADERFUNCTION] = static function (CurlHandle $handle, string $line) use ($state): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $state->locations = [];
                    $state->elapsed = null;
                } elseif (stripos($line, 'Location:') === 0) {
                    $state->locations[] = trim(substr($line, 9));
                } elseif ($line === "\r\n") {
                    $state->elapsed = (hrtime(true) - $state->start) / 1e6;
                }
                return strlen($line);
            };
            if (!curl_setopt_array($handle, $options) || curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                throw new RuntimeException('Failed to configure loopback transfer');
            }
            $requests[spl_object_id($handle)] = [$handle, $state];
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($status !== CURLM_OK) {
                throw new RuntimeException('curl multi transport failed');
            }
            while (($message = curl_multi_info_read($multi)) !== false) {
                $handle = $message['handle'];
                [$handle, $state] = $requests[spl_object_id($handle)];
                $results[] = bench_classify(
                    (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                    $state->locations,
                    $message['result'],
                    $state->elapsed
                );
                curl_multi_remove_handle($multi, $handle);
                unset($requests[spl_object_id($handle)]);
            }
            if ($running && curl_multi_select($multi, 0.1) === -1) {
                usleep(10000);
            }
        } while ($running);
        if (count($results) !== $size) {
            throw new RuntimeException('Incomplete batch');
        }
    } finally {
        foreach ($requests as [$handle]) {
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
    }
    return $results;
}

function bench_summary(array $results, float $elapsed, int $concurrency): array
{
    $latencies = [];
    $counts = [];
    foreach ($results as [$status, $value]) {
        $counts[$status] = ($counts[$status] ?? 0) + 1;
        if ($status === 'ok') {
            $latencies[] = $value;
        }
    }
    sort($latencies, SORT_NUMERIC);
    ksort($counts);
    $successful = $counts['ok'] ?? 0;
    $percentile = static fn(float $p): ?float => $latencies
        ? round($latencies[(int) ceil($p * count($latencies)) - 1], 3)
        : null;
    $failures = $counts;
    unset($failures['ok']);
    return [
        'concurrency' => $concurrency,
        'scheduled' => count($results),
        'attempted' => count($results) - ($counts['deadline_skipped'] ?? 0),
        'successful' => $successful,
        'errors' => count($results) - $successful,
        'failures' => (object) $failures,
        'wall_seconds' => round($elapsed, 6),
        'successful_requests_per_second' => $elapsed > 0 ? round($successful / $elapsed, 3) : null,
        'latency_ms_success_only' => ['p50' => $percentile(.50), 'p95' => $percentile(.95), 'p99' => $percentile(.99)],
    ];
}

function bench_phase(string $alias, int $samples, int $concurrency): array
{
    if (!bench_alias($alias)
        || !in_array($samples, [BENCH_WARMUP, BENCH_SAMPLES], true)
        || !in_array($concurrency, BENCH_CONCURRENCIES, true)) {
        throw new InvalidArgumentException('Phase outside fixed fixture bounds');
    }
    $start = hrtime(true);
    $results = [];
    // Batches keep active concurrency at most four and avoid opening any
    // new requests after the phase deadline; each transfer is capped at 2s.
    while (count($results) < $samples) {
        if ((hrtime(true) - $start) / 1e9 >= BENCH_PHASE_SECONDS) {
            $results = array_merge($results, array_fill(0, $samples - count($results), ['deadline_skipped', null]));
            break;
        }
        $results = array_merge($results, bench_batch($alias, min($concurrency, $samples - count($results))));
    }
    return bench_summary($results, (hrtime(true) - $start) / 1e9, $concurrency);
}

function bench_run(string $alias, ?callable $phase = null): array
{
    $phase ??= 'bench_phase';
    $warmup = $phase($alias, BENCH_WARMUP, 1);
    $phases = [];
    if ($warmup['errors'] === 0) {
        foreach (BENCH_CONCURRENCIES as $concurrency) {
            $measured = $phase($alias, BENCH_SAMPLES, $concurrency);
            $phases[] = $measured;
            if ($measured['errors'] !== 0) {
                break;
            }
        }
    }
    return [
        'warmup' => $warmup,
        'measured' => $phases,
        'all_phases_passed' => $warmup['errors'] === 0 && count($phases) === count(BENCH_CONCURRENCIES)
            && array_reduce($phases, static fn(bool $ok, array $entry): bool => $ok && $entry['errors'] === 0, true),
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true'
        || getenv('PHURL_DISPOSABLE_CI_FIXTURE') !== '1'
        || getenv('PHURL_BENCHMARK_FIXTURE') !== '1'
        || $argc !== 2 || !bench_alias($argv[1]) || !extension_loaded('curl')) {
        fwrite(STDERR, "Run only through the owned disposable CI benchmark fixture with PHP cURL.\n");
        exit(2);
    }
    $summary = bench_run($argv[1]);
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($summary['all_phases_passed'] ? 0 : 1);
}
