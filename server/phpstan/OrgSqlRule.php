<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Sandadmin\Domain\Tenancy\OrgSqlIsolation;
use Sandadmin\Infra\Tenancy\OrgTableCatalog;

/**
 * 跨组织裸 SQL 静态门禁。凡 SQL 字面量碰到 org_id 或组织隔离表，
 * 必须出现当前组织等值参数条件；NULL 放行、范围/集合/字面量、OR 旁路、
 * UNION 混排、INSERT SELECT 搬运、插值与拆段拼接都判红。规则保守拒放，
 * 不给静默跨组织留口。
 *
 * @implements Rule<Node>
 */
final class OrgSqlRule implements Rule
{
    /** @var list<string> */
    private readonly array $scopedTables;

    public function __construct()
    {
        $this->scopedTables = OrgTableCatalog::fromMigrations(dirname(__DIR__) . '/database/migrations');
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->inScope($scope)) {
            return [];
        }
        if ($node instanceof Concat) {
            return $this->checkConcat($node);
        }
        $sql = null;
        if ($node instanceof String_) {
            $sql = $node->value;
        } elseif ($node instanceof InterpolatedString) {
            $sql = self::interpolatedText($node);
        }
        if ($sql === null) {
            return [];
        }

        $errors = [];
        foreach (OrgSqlIsolation::inspect($sql, $this->scopedTables) as $violation) {
            $errors[] = RuleErrorBuilder::message('跨组织裸 SQL 门禁：' . $violation)
                ->line($node->getLine())
                ->build();
        }

        return $errors;
    }

    /** @return list<\PHPStan\Rules\RuleError> */
    private function checkConcat(Concat $node): array
    {
        $text = self::staticText($node);
        if ($text === null) {
            return [];
        }
        $mentionsOrg = preg_match('/\borg_id\b/i', $text) === 1;
        $mentionsTable = false;
        foreach ($this->scopedTables as $table) {
            if (stripos($text, $table) !== false) {
                $mentionsTable = true;
                break;
            }
        }
        if (!$mentionsOrg && !$mentionsTable) {
            return [];
        }

        return [
            RuleErrorBuilder::message('跨组织裸 SQL 门禁：组织隔离 SQL 不允许拆段拼接绕开完整语句校验')
                ->line($node->getLine())
                ->build(),
        ];
    }

    /** 仅识别纯字面量拼接；含动态段时返回 null，由片段规则与仓储运行时门禁兜底。 */
    private static function staticText(Node $node): ?string
    {
        if ($node instanceof String_) {
            return $node->value;
        }
        if ($node instanceof Concat) {
            $left = self::staticText($node->left);
            $right = self::staticText($node->right);
            if ($left !== null && $right !== null) {
                return $left . $right;
            }
        }

        return null;
    }

    /** 插值位置用普通词占位：它永远不等于 ? 或 :org_id，故 org_id 插值必判红。 */
    private static function interpolatedText(InterpolatedString $node): string
    {
        $text = '';
        foreach ($node->parts as $part) {
            $text .= $part instanceof InterpolatedStringPart ? $part->value : 'expr';
        }

        return $text;
    }

    /** 与 ResidentStateRule 同口径：只管常驻业务代码；判官自身的违规样例文案不是可执行 SQL。 */
    private function inScope(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());
        if (str_ends_with($file, 'src/Domain/Tenancy/OrgSqlIsolation.php')
            || str_ends_with($file, 'src/Infra/Tenancy/DbalOrgMembershipStore.php')) {
            return false;
        }

        return preg_match('~(?:^|/)src/|(?:^|/)app/~', $file) === 1;
    }
}
