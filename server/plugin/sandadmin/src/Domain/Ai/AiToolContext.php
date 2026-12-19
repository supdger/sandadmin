<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 工具执行时的组织与操作人上下文；只由调用链传入，不从请求参数或全局状态读取。
 * agentKey 与 knowledgeScopes 来自服务端解析出的 Agent 定义，模型不能改写，
 * 知识库类工具只能在 knowledgeScopes 列出的业务作用域内检索。
 */
final readonly class AiToolContext
{
    /** @var list<string> */
    public array $knowledgeScopes;

    /** @param list<string> $knowledgeScopes */
    public function __construct(
        public int $orgId,
        public int $actorId,
        public string $requestId,
        public string $agentKey = '',
        array $knowledgeScopes = [],
    ) {
        if ($orgId < 1 || $actorId < 1) {
            throw new \InvalidArgumentException('工具上下文组织号与操作人号必须是正整数');
        }
        if ($requestId === '' || strpbrk($requestId, "\r\n") !== false) {
            throw new \InvalidArgumentException('工具上下文 request_id 非法');
        }
        $scopes = [];
        foreach ($knowledgeScopes as $scope) {
            if (!AiKnowledgeQuery::isScope($scope)) {
                throw new \InvalidArgumentException('工具上下文知识库作用域非法');
            }
            $scopes[] = $scope;
        }
        $this->knowledgeScopes = array_values(array_unique($scopes));
    }
}
