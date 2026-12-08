<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Infra\Db\IlluminateTransactionGuard;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ThinkOrmGuard;
use Sandadmin\Infra\Log\RequestScope;

/**
 * 常驻内存执行单元收尾器。每个后台任务结束时调用 sweep：
 * 先收集上下文残留，再尽力清理，事务守卫自行回滚脏事务，最后清
 * 注册缓存并收循环引用；返回的违规清单用于让本次任务失败，绝不静默。
 */
final readonly class ResidentMemoryGuard
{
    /**
     * @param list<ResidentCacheClearer> $cacheClearers
     */
    public function __construct(
        private ContextStoreInterface $contexts = new ScopedContextStore(),
        private ?RequestScope $scope = null,
        private ?ProcessDatabase $database = null,
        private array $cacheClearers = [],
    ) {
    }

    /**
     * 清理并返回违规项；空数组表示本次执行单元没有可观测残留。
     *
     * @return list<string>
     */
    public function sweep(): array
    {
        $violations = [];
        $keys = $this->contexts->keys();
        foreach ($keys as $key) {
            $this->contexts->remove($key);
        }
        if ($keys !== []) {
            $violations[] = '上下文残留: ' . implode(',', $keys);
        }

        // RequestScope 的合法绑定由执行器自己建立；这里始终清空，不作为违规，
        // 违规判定留给执行单元私写的 Context 键与事务残留。
        $scope = $this->scope ?? new RequestScope();
        $scope->clear();

        foreach ($this->transactionViolations() as $violation) {
            $violations[] = $violation;
        }
        foreach ($this->cacheClearers as $clearer) {
            try {
                $clearer->clearResidentCache();
            } catch (\Throwable $exception) {
                $violations[] = '缓存清理失败: ' . $exception::class;
            }
        }
        gc_collect_cycles();

        return array_values(array_unique($violations));
    }

    /**
     * @return list<string>
     */
    private function transactionViolations(): array
    {
        $violations = [];
        $database = $this->database;
        try {
            $database?->assertNoTransaction();
        } catch (\Throwable $exception) {
            $violations[] = '事务残留: ' . $exception->getMessage();
        }
        try {
            ThinkOrmGuard::assertNoTransaction();
        } catch (\Throwable $exception) {
            $violations[] = '事务残留: ' . $exception->getMessage();
        }
        try {
            IlluminateTransactionGuard::assertNoTransaction();
        } catch (\Throwable $exception) {
            $violations[] = '事务残留: ' . $exception->getMessage();
        }

        return array_values(array_unique($violations));
    }
}
