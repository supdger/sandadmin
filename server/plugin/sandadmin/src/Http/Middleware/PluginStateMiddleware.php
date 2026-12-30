<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;
use Webman\Route\Route;

/**
 * 插件自带路由（无契约的旧机制、插件默认路由）的执行资格闸：处理器代码落在插件目录里，
 * 就按账本当前状态放行或拒绝，停用后无需重启。契约插件走 BizKernel 内的同一判定，不在这里重复。
 */
final class PluginStateMiddleware implements MiddlewareInterface
{
    private readonly string $pluginRoot;

    /** @var array<class-string, ?string> */
    private array $owners = [];

    public function __construct(private readonly ?PluginRegistry $registry = null, ?string $pluginRoot = null)
    {
        $root = $pluginRoot ?? base_path() . '/plugin';
        $this->pluginRoot = (realpath($root) ?: $root) . '/';
    }

    public function process(Request $request, callable $handler): Response
    {
        $app = $this->pluginOf($request);
        if ($app !== null && !$this->registry()->isExecutable($app)) {
            return (new SecurityHeadersMiddleware())->process($request, static function (Request $denied): Response {
                $requestId = (new RequestContextStore())->ensure($denied)->requestId;
                $outcome = ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_DISABLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DISABLED), [], $requestId);

                return new Response(
                    $outcome['status'],
                    ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => $requestId],
                    (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                );
            });
        }
        $response = $handler($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('plugin state middleware downstream must return a Response');
        }

        return $response;
    }

    private function registry(): PluginRegistry
    {
        if ($this->registry !== null) {
            return $this->registry;
        }
        $connections = ConnectionRegistry::fromWebman()
            ?? throw new ConnectionAccessException('plugin route lacks the host connection registry');

        return new DbalPluginRegistry($connections->host());
    }

    private function pluginOf(Request $request): ?string
    {
        // webman 的属性文档漏标 null：未匹配路由或手工构造的请求确实尚未赋值
        $matched = get_object_vars($request);
        $named = $matched['plugin'] ?? null;
        if (is_string($named) && $named !== '') {
            return $named === 'sandadmin' ? null : $named;
        }
        $route = $matched['route'] ?? null;
        $callback = $route instanceof Route ? $route->getCallback() : null;
        if ($callback instanceof \Closure) {
            return $this->ownerOf((new \ReflectionFunction($callback))->getFileName());
        }
        $class = $matched['controller'] ?? null;
        if (!is_string($class) || !class_exists($class)) {
            return null;
        }

        return $this->owners[$class] ??= $this->ownerOf((new \ReflectionClass($class))->getFileName());
    }

    private function ownerOf(string|false $file): ?string
    {
        if ($file === false || !str_starts_with($file, $this->pluginRoot)) {
            return null;
        }
        $app = explode('/', substr($file, strlen($this->pluginRoot)), 2)[0];

        return $app === 'sandadmin' ? null : $app;
    }
}
