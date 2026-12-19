<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 领域 Agent 定义：系统提示词、工具白名单、读写分级上限、默认模型与知识库作用域。
 * key 形如「插件标识.agent 名」，前缀必须等于 owner；permission 是使用该 Agent
 * 发起会话所需的权限码。model 非空时覆盖供应商登记的默认模型名。
 */
final readonly class AiAgentSpec
{
    public const DEFAULT_KEY = 'sandadmin.assistant';
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,62}$/';
    private const MAX_PROMPT_CHARS = 8000;

    /** @var list<string> */
    public array $tools;

    /** @var list<string> */
    public array $knowledgeScopes;

    public string $owner;

    /**
     * @param list<string> $tools 工具白名单；只能引用宿主内置工具或同一 owner 登记的工具
     * @param list<string> $knowledgeScopes 知识库作用域白名单；为空表示该 Agent 不能检索知识库
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $systemPrompt,
        array $tools,
        public string $permission,
        public AiToolTier $maxTier = AiToolTier::Read,
        public ?string $model = null,
        public int $maxOutputTokens = 1024,
        array $knowledgeScopes = [],
        public string $description = '',
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException('Agent 标识必须形如 插件标识.agent名');
        }
        $this->owner = substr($key, 0, (int) strpos($key, '.'));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('Agent 标题不能为空且不能超过 120 字符');
        }
        if (trim($systemPrompt) === '' || mb_strlen($systemPrompt) > self::MAX_PROMPT_CHARS) {
            throw new \InvalidArgumentException('Agent 系统提示词不能为空且不能超过 8000 字符');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $systemPrompt) === 1) {
            throw new \InvalidArgumentException('Agent 系统提示词不能含控制字符');
        }
        if (preg_match('/^[a-z][a-z0-9_]*(?::[a-z][a-z0-9_]*){2}$/', $permission) !== 1) {
            throw new \InvalidArgumentException('Agent 权限码必须是 域:资源:动作 形状');
        }
        if ($maxTier === AiToolTier::HighRisk) {
            throw new \InvalidArgumentException('Agent 不能把高危写工具放进自动调用范围，高危写必须走人工确认');
        }
        if ($model !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/@-]{0,127}$/', $model) !== 1) {
            throw new \InvalidArgumentException('Agent 默认模型名非法');
        }
        if ($maxOutputTokens < 1 || $maxOutputTokens > 8192) {
            throw new \InvalidArgumentException('Agent 输出 Token 上限必须在 1..8192');
        }
        if (mb_strlen($description) > 500) {
            throw new \InvalidArgumentException('Agent 说明不能超过 500 字符');
        }
        $names = [];
        foreach ($tools as $tool) {
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $tool) !== 1) {
                throw new \InvalidArgumentException('Agent 工具白名单含非法工具名');
            }
            $names[] = $tool;
        }
        if (count($names) > 32) {
            throw new \InvalidArgumentException('Agent 工具白名单不能超过 32 个');
        }
        $scopes = [];
        foreach ($knowledgeScopes as $scope) {
            if (!AiKnowledgeQuery::isScope($scope)) {
                throw new \InvalidArgumentException('Agent 知识库作用域非法');
            }
            $scopes[] = $scope;
        }
        $this->tools = array_values(array_unique($names));
        $this->knowledgeScopes = array_values(array_unique($scopes));
    }
}
