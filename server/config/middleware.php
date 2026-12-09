<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\Middleware\CorsMiddleware;
use Sandadmin\Http\Middleware\CsrfMiddleware;
use Sandadmin\Http\Middleware\ObservabilityMiddleware;
use Sandadmin\Http\Middleware\OrgContextMiddleware;
use Sandadmin\Http\Middleware\RateLimitMiddleware;
use Sandadmin\Http\Middleware\RequestContextMiddleware;
use Sandadmin\Http\Middleware\RuntimeGuardMiddleware;
use Sandadmin\Http\Middleware\SecurityHeadersMiddleware;

// '' 键 = 宿主全局：列表顺序即执行顺序（先列者最外层）。
// RuntimeGuard 最外：请求收尾的上下文残留断言与回收计数要包住一切短路响应；
// Observability 紧随其外包住全链路指标；SecurityHeaders 仍在其内，保证 403/204 也带安全头；RequestContext 紧随其后，
// 保证其下游（含限流/CSRF 短路拒绝）都有 request_id；
// Auth 紧随其后：先按契约元数据建立可信认证主体；OrgContext 再在已认证身份上
// 绑定组织并校验成员资格，公开路由由统一路由元数据跳过这两条链；
// RateLimit 在 Cors/CSRF 前计数公开认证端点，OPTIONS 预检在其内直接放行；
// Cors 在 Csrf 之前，OPTIONS 预检独立应答、不进入 CSRF 校验。
return [
    '' => [
        RuntimeGuardMiddleware::class,
        ObservabilityMiddleware::class,
        SecurityHeadersMiddleware::class,
        RequestContextMiddleware::class,
        AuthMiddleware::class,
        OrgContextMiddleware::class,
        RateLimitMiddleware::class,
        CorsMiddleware::class,
        CsrfMiddleware::class,
    ],
];
