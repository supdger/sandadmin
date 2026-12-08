<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** AI 工具白名单条目；orgIds 为 null 表示所有组织可用，否则只允许列内组织。 */
final readonly class AiToolSpec
{
    /** @var list<int>|null */
    public ?array $orgIds;

    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed>|null $outputSchema
     * @param list<int>|null $orgIds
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
        $this->orgIds = $orgIds;
    }

    public function allowsOrg(int $orgId): bool
    {
        return $this->orgIds === null || in_array($orgId, $this->orgIds, true);
    }
}
