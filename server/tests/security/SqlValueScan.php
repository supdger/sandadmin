<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * SQL 调用点直接拼值扫描。只识别人工审定的窄规则，不把未覆盖形态标成安全。
 */
final class SqlValueScan
{
    /** @var array<string, list<string>> */
    private const METHODS = [
        'pdo' => ['prepare', 'query', 'exec'],
        'dbal' => [
            'executequery', 'executestatement', 'fetchone', 'fetchassociative',
            'fetchallassociative', 'iterateassociative',
        ],
    ];

    /** @var list<string> */
    private const RAW_INPUT_SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_COOKIE'];

    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    /**
     * 扫描目录，返回命中、错误与覆盖计数。
     *
     * @return array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * }
     */
    public function scanDirectory(string $root): array
    {
        $result = self::emptyResult();
        if (!is_dir($root)) {
            $result['errors'][] = '扫描根目录不存在：' . $root;
            return $result;
        }
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths, SORT_STRING);
        if ($paths === []) {
            $result['errors'][] = '扫描根目录没有 PHP 文件：' . $root;
            return $result;
        }
        foreach ($paths as $path) {
            $relative = str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
            $one = $this->scanFile($path, $relative);
            $result['hits'] = array_merge($result['hits'], $one['hits']);
            $result['errors'] = array_merge($result['errors'], $one['errors']);
            foreach ($one['stats'] as $key => $value) {
                $result['stats'][$key] += $value;
            }
        }
        if ($result['stats']['pdo_calls'] + $result['stats']['dbal_calls'] === 0) {
            $result['errors'][] = '真实树未识别到任何有类型的 PDO 或 DBAL SQL 调用';
        }
        usort(
            $result['hits'],
            static fn (array $left, array $right): int => [$left['file'], $left['line'], $left['rule']] <=> [$right['file'], $right['line'], $right['rule']],
        );
        return $result;
    }

    /**
     * @return array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * }
     */
    public function scanFile(string $path, string $relative): array
    {
        $result = self::emptyResult();
        $result['stats']['files'] = 1;
        $code = file_get_contents($path);
        if ($code === false) {
            $result['errors'][] = '读取失败：' . $relative;
            return $result;
        }
        return $this->scanSource($code, $relative);
    }

    /**
     * @return array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * }
     */
    public function scanSource(string $code, string $relative): array
    {
        $result = self::emptyResult();
        $result['stats']['files'] = 1;
        try {
            $statements = $this->parser->parse($code);
        } catch (\PhpParser\Error $error) {
            $result['errors'][] = 'PHP 解析失败：' . $relative . ':' . $error->getStartLine();
            return $result;
        }
        if ($statements === null) {
            $result['errors'][] = 'PHP 解析没有产生语法树：' . $relative;
            return $result;
        }
        $visitor = new SqlScanVisitor($this, $relative, $result);
        (new NodeTraverser($visitor))->traverse($statements);
        return $visitor->result();
    }

    /**
     * @return array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * }
     */
    private static function emptyResult(): array
    {
        return [
            'hits' => [],
            'errors' => [],
            'stats' => [
                'files' => 0,
                'pdo_calls' => 0,
                'dbal_calls' => 0,
                'sql_arguments' => 0,
                'dynamic_sql_arguments' => 0,
                'unresolved_sql_arguments' => 0,
                'unresolved_receivers' => 0,
            ],
        ];
    }

    /**
     * @param array<string, string> $scope
     * @param array<string, string> $uses
     * @internal
     */
    public function addParameterType(array &$scope, Node\Param $param, string $namespace, array $uses): void
    {
        if (!$param->var instanceof Expr\Variable || !is_string($param->var->name) || $param->type === null) {
            return;
        }
        $scope[$param->var->name] = $this->resolveType($param->type, $namespace, $uses);
    }

    /**
     * @param array<string, string> $scope
     * @param array<string, string> $propertyTypes
     * @param array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * } $result
     * @internal
     */
    public function inspectMethodCall(Expr\MethodCall $call, array $scope, array $propertyTypes, string $relative, array &$result): void
    {
        if (!$call->name instanceof Node\Identifier) {
            return;
        }
        $method = strtolower($call->name->toString());
        $receiverType = $this->receiverType($call->var, $scope, $propertyTypes);
        $kind = null;
        if ($receiverType === 'pdo' && in_array($method, self::METHODS['pdo'], true)) {
            $kind = 'pdo';
        } elseif ($receiverType === 'dbal' && in_array($method, self::METHODS['dbal'], true)) {
            $kind = 'dbal';
        }
        if ($kind === null) {
            if (in_array($method, array_merge(self::METHODS['pdo'], self::METHODS['dbal']), true)) {
                $result['stats']['unresolved_receivers']++;
            }
            return;
        }
        $result['stats'][$kind . '_calls']++;
        $argument = $this->sqlArgument($call);
        if (!$argument instanceof Node\Arg) {
            $result['stats']['unresolved_sql_arguments']++;
            return;
        }
        $result['stats']['sql_arguments']++;
        $parts = $this->flattenSqlExpression($argument->value);
        $hasExpression = false;
        foreach ($parts as $part) {
            if ($part['kind'] === 'expr') {
                $hasExpression = true;
                break;
            }
        }
        if ($hasExpression) {
            $result['stats']['dynamic_sql_arguments']++;
        }
        foreach ($this->inspectSqlParts($parts, $kind) as $hit) {
            $hit['file'] = $relative;
            $result['hits'][] = $hit;
        }
    }

    private function sqlArgument(Expr\MethodCall $call): ?Node\Arg
    {
        $fallback = null;
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg) {
                continue;
            }
            if ($fallback === null && $arg->name === null) {
                $fallback = $arg;
            }
            if ($arg->name instanceof Node\Identifier && in_array(strtolower($arg->name->toString()), ['sql', 'query', 'statement'], true)) {
                return $arg;
            }
        }
        return $fallback;
    }

    /**
     * @return list<array{kind:string,text:string|null,expr:Expr|null,line:int}>
     */
    private function flattenSqlExpression(Expr $expression): array
    {
        if ($expression instanceof Scalar\String_) {
            return [['kind' => 'text', 'text' => $expression->value, 'expr' => null, 'line' => $expression->getStartLine()]];
        }
        if ($expression instanceof Scalar\InterpolatedString) {
            $parts = [];
            foreach ($expression->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    $parts[] = ['kind' => 'text', 'text' => $part->value, 'expr' => null, 'line' => $part->getStartLine()];
                } elseif ($part instanceof Expr) {
                    $parts[] = ['kind' => 'expr', 'text' => null, 'expr' => $part, 'line' => $part->getStartLine()];
                }
            }
            return $parts;
        }
        if ($expression instanceof Expr\BinaryOp\Concat) {
            return array_merge(
                $this->flattenSqlExpression($expression->left),
                $this->flattenSqlExpression($expression->right),
            );
        }
        return [['kind' => 'expr', 'text' => null, 'expr' => $expression, 'line' => $expression->getStartLine()]];
    }

    /**
     * @param list<array{kind:string,text:string|null,expr:Expr|null,line:int}> $parts
     * @return list<array{file:string,line:int,rule:string,call:string}>
     */
    private function inspectSqlParts(array $parts, string $kind): array
    {
        $staticText = '';
        foreach ($parts as $part) {
            if ($part['kind'] === 'text') {
                $staticText .= $part['text'];
            }
        }
        if (preg_match('/\b(select|insert\s+into|update|delete\s+from|where|values|order\s+by|limit|from)\b/i', $staticText) !== 1) {
            return [];
        }
        $hits = [];
        $count = count($parts);
        for ($index = 0; $index + 1 < $count; $index++) {
            $part = $parts[$index];
            $next = $parts[$index + 1];
            if ($part['kind'] !== 'text' || $next['kind'] !== 'expr' || !$next['expr'] instanceof Expr) {
                continue;
            }
            $text = rtrim((string) $part['text']);
            if ($this->isQuotedValueBoundary($text) && $this->isDirectValueRead($next['expr'])) {
                $hits[] = [
                    'file' => '',
                    'line' => $next['line'],
                    'rule' => 'quoted-dynamic-value',
                    'call' => $kind,
                ];
                continue;
            }
            if ($this->isUnquotedComparisonBoundary($text) && $this->isRawInputRead($next['expr'])) {
                $hits[] = [
                    'file' => '',
                    'line' => $next['line'],
                    'rule' => 'raw-input-comparison',
                    'call' => $kind,
                ];
            }
        }
        return $hits;
    }

    private function isQuotedValueBoundary(string $text): bool
    {
        if (str_ends_with($text, "'")) {
            return true;
        }
        return str_ends_with($text, "'%");
    }

    private function isUnquotedComparisonBoundary(string $text): bool
    {
        return preg_match('/(?:=|<>|!=|<|>)\s*$/', $text) === 1
            && preg_match('/\b(where|and|or)\b/i', $text) === 1;
    }

    private function isDirectValueRead(Expr $expression): bool
    {
        if ($expression instanceof Expr\Variable) {
            return $expression->name !== 'this';
        }
        return $expression instanceof Expr\PropertyFetch
            || $expression instanceof Expr\StaticPropertyFetch
            || $expression instanceof Expr\ArrayDimFetch;
    }

    private function isRawInputRead(Expr $expression): bool
    {
        $current = $expression;
        while ($current instanceof Expr\ArrayDimFetch) {
            $current = $current->var;
        }
        return $current instanceof Expr\Variable
            && is_string($current->name)
            && in_array($current->name, self::RAW_INPUT_SUPERGLOBALS, true);
    }

    /**
     * @param array<string, string> $scope
     * @param array<string, string> $propertyTypes
     */
    private function receiverType(Expr $receiver, array $scope, array $propertyTypes): ?string
    {
        $type = null;
        if ($receiver instanceof Expr\Variable && is_string($receiver->name)) {
            $type = $scope[$receiver->name] ?? null;
        } elseif ($receiver instanceof Expr\PropertyFetch
            && $receiver->var instanceof Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier) {
            $type = $propertyTypes[$receiver->name->toString()] ?? null;
        }
        if ($type === null) {
            return null;
        }
        $normalized = strtolower(ltrim($type, '\\'));
        if ($normalized === 'pdo') {
            return 'pdo';
        }
        if ($normalized === 'doctrine\\dbal\\connection') {
            return 'dbal';
        }
        return null;
    }

    /**
     * @param array<string, string> $uses
     * @internal
     */
    public function resolveType(Node $type, string $namespace, array $uses): string
    {
        if ($type instanceof Node\NullableType) {
            return $this->resolveType($type->type, $namespace, $uses);
        }
        if (!$type instanceof Name) {
            return '';
        }
        if ($type instanceof Name\FullyQualified) {
            return $type->toString();
        }
        $name = $type->toString();
        $first = strtolower(explode('\\', $name)[0]);
        if (isset($uses[$first])) {
            $rest = substr($name, strlen(explode('\\', $name)[0]));
            return $uses[$first] . $rest;
        }
        if (strtolower($name) === 'pdo') {
            return 'PDO';
        }
        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }
}

/** @internal SQL 扫描 AST 遍历器；状态只活在单次扫描内。 */
final class SqlScanVisitor extends NodeVisitorAbstract
{
    private string $namespace = '';

    /** @var array<string, string> */
    private array $uses = [];

    /** @var list<array<string, string>> */
    private array $classTypes = [];

    /** @var list<array<string, string>> */
    private array $scopes = [];

    /**
     * @param array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * } $result
     */
    public function __construct(
        private readonly SqlValueScan $scan,
        private readonly string $relative,
        private array $result,
    ) {
    }

    /**
     * @return array{
     *     hits: list<array{file:string,line:int,rule:string,call:string}>,
     *     errors: list<string>,
     *     stats: array{files:int,pdo_calls:int,dbal_calls:int,sql_arguments:int,dynamic_sql_arguments:int,unresolved_sql_arguments:int,unresolved_receivers:int}
     * }
     */
    public function result(): array
    {
        return $this->result;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Namespace_) {
            $this->namespace = $node->name instanceof Name ? $node->name->toString() : '';
            $this->uses = [];
            return null;
        }
        if ($node instanceof Stmt\Use_) {
            if ($node->type === Stmt\Use_::TYPE_NORMAL) {
                foreach ($node->uses as $use) {
                    $alias = $use->alias instanceof Node\Identifier ? $use->alias->name : $use->name->getLast();
                    $this->uses[strtolower($alias)] = $use->name->toString();
                }
            }
            return null;
        }
        if ($node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                if ($use->type !== Stmt\Use_::TYPE_NORMAL && $node->type !== Stmt\Use_::TYPE_NORMAL) {
                    continue;
                }
                $alias = $use->alias instanceof Node\Identifier ? $use->alias->name : $use->name->getLast();
                $this->uses[strtolower($alias)] = $node->prefix->toString() . '\\' . $use->name->toString();
            }
            return null;
        }
        if ($node instanceof Stmt\Class_) {
            $this->classTypes[] = $this->collectClassTypes($node);
            return null;
        }
        if ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) {
            /** @var array<string, string> $scope */
            $scope = [];
            foreach ($node->params as $param) {
                $this->scan->addParameterType($scope, $param, $this->namespace, $this->uses);
            }
            $this->scopes[] = $scope;
            return null;
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $scope = $this->currentScope();
            foreach ($node->params as $param) {
                $this->scan->addParameterType($scope, $param, $this->namespace, $this->uses);
            }
            $this->scopes[] = $scope;
            return null;
        }
        if ($node instanceof Expr\MethodCall) {
            $this->scan->inspectMethodCall(
                $node,
                $this->currentScope(),
                $this->currentClassTypes(),
                $this->relative,
                $this->result,
            );
        }
        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_) {
            array_pop($this->classTypes);
        } elseif ($node instanceof Stmt\ClassMethod
            || $node instanceof Stmt\Function_
            || $node instanceof Expr\Closure
            || $node instanceof Expr\ArrowFunction) {
            array_pop($this->scopes);
        }
        return null;
    }

    /** @return array<string, string> */
    private function currentScope(): array
    {
        $key = array_key_last($this->scopes);
        return $key === null ? [] : $this->scopes[$key];
    }

    /** @return array<string, string> */
    private function currentClassTypes(): array
    {
        $key = array_key_last($this->classTypes);
        return $key === null ? [] : $this->classTypes[$key];
    }

    /** @return array<string, string> */
    private function collectClassTypes(Stmt\Class_ $class): array
    {
        $types = [];
        foreach ($class->stmts as $classStatement) {
            if ($classStatement instanceof Stmt\Property && $classStatement->type !== null) {
                $type = $this->scan->resolveType($classStatement->type, $this->namespace, $this->uses);
                foreach ($classStatement->props as $property) {
                    $types[$property->name->toString()] = $type;
                }
            }
        }
        foreach ($class->stmts as $classStatement) {
            if (!$classStatement instanceof Stmt\ClassMethod || $classStatement->name->toLowerString() !== '__construct') {
                continue;
            }
            foreach ($classStatement->params as $param) {
                if ($param->type === null || ($param->flags & Stmt\Class_::VISIBILITY_MODIFIER_MASK) === 0) {
                    continue;
                }
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $types[$param->var->name] = $this->scan->resolveType($param->type, $this->namespace, $this->uses);
                }
            }
        }
        return $types;
    }
}
