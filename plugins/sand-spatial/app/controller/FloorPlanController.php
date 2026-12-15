<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandspatial\app\controller;

use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Module\Org\OrgActor;
use SandSpatial\Floorplan\Exception\FloorPlanException;
use SandSpatial\Floorplan\Http\FloorPlanApi;
use SandSpatial\Floorplan\Infra\FloorPlanRuntime;
use support\Request;
use support\Response;

/** Webman 薄壳：身份、权限与宿主内核连接在这里收口，业务在 floorplan 子模块。 */
final class FloorPlanController
{
    public const READ_PERMISSION = 'sand_spatial:floor_plan:read';
    public const WRITE_PERMISSION = 'sand_spatial:floor_plan:update';

    #[\SandSpatial\Floorplan\Http\Permission('sand_spatial:floor_plan:read')]
    public function show(Request $request, string $floorNodeId): Response
    {
        return $this->run($request, self::READ_PERMISSION, static fn (FloorPlanApi $api, OrgActor $_actor): array => $api->getPlan($floorNodeId));
    }

    #[\SandSpatial\Floorplan\Http\Permission('sand_spatial:floor_plan:update')]
    public function save(Request $request, string $floorNodeId): Response
    {
        return $this->run($request, self::WRITE_PERMISSION, fn (FloorPlanApi $api, OrgActor $actor): array => $api->savePlan($floorNodeId, $this->body($request), (string) $actor->userId));
    }

    #[\SandSpatial\Floorplan\Http\Permission('sand_spatial:floor_plan:read')]
    public function revisions(Request $request, string $floorNodeId): Response
    {
        return $this->run($request, self::READ_PERMISSION, static fn (FloorPlanApi $api, OrgActor $_actor): array => ['items' => $api->listRevisions($floorNodeId)]);
    }

    #[\SandSpatial\Floorplan\Http\Permission('sand_spatial:floor_plan:update')]
    public function restore(Request $request, string $floorNodeId, string $revisionId): Response
    {
        return $this->run($request, self::WRITE_PERMISSION, fn (FloorPlanApi $api, OrgActor $actor): array => $api->restoreRevision($floorNodeId, $revisionId, $this->body($request), (string) $actor->userId));
    }

    /** @param callable(FloorPlanApi, OrgActor): array<string, mixed> $work */
    private function run(Request $request, string $permission, callable $work): Response
    {
        $requestId = (new RequestContextStore())->ensure($request)->requestId;
        try {
            if (!$this->csrfPasses($request)) {
                return $this->failure(403, 'CSRF_REJECTED', '请求缺少安全校验头或来源不一致', [], $requestId);
            }
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->failure(500, 'INTERNAL_ERROR', '系统出了点问题，请稍后再试', [], $requestId);
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                return $this->failure(401, 'UNAUTHENTICATED', '请先登录', [], $requestId);
            }
            if (!$actor->can($permission)) {
                return $this->failure(403, 'FORBIDDEN', '没有权限执行这个操作', [], $requestId);
            }
            $data = $work(FloorPlanRuntime::api($kernel->connection), $actor);

            return $this->success($data, $requestId);
        } catch (FloorPlanException $error) {
            return $this->failure($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
        } catch (\Throwable $error) {
            error_log('FloorPlanController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->failure(500, 'INTERNAL_ERROR', '系统出了点问题，请稍后再试', [], $requestId);
        }
    }

    private function csrfPasses(Request $request): bool
    {
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        $config = CsrfConfig::fromConfig();
        $marker = $request->header($config->requiredHeaderName);
        if (!is_string($marker) || $marker === '') {
            return false;
        }
        if ($config->requiredHeaderValue !== null && $marker !== $config->requiredHeaderValue) {
            return false;
        }
        if ($config->siteOrigin === null) {
            return true;
        }
        $origin = $request->header('origin');
        if (is_string($origin) && $origin !== '') {
            return CsrfConfig::parseStrictOrigin($origin) === $config->siteOrigin;
        }
        $referer = $request->header('referer');

        return is_string($referer) && CsrfConfig::parseOrigin($referer) === $config->siteOrigin;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $raw = $request->rawBody();
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private function success(array $data, string $requestId): Response
    {
        return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
            'code' => 'OK',
            'message' => '操作成功',
            'data' => $data,
            'request_id' => $requestId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string, list<string>> $fields */
    private function failure(int $status, string $code, string $message, array $fields, string $requestId): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
            'code' => $code,
            'message' => $message,
            'fields' => $fields === [] ? new \stdClass() : $fields,
            'request_id' => $requestId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
