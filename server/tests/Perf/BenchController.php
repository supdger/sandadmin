<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Application\Error\ErrorResponder;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\JsonSuccessResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgInput;
use support\Container;
use support\Request;
use Webman\Http\Response;

/** 无库压测端点：固定响应与真实编码/校验路径，只在测试装配中注册。 */
final class BenchController
{
    public function empty(Request $request): Response
    {
        return response('ok');
    }

    public function json(Request $request): Response
    {
        return (new JsonSuccessResponse())->fromPayload([
            'name' => '沙盒压测',
            'path' => '/api/dev/bench/json',
            'enabled' => true,
            'score' => 12.5,
            'empty' => null,
            'items' => [
                ['id' => 1, 'label' => 'alpha'],
                ['id' => 2, 'label' => 'beta'],
            ],
        ], $this->requestId());
    }

    public function auth(Request $request): Response
    {
        return response('ok');
    }

    public function validate(Request $request): Response
    {
        $decoded = self::stringKeyArray(json_decode($request->rawBody(), true, 512, JSON_THROW_ON_ERROR));
        try {
            $payload = [
                'name' => OrgInput::requiredText($decoded, 'name'),
                'note' => OrgInput::optionalText($decoded, 'note'),
                'user_id' => OrgInput::requiredId($decoded, 'user_id'),
                'ids' => OrgInput::idList($decoded, 'ids', true),
                'status' => OrgInput::status($decoded),
                'sort' => OrgInput::sort($decoded),
            ];
        } catch (OrgException $error) {
            // webman 在控制器外层先转成异常响应，路由级 ErrorMiddleware 捕不到；
            // 夹具在控制器边界显式映射，测量的是校验失败加契约错误壳的成本。
            $body = (new ErrorResponder(new BenchErrorLogger()))->respond(new BenchValidationException($error), $this->requestId());

            return (new JsonErrorResponse())->fromBody($body);
        }

        return (new JsonSuccessResponse())->fromPayload($payload, $this->requestId());
    }

    public function showItem(Request $request, string $item_id): Response
    {
        return (new JsonSuccessResponse())->fromPayload([
            'item_id' => OrgInput::pathId($item_id, 'item_id'),
        ], $this->requestId());
    }

    /** 高频写：固定长度 JSON 记录经 flock 覆盖写入本地运行目录，测真实写路径但不制造增长型垃圾。 */
    public function writeState(Request $request): Response
    {
        $dir = runtime_path() . '/bench';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('压测写目录不可创建');
        }
        $file = $dir . '/write-state.json';
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('压测写文件不可打开');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('压测写文件加锁失败');
            }
            $raw = stream_get_contents($handle);
            $row = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $count = is_array($row) && is_int($row['count'] ?? null) ? $row['count'] + 1 : 1;
            rewind($handle);
            ftruncate($handle, 0);
            $payload = json_encode(['count' => $count], JSON_THROW_ON_ERROR);
            if (fwrite($handle, $payload) !== strlen($payload)) {
                throw new \RuntimeException('压测写文件写入不完整');
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return (new JsonSuccessResponse())->fromPayload(['count' => $count], $this->requestId());
    }

    /** 并发读缓存：读 web worker 容器内同一进程级 BenchCache 实例。 */
    public function cacheRead(Request $request): Response
    {
        $cache = null;
        if (class_exists(Container::class)) {
            try {
                $candidate = Container::get(BenchCache::class);
                $cache = $candidate instanceof BenchCache ? $candidate : null;
            } catch (\Throwable) {
                $cache = null;
            }
        }
        $cache ??= new BenchCache();
        $value = $cache->get('bench-read');
        if ($value === null) {
            throw new \RuntimeException('压测缓存未命中');
        }

        return (new JsonSuccessResponse())->fromPayload(['value' => $value, 'hit' => true], $this->requestId());
    }

    private function requestId(): string
    {
        $context = (new RequestContextStore())->get();

        return $context instanceof RequestContext ? $context->requestId : 'bench-request';
    }

    /** @return array<string, mixed> */
    private static function stringKeyArray(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
