<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandworkflow\app\controller;

use SandWorkflow\Infra\WorkflowRuntime;
use support\Request;
use support\Response;

/** Webman 薄壳：身份与权限由宿主 v1 链收口，这里只做协议转换。 */
final class ApiController
{
    private static bool $autoloadReady = false;

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function listDefinitions(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:create')]
    public function createDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function getDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:update')]
    public function updateDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:delete')]
    public function deleteDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:update')]
    public function enableDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:disable')]
    public function disableDefinition(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function listVersions(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:publish')]
    public function publishVersion(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:read')]
    public function getVersion(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:definition:disable')]
    public function disableVersion(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function listInstances(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:start')]
    public function startInstance(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function getInstance(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:read')]
    public function getTimeline(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:withdraw')]
    public function withdrawInstance(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:instance:terminate')]
    public function terminateInstance(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:read')]
    public function listTasks(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:approve')]
    public function approveTask(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:reject')]
    public function rejectTask(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:return')]
    public function returnTask(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:transfer')]
    public function transferTask(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:addsign')]
    public function addSign(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:copy:read')]
    public function readCopy(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:task:read')]
    public function verifyEvent(Request $request): Response
    {
        return $this->endpoint($request);
    }

    #[\SandWorkflow\Http\Permission('sand_workflow:page:read')]
    public function handle(Request $request): Response
    {
        return $this->endpoint($request);
    }

    private function endpoint(Request $request): Response
    {
        self::loadCore();
        $headers = [];
        foreach ((array) $request->header() as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[$name] = $value;
            }
        }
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
        $result = WorkflowRuntime::api(WorkflowRuntime::connectionFromEnvironment(), (int) (getenv('SAND_WORKFLOW_NODE_ID') ?: 1))
            ->handle($request->method(), (string) $request->path(), is_array($query) ? $query : [], $body, $headers);

        return $this->response($result['status'], $result['body']);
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

    private static function loadCore(): void
    {
        if (self::$autoloadReady) {
            return;
        }
        self::$autoloadReady = true;
        spl_autoload_register(static function (string $class): void {
            $prefix = 'SandWorkflow\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $file = dirname(__DIR__, 2) . '/server/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }
}
