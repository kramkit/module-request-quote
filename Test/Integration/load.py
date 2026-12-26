#!/usr/bin/env python3
"""Benchmark the isolated RequestQuote storefront using loopback GET requests."""

import argparse
import concurrent.futures
import http.client
import json
import math
import statistics
import threading
import time


ROUTES = (
    ("home", "/", "cms-index-index", 0),
    ("category", "/workshop.html", "catalog-category-view", 24),
    ("product", "/workshop-part-bolt-10.html", "catalog-product-view", 1),
    ("search", "/catalogsearch/result/?q=workshop", "catalogsearch-result-index", 24),
)
PRODUCT_MARKER = b'class="item product product-item"'
QUOTE_MARKER = b"Add to Quote List"
MAX_BODY = 16 * 1024 * 1024
TIMEOUT = 30


def validate(body, route, state):
    """Return only fixed error codes; never retain or report response content."""
    name, _, marker, count = route
    if b"</html>" not in body or marker.encode("ascii") not in body:
        return "page_marker"
    if name in ("category", "search") and body.count(PRODUCT_MARKER) != count:
        return "product_count"
    expected = count if state == "enabled" else 0
    if body.count(QUOTE_MARKER) != expected:
        return "quote_count"
    return None


def cache_status(headers):
    """Allow only known cache states into the report."""
    for key in ("X-Magento-Cache-Debug", "X-Cache", "Cache-Status"):
        value = headers.get(key, "").strip().upper()
        if value in ("HIT", "MISS", "BYPASS", "EXPIRED", "STALE", "REVALIDATED"):
            return value
    return "unknown"


class InFlight:
    """Track requests from dispatch through response consumption."""

    def __init__(self):
        self.lock = threading.Lock()
        self.active = 0
        self.peak = 0

    def enter(self):
        with self.lock:
            self.active += 1
            self.peak = max(self.peak, self.active)

    def leave(self):
        with self.lock:
            self.active -= 1


def request(port, route, state, in_flight=None):
    start = time.perf_counter()
    status = None
    headers_ms = None
    body_ms = None
    cache = "unknown"
    error = None
    body = None
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=TIMEOUT)
    if in_flight is not None:
        in_flight.enter()
    try:
        connection.request("GET", route[1], headers={"Accept-Encoding": "identity"})
        response = connection.getresponse()
        headers_ms = round((time.perf_counter() - start) * 1000, 3)
        status = response.status
        cache = cache_status(response.headers)
        if status != 200:
            error = "http_status"
        else:
            body = response.read(MAX_BODY + 1)
            body_ms = round((time.perf_counter() - start) * 1000, 3)
    except (OSError, http.client.HTTPException, ValueError):
        error = "transport"
    finally:
        connection.close()
        if in_flight is not None:
            in_flight.leave()
    if body is not None:
        error = "body_limit" if len(body) > MAX_BODY else validate(body, route, state)
    return {
        "route": route[0],
        "headers_ms": headers_ms,
        "duration_ms": body_ms if body_ms is not None else round((time.perf_counter() - start) * 1000, 3),
        "status": status,
        "cache": cache,
        "error": error,
    }


def percentile(values, fraction):
    """Nearest-rank percentile."""
    return values[max(0, math.ceil(len(values) * fraction) - 1)]


def summarize(records, elapsed):
    durations = sorted(record["duration_ms"] for record in records)
    headers = sorted(r["headers_ms"] for r in records if r["headers_ms"] is not None)
    caches = {}
    errors = {}
    for record in records:
        cache = record["cache"]
        caches[cache] = caches.get(cache, 0) + 1
        if record["error"]:
            error = record["error"]
            errors[error] = errors.get(error, 0) + 1
    return {
        "requests": len(records),
        "elapsed_seconds": round(elapsed, 3),
        "requests_per_second": round(len(records) / elapsed, 3) if elapsed else 0,
        "p95_headers_ms": percentile(headers, 0.95) if headers else None,
        "p50_ms": percentile(durations, 0.50),
        "p95_ms": percentile(durations, 0.95),
        "p99_ms": percentile(durations, 0.99),
        "mean_ms": round(statistics.mean(durations), 3),
        "error_count": sum(errors.values()),
        "errors": errors,
        "cache": caches,
    }


def run_tier(port, state, clients, count):
    """Release the first requests together and measure active request calls."""
    barrier = threading.Barrier(clients, timeout=TIMEOUT)
    in_flight = InFlight()

    def run(index):
        route = ROUTES[index % len(ROUTES)]
        if index < clients:
            try:
                barrier.wait()
            except threading.BrokenBarrierError:
                return {"route": route[0], "headers_ms": None, "duration_ms": 0,
                        "status": None, "cache": "unknown", "error": "start_sync"}
        return request(port, route, state, in_flight)

    start = time.perf_counter()
    futures = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=clients) as pool:
        try:
            for index in range(count):
                futures.append(pool.submit(run, index))
        except RuntimeError:
            # Release waiting workers if the executor cannot start another thread.
            barrier.abort()
        records = [future.result() for future in futures]
    for index in range(len(records), count):
        records.append({"route": ROUTES[index % len(ROUTES)][0], "headers_ms": None,
                        "duration_ms": 0, "status": None, "cache": "unknown",
                        "error": "worker_start"})
    return records, time.perf_counter() - start, in_flight.peak


def bounded_integer(minimum, maximum):
    def parse(value):
        try:
            number = int(value)
        except ValueError as exc:
            raise argparse.ArgumentTypeError("Expected an integer") from exc
        if not minimum <= number <= maximum:
            raise argparse.ArgumentTypeError(f"Expected {minimum} through {maximum}")
        return number
    return parse


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state", choices=("enabled", "disabled"), required=True)
    parser.add_argument("--port", type=bounded_integer(1, 65535), default=18741)
    parser.add_argument("--clients", type=bounded_integer(1, 100), nargs="+", default=[8, 16, 24])
    parser.add_argument("--requests", type=bounded_integer(4, 10000), default=400,
                        help="Requests per tier; must be divisible by four")
    parser.add_argument("--output", required=True, help="Destination JSON file")
    args = parser.parse_args()
    if args.requests % len(ROUTES):
        parser.error("--requests must be divisible by four")
    if len(set(args.clients)) != len(args.clients):
        parser.error("--clients must contain unique tiers")
    if args.requests < max(args.clients):
        parser.error("--requests must be at least the largest client tier")

    warmup = [request(args.port, route, args.state) for _ in range(2) for route in ROUTES]
    report = {"state": args.state, "port": args.port, "warmup": warmup, "tiers": []}
    failed = any(record["error"] for record in warmup)
    if not failed:
        for clients in args.clients:
            records, elapsed, peak = run_tier(args.port, args.state, clients, args.requests)
            summary = summarize(records, elapsed)
            summary["peak_in_flight"] = peak
            summary["concurrency_verified"] = peak == clients
            report["tiers"].append({"clients": clients, "summary": summary, "records": records})
            failed = failed or bool(summary["error_count"]) or not summary["concurrency_verified"]
    with open(args.output, "x", encoding="utf-8") as output:
        json.dump(report, output, indent=2)
        output.write("\n")
    for tier in report["tiers"]:
        print(f'{tier["clients"]} clients: {tier["summary"]["error_count"]} errors, '
              f'{tier["summary"]["requests_per_second"]} requests/s, '
              f'{tier["summary"]["peak_in_flight"]} peak in flight')
    if any(record["error"] for record in warmup):
        print("Warmup failed; benchmark skipped. See the JSON report.")
    return 1 if failed else 0


if __name__ == "__main__":
    raise SystemExit(main())
