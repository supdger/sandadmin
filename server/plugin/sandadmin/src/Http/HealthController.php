<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Closure;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Health\ReadinessReport;
use Sandadmin\Infra\Runtime\ReleaseDrain;
use support\Request;
use support\Response;

/**
 * 常驻进程存活探针（3i HR5-a / M-12）：进程活着就回 200 + 简单 JSON，
 * 不查库、不查 Redis、不鉴权——负载均衡/看门狗只用它判断「能不能接请求」。
 * 就绪语义（DB/迁移版本）不在这里，属 3I-5b 的 /health/ready。
 * 展示文案走 zh_CN 语言包（resource/translations/zh_CN/health.php），
 * 语言包缺失时 trans 回落到键名本身，不会吐中文硬编码。
 */
final class HealthController
{
    /** @var Closure(): string|null */
    private readonly ?Closure $message;

    private readonly ?ReleaseDrain $drain;

    private readonly ?ReadinessChecker $readiness;

    /** @param callable(): string $message 测试注入；空走 zh_CN 语言包 */
    public function __construct(?callable $message = null, ?ReleaseDrain $drain = null, ?ReadinessChecker $readiness = null)
    {
        $this->message = $message === null ? null : Closure::fromCallable($message);
        $this->drain = $drain;
        $this->readiness = $readiness;
    }

    public function live(Request $request): Response
    {
        $message = $this->message !== null ? ($this->message)() : trans('live', [], 'health');

        // 应答只能经存活探针唯一入口拼出：路由权限门禁靠这个调用形态
        // 识别 public 存活探针证据，绕过它拼应答会被门禁判缺证据。
        return LivenessProbe::respond($message);
    }

    /** 数据库、迁移版本和已启用 Redis 的 AND 就绪；未启用 Redis 时显式 disabled，不参与否决。 */
    public function ready(Request $request): Response
    {
        $checker = $this->readiness ?? ReadinessChecker::fromWebman();
        $report = $checker instanceof ReadinessChecker ? $checker->check() : ReadinessReport::unavailable();
        $key = $report->ready() ? 'ready' : 'not_ready';
        $message = $this->message?->__invoke() ?? trans($key, [], 'health');
        if (!is_string($message) || $message === '') {
            $message = $key;
        }

        return ReadinessProbe::respond($report, $message);
    }

    /** 只反映本机发布摘流门；200 不声明 DB、Redis 或迁移版本就绪。 */
    public function release(Request $request): Response
    {
        $draining = ($this->drain ?? ReleaseDrain::fromConfig())->isDraining();
        $key = $draining ? 'release_draining' : 'release_serving';
        $message = $this->message?->__invoke() ?? trans($key, [], 'health');
        if (!is_string($message) || $message === '') {
            $message = $key;
        }

        return ReleaseProbe::respond($draining, $message);
    }
}
