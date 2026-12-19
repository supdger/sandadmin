<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandworkflow\app\controller;

use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Db\Connection\ConnectionOwnerType;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use SandWorkflow\Http\TrustedIdentityHeaders;
use SandWorkflow\Infra\WorkflowRuntime;
use support\Response;
use Webman\Http\Request;

/** Webman 薄壳：身份与权限由宿主 v1 链收口，这里只做协议转换。 */
final class ApiController
{
    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function listDefinitions(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:create')]
    public function createDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:create', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function getDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:update')]
    public function updateDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:update', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:delete')]
    public function deleteDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:delete', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:update')]
    public function enableDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:update', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:disable')]
    public function disableDefinition(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:disable', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function listVersions(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:publish')]
    public function publishVersion(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:publish', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function getVersion(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:disable')]
    public function disableVersion(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:definition:disable', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function listInstances(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:start')]
    public function startInstance(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:start', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function getInstance(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function getTimeline(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:withdraw')]
    public function withdrawInstance(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:withdraw', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:terminate')]
    public function terminateInstance(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:instance:terminate', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:read')]
    public function listTasks(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:approve')]
    public function approveTask(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:approve', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:reject')]
    public function rejectTask(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:reject', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:return')]
    public function returnTask(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:return', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:transfer')]
    public function transferTask(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:transfer', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:addsign')]
    public function addSign(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:addsign', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:copy:read')]
    public function readCopy(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:copy:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:read')]
    public function verifyEvent(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:task:read', $identity, $registry);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:page:read')]
    public function handle(Request $request, ?PluginConnectionIdentity $identity = null, ?ConnectionRegistry $registry = null, mixed ...$routeParams): Response
    {
        return $this->endpoint($request, 'sand_workflow:page:read', $identity, $registry);
    }

    private function endpoint(Request $request, string $permission, ?PluginConnectionIdentity $identity, ?ConnectionRegistry $registry): Response
    {
        $headers = [];
        foreach ((array) $request->header() as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[$name] = $value;
            }
        }
        $actor = null;
        try {
            $kernel = BizKernel::fromWebman();
            $actor = $kernel?->principal->resolve($request);
        } catch (\Throwable) {
            $actor = null;
        }
        if ($actor === null || !$actor->can($permission)) {
            return $this->response(403, [
                'code' => 'SAND_WORKFLOW_FORBIDDEN',
                'message' => '缺少可信身份上下文或没有该操作权限',
                'fields' => new \stdClass(),
                'request_id' => $this->requestId($headers),
            ]);
        }
        // 身份只认宿主会话解析结果；客户端自报的 X-Org-Id/X-Actor-Id 一律删净后重写。
        $headers = TrustedIdentityHeaders::overwrite($headers, SingleOrgContext::DEFAULT_ORG_ID, $actor->userId);
        $raw = $request->rawBody();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return $this->response(400, [
                    'code' => 'SAND_WORKFLOW_VALIDATION_FAILED',
                    'message' => '请求正文必须是 JSON 对象',
                    'fields' => new \stdClass(),
                    'request_id' => $this->requestId($headers),
                ]);
            }
            $body = $decoded;
        }
        $query = $request->get();
        $usesNamedConnection = $this->hasNamedConnection($identity, $registry);
        $connection = $usesNamedConnection && $identity instanceof PluginConnectionIdentity && $registry instanceof ConnectionRegistry
            ? $registry->forPlugin($identity, 'sand_workflow')
            : WorkflowRuntime::connectionFromEnvironment();
        try {
            $result = WorkflowRuntime::api($connection, (int) (getenv('SAND_WORKFLOW_NODE_ID') ?: 1))
                ->handle($request->method(), (string) $request->path(), is_array($query) ? $query : [], $body, $headers);
        } finally {
            if (!$usesNamedConnection) {
                $connection->close();
            }
        }

        return $this->response($result['status'], $result['body']);
    }

    /** 宿主登记了插件命名连接就走受管连接；当前宿主尚未自动装配插件连接时，才回落到显式环境配置。 */
    private function hasNamedConnection(?PluginConnectionIdentity $identity, ?ConnectionRegistry $registry): bool
    {
        if (!$identity instanceof PluginConnectionIdentity || !$registry instanceof ConnectionRegistry) {
            return false;
        }
        foreach ($registry->definitions() as $definition) {
            if ($definition->ownerType === ConnectionOwnerType::Plugin
                && $definition->ownerPlugin === $identity->code()
                && $definition->name === 'sand_workflow'
                && $definition->usage === ConnectionUsage::RuntimeWrite) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $body */
    private function response(int $status, array $body): Response
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], is_string($json) ? $json : '{}');
    }

    /** @param array<string, string> $headers */
    private function requestId(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'X-Request-Id') === 0 && $value !== '') {
                return $value;
            }
        }

        return 'wf-' . bin2hex(random_bytes(12));
    }
}
