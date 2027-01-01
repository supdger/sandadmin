<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * 迁移直达门禁：DDL 只能出现在迁移执行器目录。业务请求、任务或仓储内
 * 嵌 CREATE/ALTER/DROP TABLE 文本都会绕开账本、恢复点与双库配对审查。
 * RunnerMigrationPort 本身是统一迁移/离线清理执行器，属于合法例外。
 *
 * @implements Rule<String_>
 */
final class MigrationDdlRule implements Rule
{
    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof String_ || !$this->inScope($scope) || $this->isExempt($scope->getFile())) {
            return [];
        }
        if (preg_match('/\b(?:CREATE|ALTER|DROP)\s+TABLE\b/i', $node->value) !== 1) {
            return [];
        }

        return [
            RuleErrorBuilder::message('禁止在业务代码内嵌 DDL：结构变更必须写入迁移文件并由统一迁移执行器执行')
                ->line($node->getLine())
                ->build(),
        ];
    }

    private function inScope(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());

        return preg_match('~(?:^|/)src/|(?:^|/)app/|(?:^|/)phpstan-probes/~', $file) === 1;
    }

    private function isExempt(string $file): bool
    {
        $file = str_replace('\\', '/', $file);

        // 迁移执行器与发行包迁移 SQL 静态校验器都只是处理迁移文本，不在业务请求路径内嵌执行 DDL。
        return str_contains($file, '/src/Infra/Migration/')
            || str_ends_with($file, '/src/Module/Package/RunnerMigrationPort.php')
            || str_ends_with($file, '/src/Module/Package/PackageMigrationSql.php');
    }
}
