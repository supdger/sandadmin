#!/usr/bin/env python3
# Copyright (c) 2026 青岛沙盒创意网络科技有限公司
# SPDX-License-Identifier: MIT

"""严格请求计数压测器：每个并发协程等待响应后再发下一笔，输出精确 5xx/异常/分位。"""

import asyncio
import json
import random
import sys
import time
import aiohttp


def percentile(values, percent):
    if not values:
        return 0
    ordered = sorted(values)
    index = min(len(ordered) - 1, max(0, int(len(ordered) * percent / 100 + 0.999999) - 1))
    return ordered[index]


def request_url(url, mixed):
    if not mixed:
        return url
    choice = random.randint(1, 3)
    if choice == 1:
        return url + "/api/dev/real-bench/cache-read?item_id=" + str(random.randint(1, 5000))
    if choice == 2:
        return url + "/api/dev/real-bench/authz"
    return url + "/api/dev/real-bench/org-items?org_id=" + str(random.randint(1, 12)) + "&page=" + str(random.randint(1, 10)) + "&page_size=20"


async def worker(session, url, mixed, method, body, deadline, results):
    while time.monotonic() < deadline:
        start = time.monotonic()
        try:
            async with session.request(method, request_url(url, mixed), data=body, timeout=aiohttp.ClientTimeout(total=5)) as response:
                await response.read()
                elapsed = time.monotonic() - start
                results.append(("status", response.status, elapsed))
        except Exception as error:
            elapsed = time.monotonic() - start
            results.append(("error", type(error).__name__, elapsed))


async def main():
    if len(sys.argv) < 4:
        print("usage: strict_load.py URL SECONDS CONCURRENCY", file=sys.stderr)
        return 2
    url = sys.argv[1]
    seconds = float(sys.argv[2])
    concurrency = int(sys.argv[3])
    mixed = len(sys.argv) > 4 and sys.argv[4] == "mixed"
    method = sys.argv[5] if len(sys.argv) > 5 else "GET"
    body = sys.argv[6] if len(sys.argv) > 6 else None
    if body == "":
        body = None
    cookie = sys.argv[7] if len(sys.argv) > 7 else None
    deadline = time.monotonic() + seconds
    results = []
    connector = aiohttp.TCPConnector(limit=concurrency, force_close=False)
    headers = {"Cookie": "sandadmin_session=real-bench-session-token"} if mixed else {}
    if cookie:
        headers["Cookie"] = cookie
    async with aiohttp.ClientSession(connector=connector, headers=headers) as session:
        # aiohttp 3.14 默认重试幂等请求；严格计数必须记录连接层原始失败。
        session._retry_connection = False
        await asyncio.gather(*(worker(session, url, mixed, method, body, deadline, results) for _ in range(concurrency)))
    statuses = {}
    errors = 0
    latencies = []
    error_types = {}
    for kind, status, elapsed in results:
        latencies.append(elapsed)
        if kind == "status":
            statuses[str(status)] = statuses.get(str(status), 0) + 1
        else:
            errors += 1
            error_types[str(status)] = error_types.get(str(status), 0) + 1
    total = len(results)
    status5xx = sum(count for status, count in statuses.items() if status.startswith("5"))
    output = {
        "requests": total,
        "seconds": seconds,
        "concurrency": concurrency,
        "statuses": statuses,
        "status_5xx": status5xx,
        "client_errors": errors,
        "error_types": error_types,
        "lost_requests": errors,
        "latency_ms": {
            "p50": round(percentile(latencies, 50) * 1000, 3),
            "p95": round(percentile(latencies, 95) * 1000, 3),
            "p99": round(percentile(latencies, 99) * 1000, 3),
            "p999": round(percentile(latencies, 99.9) * 1000, 3),
        },
        "qps": round(total / seconds, 2) if seconds else 0,
    }
    print(json.dumps(output, ensure_ascii=False, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(asyncio.run(main()))
