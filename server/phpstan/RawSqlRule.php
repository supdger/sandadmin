<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * 业务运行期原始 SQL 拼接门禁。允许两类边界集中存在：
 * Infra 的方言/连接适配器、迁移执行器和既有 PDO 低层存储；业务代码不得把
 * 拼接/插值 SQL 直接交给 PDO query/exec/prepare。显式 SELECT * FROM <表>
 * 的业务 SQL 也判红；派生表 SELECT * 由 Repository 查询对象单独审查。
 *
 * @implements Rule<Node>
 */
final class RawSqlRule implements Rule
{
    private const RAW_METHODS = ['query' => true, 'exec' => true, 'prepare' => true];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->inScope($scope) || $this->isExempt($scope->getFile())) {
            return [];
        }
        if ($node instanceof MethodCall && $node->name instanceof Node\Identifier) {
            $method = strtolower($node->name->toString());
            if (!isset(self::RAW_METHODS[$method]) || $node->args === []) {
                return [];
            }
            if (!$this->isSqlConnection($node, $scope)) {
                return [];
            }
            $value = $node->args[0]->value;
            if ($value instanceof String_) {
                return [];
            }
            return [
                RuleErrorBuilder::message(sprintf(
                    '禁止把拼接/插值 SQL 直接交给 %s()：业务查询必须走 Infra/Db 查询对象与具名参数',
                    $method,
                ))->line($node->getLine())->build(),
            ];
        }
        if ($node instanceof String_ && preg_match('/\bSELECT\s+\*\s+FROM\s+[^\s\(]/i', $node->value) === 1) {
            return [
                RuleErrorBuilder::message('禁止业务 SQL 使用 SELECT * FROM 表：查询列必须由 Repository columns() 显式声明')
                    ->line($node->getLine())
                    ->build(),
            ];
        }

        return [];
    }

    private function isSqlConnection(MethodCall $node, Scope $scope): bool
    {
        $type = $scope->getType($node->var);
        foreach ([\PDO::class, 'Doctrine\\DBAL\\Connection', 'Doctrine\\DBAL\\Driver\\Connection'] as $class) {
            if ((new ObjectType($class))->isSuperTypeOf($type)->yes()) {
                return true;
            }
        }

        return false;
    }

    private function inScope(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());

        return preg_match('~(?:^|/)src/|(?:^|/)app/~', $file) === 1;
    }

    private function isExempt(string $file): bool
    {
        $file = str_replace('\\', '/', $file);

        // Infra 是方言/连接适配集中区；遗留 PDO 仓储在那里用 SqlDialect
        // 组合固定 SQL 与具名参数。业务 Module/Http/app 无此豁免。
        // PdoTaskStore 与 PdoScheduleStore 同属既有队列/调度的底层 PDO 边界：
        // 它们需要同一事务内的行锁、条件接管与双库方言原子语句，无法用普通 DBAL
        // 查询构造器保持语义，豁免按同一口径保留，不向业务层扩散。
        return str_contains($file, '/src/Infra/Db/')
            || str_contains($file, '/src/Infra/Migration/')
            || str_contains($file, '/src/Infra/File/Pdo')
            || str_contains($file, '/src/Infra/Idempotency/Pdo')
            || str_ends_with($file, '/src/Task/PdoTaskStore.php')
            || str_ends_with($file, '/src/Schedule/PdoScheduleStore.php');
    }
}
