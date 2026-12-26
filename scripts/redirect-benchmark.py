#!/usr/bin/env python3
"""Bounded synthetic-only HTTP redirect benchmark; invoked by owned CI fixture."""
import concurrent.futures
import http.client
import json
import math
import os
import re
import sys
import time
from collections import Counter

HOST = "127.0.0.1"
PORT = 18280
DESTINATION = "https://benchmark-target.example.invalid/synthetic"
WARMUP = 10
SAMPLES = 100
CONCURRENCIES = (1, 4)
TIMEOUT = 2
PHASE_SECONDS = 30


def fixture_alias(alias):
    return bool(re.fullmatch(r"bench-[0-9a-f]{32}", alias))


def probe(alias):
    """A new TCP connection per GET; read headers, never follow or fetch Location."""
    if not fixture_alias(alias):
        raise ValueError("Invalid synthetic alias")
    start = time.perf_counter()
    connection = http.client.HTTPConnection(HOST, PORT, timeout=TIMEOUT)
    try:
        connection.request("GET", "/" + alias, headers={"Connection": "close"})
        response = connection.getresponse()
        locations = [v for k, v in response.getheaders() if k.lower() == "location"]
        elapsed = max(0.0, (time.perf_counter() - start) * 1000)
        if response.status != 302:
            return ("wrong_status", elapsed)
        if locations != [DESTINATION]:
            return ("wrong_location", elapsed)
        return ("ok", elapsed)
    except (OSError, http.client.HTTPException):
        return ("transport_error", max(0.0, (time.perf_counter() - start) * 1000))
    finally:
        connection.close()


def summarize(results, elapsed, concurrency):
    latencies = sorted(value for status, value in results if status == "ok")
    counts = Counter(status for status, _ in results)

    def percentile(p):
        return round(latencies[math.ceil(p * len(latencies)) - 1], 3) if latencies else None

    return {
        "concurrency": concurrency,
        "scheduled": len(results),
        "attempted": len(results) - counts["deadline_skipped"],
        "successful": counts["ok"],
        "errors": len(results) - counts["ok"],
        "failures": {status: count for status, count in sorted(counts.items()) if status != "ok"},
        "wall_seconds": round(elapsed, 6),
        "successful_requests_per_second": round(counts["ok"] / elapsed, 3) if elapsed > 0 else None,
        "latency_ms_success_only": {"p50": percentile(.50), "p95": percentile(.95), "p99": percentile(.99)},
    }


def phase(alias, samples, concurrency):
    if samples not in (WARMUP, SAMPLES) or concurrency not in CONCURRENCIES:
        raise ValueError("Phase outside fixed fixture bounds")
    start = time.perf_counter()
    deadline = start + PHASE_SECONDS

    def one(_):
        if time.perf_counter() >= deadline:
            return ("deadline_skipped", None)
        return probe(alias)

    with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as workers:
        results = list(workers.map(one, range(samples)))
    return summarize(results, time.perf_counter() - start, concurrency)


def run(alias):
    # A failed warmup must not trigger successive load phases.
    warmup = phase(alias, WARMUP, 1)
    phases = []
    if warmup["errors"] == 0:
        for concurrency in CONCURRENCIES:
            measured = phase(alias, SAMPLES, concurrency)
            phases.append(measured)
            if measured["errors"]:
                break
    return {
        "warmup": warmup,
        "measured": phases,
        "all_phases_passed": warmup["errors"] == 0 and len(phases) == len(CONCURRENCIES)
        and all(entry["errors"] == 0 for entry in phases),
    }


if __name__ == "__main__":
    if (os.environ.get("GITHUB_ACTIONS") != "true"
            or os.environ.get("PHURL_DISPOSABLE_CI_FIXTURE") != "1"
            or os.environ.get("PHURL_BENCHMARK_FIXTURE") != "1"
            or len(sys.argv) != 2 or not fixture_alias(sys.argv[1])):
        raise SystemExit("Run only through the owned disposable CI benchmark fixture.")
    result = run(sys.argv[1])
    print(json.dumps(result, indent=2, allow_nan=False))
    sys.exit(0 if result["all_phases_passed"] else 1)
