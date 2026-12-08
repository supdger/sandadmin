<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Infra\Health\DatabaseMetrics;
use support\Request;
use support\Response;

/** 内部指标输出：只读本进程有界快照，鉴权与来源限制由独立监听器和部署网络 ACL 承担。 */
final readonly class MetricsController
{
    public function __construct(
        private ?DatabaseMetrics $metrics = null,
    ) {
    }

    public function index(Request $request): Response
    {
        unset($request);
        $metrics = $this->metrics ?? DatabaseMetrics::shared();

        return new Response(200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8'], $metrics->render());
    }
}
