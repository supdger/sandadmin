<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Notification;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Notification\NotificationDeliveryEngine;
use Sandadmin\Module\Notification\NotificationDeliveryRequest;
use Sandadmin\Module\Notification\NotificationException;
use Sandadmin\Module\Notification\NotificationTarget;
use Sandadmin\Module\Notification\NotificationTemplate;
use Sandadmin\Module\Notification\NotificationTemplateRegistry;
use Sandadmin\Module\Notification\NotificationTemplateRenderer;
use Sandadmin\Tests\Support\FakeDeliveryStore;
use Sandadmin\Tests\Support\FakeNotificationRecipients;

final class NotificationTemplateEngineTest extends TestCase
{
    /** @return array{0: NotificationTemplateRegistry, 1: NotificationTemplateRenderer} */
    private function registry(): array
    {
        $templates = new NotificationTemplateRegistry();
        $templates->register(new NotificationTemplate('file.ready', '文件 {{ file_name }} 已就绪', '/files/{{ file_id }}'));
        $templates->freeze();

        return [$templates, new NotificationTemplateRenderer()];
    }

    public function testRendererEscapesXssAndDoesNotExpandNestedTemplate(): void
    {
        [, $renderer] = $this->registry();
        $template = new NotificationTemplate('security.test', '你好 {{ name }}');
        $rendered = $renderer->render($template, [
            'name' => '<script>alert(\'x\')</script>{{ name }}',
        ]);

        self::assertStringNotContainsString('<script>', $rendered['text']);
        self::assertStringContainsString('&lt;script&gt;', $rendered['text']);
        self::assertSame(1, substr_count($rendered['text'], '{{ name }}'));
    }

    public function testRendererRejectsMissingVariableAndMalformedTemplate(): void
    {
        [, $renderer] = $this->registry();
        try {
            $renderer->render(new NotificationTemplate('missing.test', '你好 {{ name }}'), []);
            self::fail('缺变量应拒绝');
        } catch (NotificationException $error) {
            self::assertArrayHasKey('variables', $error->fields);
        }
        try {
            $renderer->render(new NotificationTemplate('bad.test', '你好 {{ name'), ['name' => 'a']);
            self::fail('残缺模板应拒绝');
        } catch (NotificationException $error) {
            self::assertArrayHasKey('variables', $error->fields);
        }
    }

    public function testRendererUrlEncodesLinkVariables(): void
    {
        [, $renderer] = $this->registry();
        $rendered = $renderer->render(new NotificationTemplate('link.test', '打开', '/files/{{ file_id }}'), [
            'file_id' => '1?x=<script>',
        ]);

        self::assertSame('/files/1%3Fx%3D%3Cscript%3E', $rendered['link']);
    }

    public function testRendererRejectsBackslashLinkEscape(): void
    {
        [, $renderer] = $this->registry();
        foreach (['/files\\..\\evil', '/files/%5c..%5cevil'] as $link) {
            try {
                $renderer->render(new NotificationTemplate('escape.test', '打开', $link), []);
                self::fail('反斜杠跳转链接应拒绝');
            } catch (NotificationException $error) {
                self::assertArrayHasKey('link', $error->fields);
            }
        }
    }

    public function testDeliveryEngineResolvesUnionTargetsAndStoresRenderedBatch(): void
    {
        [$templates, $renderer] = $this->registry();
        $recipients = new FakeNotificationRecipients(['admin' => [2, 3]], [1 => [3, 4]]);
        $store = new FakeDeliveryStore();
        $engine = new NotificationDeliveryEngine($templates, $renderer, $recipients, $store);
        $request = new NotificationDeliveryRequest(
            'file.ready',
            new NotificationTarget(1, ['admin'], [5]),
            ['file_name' => '<b>报表</b>.png', 'file_id' => '42'],
        );

        $result = $engine->deliver($request);

        self::assertSame(4, $result['recipients']);
        self::assertSame(4, $result['delivered']);
        self::assertCount(1, $store->batches);
        $batch = $store->batches[0];
        self::assertSame([2, 3, 4, 5], $batch['user_ids']);
        self::assertSame('file.ready', $batch['source_code']);
        self::assertStringContainsString('&lt;b&gt;报表&lt;/b&gt;.png', $batch['text']);
        self::assertSame('/files/42', $batch['link']);
    }

    public function testRegistryRejectsDuplicateAndMutationAfterFreeze(): void
    {
        $templates = new NotificationTemplateRegistry();
        $templates->register(new NotificationTemplate('one', '一'));
        try {
            $templates->register(new NotificationTemplate('one', '一'));
            self::fail('重复模板号应拒绝');
        } catch (NotificationException $error) {
            self::assertSame(400, $error->status);
        }
        $templates->freeze();
        try {
            $templates->register(new NotificationTemplate('two', '二'));
            self::fail('冻结后注册应拒绝');
        } catch (NotificationException $error) {
            self::assertSame(400, $error->status);
        }
    }

    public function testStaticTargetsDoNotBroadenToWholeOrganization(): void
    {
        $users = NotificationTarget::users(5);
        self::assertNull($users->orgId);
        self::assertSame([5], $users->userIds);
        $roles = NotificationTarget::roles('admin');
        self::assertNull($roles->orgId);
        self::assertSame(['admin'], $roles->roleCodes);
    }

    public function testTargetRejectsEmptyAndInvalidUser(): void
    {
        try {
            new NotificationTarget(null, [], []);
            self::fail('空目标应拒绝');
        } catch (NotificationException $error) {
            self::assertArrayHasKey('target', $error->fields);
        }
        try {
            NotificationTarget::users(0);
            self::fail('非法用户应拒绝');
        } catch (NotificationException $error) {
            self::assertArrayHasKey('user_ids', $error->fields);
        }
    }
}
