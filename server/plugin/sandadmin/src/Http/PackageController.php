<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Module\Package\PackageWriteProof;
use support\Request;
use support\Response;
use Throwable;
use Webman\Http\UploadFile;

/** 插件安装、升级、卸载和系统升级。生产环境在 PackageGate 里直接拒绝。 */
final class PackageController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function install(Request $request, string $plugin_code): Response
    {
        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->install($plugin_code, $actor, $requestId));
    }

    public function upgrade(Request $request, string $plugin_code): Response
    {
        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->upgrade($plugin_code, $actor, $requestId));
    }

    public function uninstall(Request $request, string $plugin_code): Response
    {
        $body = $this->body($request);
        $purge = ($body['purge_data'] ?? null) === true;
        $clientKey = $request->header('Idempotency-Key');
        $sudoToken = $request->header('X-Sudo-Token');
        $proof = new PackageWriteProof(
            is_string($clientKey) ? trim($clientKey) : '',
            ClientIpResolver::clientIp($request),
            SudoScope::hashPayload($body),
            is_string($sudoToken) && trim($sudoToken) !== '' ? trim($sudoToken) : null,
        );

        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->uninstall($plugin_code, $purge, $actor, $requestId, $proof));
    }

    public function upgradeAll(Request $request): Response
    {
        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->upgradeAll($actor, $requestId));
    }

    public function upload(Request $request): Response
    {
        $upload = $request->file('package');
        if (!$upload instanceof UploadFile || !$upload->isValid()) {
            return $this->failEarly($request, 422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, '这个文件不是能用的安装包，请检查后再试');
        }
        $name = $upload->getUploadName();
        $bytes = file_get_contents($upload->getPathname());
        if (!is_string($bytes)) {
            return $this->failEarly($request, 422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, '这个文件不是能用的安装包，请检查后再试');
        }
        $fileName = is_string($name) && $name !== '' ? $name : 'package';

        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->upload($fileName, $bytes, $actor, $requestId));
    }

    public function show(Request $request, string $plugin_code): Response
    {
        return $this->read($request, fn (PackageOps $ops, string $requestId): array => $ops->showPlugin($plugin_code, $requestId));
    }

    public function startUpdate(Request $request): Response
    {
        return $this->run($request, fn (PackageOps $ops, \Sandadmin\Module\Org\OrgActor $actor, string $requestId): array => $ops->startUpdate($actor, $requestId));
    }

    /**
     * @param callable(PackageOps, \Sandadmin\Module\Org\OrgActor, string): array{status: int, body: array<string, mixed>} $work
     */
    private function run(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return $this->send($work(new PackageOps($kernel->connection), $actor, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('PackageController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /**
     * @param callable(PackageOps, string): array{status: int, body: array<string, mixed>} $work
     */
    private function read(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            if ($kernel->principal->resolve($request) === null) {
                throw OrgException::unauthenticated();
            }

            return $this->send($work(new PackageOps($kernel->connection), $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('PackageController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $this->stringKeys($posted);
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->stringKeys($decoded) : [];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function failEarly(Request $request, int $status, string $code, string $message): Response
    {
        return $this->send(ApiOutcome::fail($status, $code, $message, [], $this->contexts->ensure($request)->requestId));
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
