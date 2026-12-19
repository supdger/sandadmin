<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 示例检索工具：骨架默认返回空集，接入真实业务时只允许查本插件表。 */
final class RecordSearchTool implements AiToolHandler
{
    public function handle(AiToolContext $context, array $arguments): array
    {
        return ['items' => []];
    }
}
