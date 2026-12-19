<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * AI 工具白名单条目；orgIds 为 null 表示所有组织可用，否则只允许列内组织。
 * owner 是登记方插件标识（宿主内置为 sandadmin）；redactFields 是该工具额外要脱敏的
 * 入参/出参字段名，在通用密钥词表之外生效，审计摘要与回显都先脱敏再计算。
 */
final readonly class AiToolSpec
{
    public const HOST_OWNER = 'sandadmin';

    /** @var list<int>|null */
    public ?array $orgIds;

    public string $description;

    /** @var list<string> */
    public array $redactFields;

    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed>|null $outputSchema
     * @param list<int>|null $orgIds
     * @param list<string> $redactFields
     */
    public function __construct(
        public string $name,
        public string $title,
        public AiToolTier $tier,
        public string $permission,
        public array $inputSchema,
        public ?array $outputSchema,
        public AiToolHandler $handler,
        ?array $orgIds = null,
        public string $owner = self::HOST_OWNER,
        string $description = '',
        array $redactFields = [],
    ) {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name)) {
            throw new \InvalidArgumentException('工具名必须是小写蛇形或连字符标识且不超过 64 字符');
        }
        if ($title === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('工具标题不能为空且不能超过 120 字符');
        }
        if (!preg_match('/^[a-z][a-z0-9_]*(?::[a-z][a-z0-9_]*){2}$/', $permission)) {
            throw new \InvalidArgumentException('工具权限码必须是 域:资源:动作 形状');
        }
        AiSchemaValidator::assertSchema($inputSchema);
        if ($outputSchema !== null) {
            AiSchemaValidator::assertSchema($outputSchema);
        }
        if ($orgIds !== null) {
            foreach ($orgIds as $orgId) {
                if ($orgId < 1) {
                    throw new \InvalidArgumentException('工具组织白名单必须都是正整数');
                }
            }
            $orgIds = array_values(array_unique($orgIds));
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $owner) !== 1) {
            throw new \InvalidArgumentException('工具登记方必须是小写蛇形插件标识');
        }
        if (mb_strlen($description) > 1000) {
            throw new \InvalidArgumentException('工具说明不能超过 1000 字符');
        }
        $fields = [];
        foreach ($redactFields as $field) {
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $field) !== 1) {
                throw new \InvalidArgumentException('工具脱敏字段名非法');
            }
            $fields[] = strtolower($field);
        }
        $this->orgIds = $orgIds;
        $this->description = $description === '' ? $title : $description;
        $this->redactFields = array_values(array_unique($fields));
    }

    public function allowsOrg(int $orgId): bool
    {
        return $this->orgIds === null || in_array($orgId, $this->orgIds, true);
    }
}
