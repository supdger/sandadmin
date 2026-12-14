<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Unit\Task;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Task\InvalidTaskException;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Support\FakeTaskStore;
use Sandadmin\Tests\Support\FixedClock;

final class TaskDispatcherTest extends TestCase
{
    private FakeTaskStore $store;
    private FixedClock $clock;
    private TaskDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->store = new FakeTaskStore();
        $this->clock = new FixedClock();
        $this->dispatcher = new TaskDispatcher($this->store, $this->clock);
    }

    public function testDispatchCreatesQueuedTask(): void
    {
        $task = $this->dispatcher->dispatch('export.users', ['scope' => 'all'], 7, 'key-1');
        self::assertSame(TaskState::Queued, $task->state);
        self::assertSame('export.users', $task->type);
        self::assertSame(['scope' => 'all'], $task->payload);
        self::assertSame(7, $task->createdBy);
        self::assertSame('key-1', $task->idempotencyKey);
        self::assertSame(0, $task->progress);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f-]{36}$/',
            $task->publicId
        );
        self::assertSame($task->publicId, $this->store->findByPublicId($task->publicId)?->publicId);
    }

    public function testDispatchValidatesTypeAndCreator(): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('Bad Type', [], 7);
    }

    public function testDispatchRejectsMissingCreator(): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('noop', [], 0);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('secretPayloads')]
    public function testDispatchRejectsSecretFields(array $payload): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('noop', $payload, 7);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function secretPayloads(): iterable
    {
        yield 'password' => [['password' => 'x']];
        yield 'nested api_key' => [['filter' => ['api_key' => 'x']]];
        yield 'list nested token' => [['items' => [['token' => 'x']]]];
        yield 'authorization' => [['headers' => ['Authorization' => 'Bearer x']]];
        yield 'app secret' => [['config' => ['app_secret' => 'x']]];
    }

    public function testDispatchAllowsOrdinaryPayload(): void
    {
        $task = $this->dispatcher->dispatch('noop', [
            'keyword' => '报告',
            'page' => 2,
            'filters' => ['dept_id' => 3],
        ], 7);
        self::assertSame(TaskState::Queued, $task->state);
    }

    public function testIdempotentDispatchReturnsExisting(): void
    {
        $first = $this->dispatcher->dispatch('noop', ['a' => 1], 7, 'same-key');
        $second = $this->dispatcher->dispatch('noop', ['a' => 2], 7, 'same-key');
        self::assertSame($first->publicId, $second->publicId);
        self::assertSame(1, $this->store->search(null, null, null, 1, 100)->total);
    }

    public function testSameKeyDifferentTypeIsSeparate(): void
    {
        $first = $this->dispatcher->dispatch('noop', [], 7, 'same-key');
        $second = $this->dispatcher->dispatch('other', [], 7, 'same-key');
        self::assertNotSame($first->publicId, $second->publicId);
    }

    public function testInvalidIdempotencyKeyRejected(): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('noop', [], 7, 'bad key with spaces');
    }

    public function testDispatchStoresRequestIdInReservedContext(): void
    {
        $task = $this->dispatcher->dispatch('noop', ['a' => 1], 7, null, 'req-trace0001', str_repeat('a', 32));
        $context = $task->payload['__context'] ?? null;
        self::assertIsArray($context);

        self::assertSame('req-trace0001', $context['request_id'] ?? null);
        self::assertSame(str_repeat('a', 32), $context['trace_id'] ?? null);
        self::assertSame(1, $task->payload['a'] ?? null);
    }

    public function testDispatchWithoutRequestIdKeepsPayloadClean(): void
    {
        $task = $this->dispatcher->dispatch('noop', ['a' => 1], 7);

        self::assertArrayNotHasKey('__context', $task->payload);
    }

    public function testDispatchDropsCallerProvidedContext(): void
    {
        // __context 归 dispatcher 独占：调用方自带的一律剥掉，
        // 防止伪造 request_id 在无 requestId 时绕过格式校验落库
        $task = $this->dispatcher->dispatch('noop', [
            '__context' => ['request_id' => "bad\nid", 'extra' => 'x'],
            'a' => 1,
        ], 7);

        self::assertArrayNotHasKey('__context', $task->payload);
        self::assertSame(1, $task->payload['a'] ?? null);
    }

    public function testDispatchContextKeepsOnlyDispatcherRequestId(): void
    {
        $task = $this->dispatcher->dispatch('noop', [
            '__context' => ['request_id' => 'req-forged001', 'extra' => 'x'],
        ], 7, null, 'req-real000001');

        self::assertSame(['request_id' => 'req-real000001'], $task->payload['__context'] ?? null);
    }

    public function testDispatchRejectsMalformedRequestId(): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('noop', [], 7, null, "bad\nid");
    }

    public function testDispatchDropsCallerProvidedQueueMetadata(): void
    {
        $task = $this->dispatcher->dispatch('noop', [
            '__queue' => ['available_time' => '2000-01-01T00:00:00Z'],
            'a' => 1,
        ], 7);

        self::assertArrayNotHasKey('__queue', $task->payload);
        self::assertSame(1, $task->payload['a'] ?? null);
    }

    public function testDelayedDispatchKeepsAvailableTimeOutsideBusinessPayload(): void
    {
        $available = new \DateTimeImmutable('2026-11-10 00:05:00+00:00');
        $task = $this->dispatcher->dispatch('noop', ['a' => 1], 7, null, null, null, $available);

        self::assertSame($available, $task->availableTime);
        self::assertArrayNotHasKey('__queue', $task->payload);
        self::assertSame(1, $task->payload['a'] ?? null);
    }

    public function testDispatchRejectsMalformedTraceId(): void
    {
        $this->expectException(InvalidTaskException::class);
        $this->dispatcher->dispatch('noop', [], 7, null, 'req-trace0001', 'bad-trace');
    }

    public function testDispatchDerivesRequestIdFromScope(): void
    {
        $scope = new RequestScope();
        $scope->bind('req-scope0001', traceId: str_repeat('b', 32));
        try {
            $task = $this->dispatcher->dispatch('noop', ['a' => 1], 7);
            $context = $task->payload['__context'] ?? null;
            self::assertIsArray($context);
            self::assertSame('req-scope0001', $context['request_id'] ?? null);
            self::assertSame(str_repeat('b', 32), $context['trace_id'] ?? null);
        } finally {
            $scope->clear();
        }
    }

    public function testDispatchExplicitRequestIdWinsOverScope(): void
    {
        $scope = new RequestScope();
        $scope->bind('req-scope0001');
        try {
            $task = $this->dispatcher->dispatch('noop', [], 7, null, 'req-explicit01');
            $context = $task->payload['__context'] ?? null;
            self::assertIsArray($context);
            self::assertSame('req-explicit01', $context['request_id'] ?? null);
        } finally {
            $scope->clear();
        }
    }
}
