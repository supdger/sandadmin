<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Contract\AssemblyRuntime;

use Sandadmin\Infra\Health\ReadinessReport;
use support\Response;

/**
 * 就绪探针唯一应答入口：不接收 Request，无请求派生分支；固定 JSON 形状，
 * 200 ready / 503 not_ready。路由权限门禁只认 ReadinessProbe::respond(
 * 真实静态调用形态作为 public 窄探针证据。
 */
final class ReadinessProbe
{
    public static function respond(ReadinessReport $report, string $message): Response
    {
        $ready = $report->ready();
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];
        if (!$ready) {
            $headers['Retry-After'] = '1';
        }

        $releaseId = AssemblyRuntime::current()?->releaseId();
        if (is_string($releaseId) && $releaseId !== '') {
            $headers['X-Assembly-Release'] = $releaseId;
        }
        $payload = [
            'status' => $ready ? 'ready' : 'not_ready',
            'message' => $message,
            'checks' => $report->checks(),
        ];
        if (is_string($releaseId) && $releaseId !== '') {
            $payload['release_id'] = $releaseId;
        }

        return new Response(
            $ready ? 200 : 503,
            $headers,
            json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ),
        );
    }
}
