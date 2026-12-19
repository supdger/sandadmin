<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiBudget;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiPromptRenderer;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiTemplate;
use Sandadmin\Domain\Ai\AiTemplateRegistry;

final class PromptContextTest extends TestCase
{
    public function testRenderUsesRequestedVersion(): void
    {
        $registry = new AiTemplateRegistry();
        $registry->register(new AiTemplate('answer', 1, '旧版 {{name}}'));
        $registry->register(new AiTemplate('answer', 2, '新版 {{name}}'));

        $rendered = (new AiPromptRenderer())->render($registry->get('answer', 1), ['name' => ' sandadmin ']);

        self::assertSame('旧版  sandadmin ', $rendered->content);
        self::assertSame(1, $rendered->version);
    }

    public function testRenderKeepsFalseAsJsonBooleanText(): void
    {
        $template = new AiTemplate('answer', 1, '开关 {{enabled}}');

        $rendered = (new AiPromptRenderer())->render($template, ['enabled' => false]);

        self::assertSame('开关 false', $rendered->content);
    }

    public function testLatestTemplateIsHighestVersion(): void
    {
        $registry = new AiTemplateRegistry();
        $registry->register(new AiTemplate('answer', 1, '一'));
        $registry->register(new AiTemplate('answer', 3, '三'));
        $registry->register(new AiTemplate('answer', 2, '二'));

        self::assertSame('三', $registry->latest('answer')->template);
    }

    public function testRenderRejectsMissingAndExtraVariables(): void
    {
        $template = new AiTemplate('answer', 1, '你好 {{name}}');

        $this->expectException(AiException::class);
        (new AiPromptRenderer())->render($template, ['other' => 'x']);
    }

    public function testRenderRejectsTemplateInjection(): void
    {
        $template = new AiTemplate('answer', 1, '你好 {{name}}');

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('模板分隔符');
        (new AiPromptRenderer())->render($template, ['name' => '{{system}}']);
    }

    public function testTemplateRejectsMalformedPlaceholder(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiTemplate('answer', 1, '你好 {{ name');
    }

    public function testBudgetDropsOldestTurnsDeterministically(): void
    {
        $engine = new AiContextEngine();
        $messages = [
            new AiMessage(AiRole::System, 'sys'),
            new AiMessage(AiRole::User, str_repeat('o', 32)),
            new AiMessage(AiRole::Assistant, str_repeat('m', 32)),
            new AiMessage(AiRole::User, str_repeat('n', 32)),
        ];
        $budget = new AiBudget(40, 10);

        $first = $engine->fit($messages, $budget);
        $second = $engine->fit($messages, $budget);

        self::assertSame($first->messages, $second->messages);
        self::assertSame(1, $first->droppedCount);
        self::assertSame(0, $first->clippedCount);
        self::assertCount(3, $first->messages);
        self::assertSame('sys', $first->messages[0]->content);
        self::assertSame(str_repeat('m', 32), $first->messages[1]->content);
        self::assertSame(str_repeat('n', 32), $first->messages[2]->content);
        self::assertSame(29, $first->inputTokens);
    }

    public function testBudgetClipsOnlyOversizedLatestTurn(): void
    {
        $engine = new AiContextEngine();
        $messages = [
            new AiMessage(AiRole::System, 'sys'),
            new AiMessage(AiRole::User, str_repeat('x', 200)),
        ];

        $result = $engine->fit($messages, new AiBudget(40, 10));

        self::assertSame(0, $result->droppedCount);
        self::assertSame(1, $result->clippedCount);
        self::assertCount(2, $result->messages);
        self::assertSame(84, strlen($result->messages[1]->content));
        self::assertSame(30, $result->inputTokens);
    }

    public function testSystemInstructionOverBudgetFailsClosed(): void
    {
        $engine = new AiContextEngine();

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('系统指令超过上下文可用预算');
        $engine->fit([new AiMessage(AiRole::System, str_repeat('x', 200))], new AiBudget(20, 10));
    }
}
