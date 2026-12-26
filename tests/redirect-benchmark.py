#!/usr/bin/env python3
"""Deterministic no-network tests of benchmark measurement and client boundary."""
import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("redirect_benchmark", Path(__file__).resolve().parents[1] / "scripts/redirect-benchmark.py")
benchmark = importlib.util.module_from_spec(spec)
spec.loader.exec_module(benchmark)
ALIAS = "bench-" + "a" * 32


class BenchmarkTests(unittest.TestCase):
    def test_no_external_request_or_redirect_follow(self):
        with patch.object(benchmark.http.client, "HTTPConnection") as ctor:
            conn = ctor.return_value
            response = conn.getresponse.return_value
            response.status = 302
            response.getheaders.return_value = [("Location", benchmark.DESTINATION)]
            self.assertEqual(benchmark.probe(ALIAS)[0], "ok")
            ctor.assert_called_once_with("127.0.0.1", 18280, timeout=2)
            conn.request.assert_called_once_with("GET", "/" + ALIAS, headers={"Connection": "close"})
            conn.close.assert_called_once()
            response.read.assert_not_called()

    def test_failures(self):
        with patch.object(benchmark.http.client, "HTTPConnection") as ctor:
            response = ctor.return_value.getresponse.return_value
            response.status = 200
            response.getheaders.return_value = [("Location", benchmark.DESTINATION)]
            self.assertEqual(benchmark.probe(ALIAS)[0], "wrong_status")
            response.status = 302
            response.getheaders.return_value = [("Location", "https://other.invalid/")]
            self.assertEqual(benchmark.probe(ALIAS)[0], "wrong_location")
            response.getheaders.return_value = [("Location", benchmark.DESTINATION)] * 2
            self.assertEqual(benchmark.probe(ALIAS)[0], "wrong_location")
            ctor.return_value.getresponse.side_effect = TimeoutError()
            self.assertEqual(benchmark.probe(ALIAS)[0], "transport_error")
        with self.assertRaises(ValueError):
            benchmark.probe("https://public.example")

    def test_percentiles_and_errors(self):
        summary = benchmark.summarize(
            [("ok", float(i)) for i in range(1, 101)]
            + [("wrong_status", 9999), ("deadline_skipped", None)], 2, 4)
        self.assertEqual(summary["latency_ms_success_only"], {"p50": 50, "p95": 95, "p99": 99})
        self.assertEqual(summary["successful_requests_per_second"], 50)
        self.assertEqual((summary["attempted"], summary["errors"]), (101, 2))
        self.assertEqual(benchmark.summarize([("transport_error", 5)], 1, 1)["latency_ms_success_only"]["p99"], None)

    def test_bounds_and_abort_after_failed_warmup(self):
        with self.assertRaises(ValueError):
            benchmark.phase(ALIAS, 1000000, 4)
        with self.assertRaises(ValueError):
            benchmark.phase(ALIAS, 100, 1000)
        with patch.object(benchmark, "phase", return_value={"errors": 1}) as run_phase:
            self.assertFalse(benchmark.run(ALIAS)["all_phases_passed"])
            run_phase.assert_called_once_with(ALIAS, benchmark.WARMUP, 1)

    def test_measured_phase_stops_after_first_failure(self):
        with patch.object(benchmark, "phase", side_effect=[{"errors": 0}, {"errors": 1}]) as run_phase:
            self.assertFalse(benchmark.run(ALIAS)["all_phases_passed"])
            self.assertEqual(run_phase.call_count, 2)


if __name__ == "__main__":
    unittest.main()
