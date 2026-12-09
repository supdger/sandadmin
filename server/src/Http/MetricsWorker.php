<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\Health\DatabaseMetrics;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

/** 独立回环监听器上的 /metrics；不进公开路由表，部署网络 ACL 在外层继续限制采集来源。 */
final class MetricsWorker
{
    public function onMessage(TcpConnection $connection, mixed $request): void
    {
        if (!$request instanceof Request) {
            $connection->close((string) new Response(400));
            return;
        }
        if ($request->path() !== '/metrics' || strtoupper($request->method()) !== 'GET') {
            $connection->send((string) new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'not found'));
            return;
        }
        $connection->send((string) new Response(
            200,
            ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8', 'Cache-Control' => 'no-store'],
            DatabaseMetrics::shared()->render(),
        ));
    }
}
