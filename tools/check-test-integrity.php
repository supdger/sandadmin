#!/usr/bin/env php
<?php

declare(strict_types=1);

// 测试完整性与静态豁免只减不增门禁。
// 用法：php tools/check-test-integrity.php [--base REF] [--baseline FILE] [--allow-exemption-growth]
// 默认对照 origin/main；基线首次登记时不拦基线文件本身，之后条目数严格只减不增。

const TEST_INTEGRITY_BASELINE = 'tools/test-integrity-baseline.txt';
const TEST_INTEGRITY_INTEGRATION_DIR = 'server/plugin/sandadmin/tests/Integration';
const TEST_INTEGRITY_RESIDENT_RULE = 'server/plugin/sandadmin/phpstan/ResidentStateRule.php';
const TEST_INTEGRITY_TYPEPHP_ALLOW = 'tools/typephp-allow.txt';

/** @return array{path:string,rule:string,subject:string,line:int,key:string} */
function testIntegrityOccurrence(string $path, string $rule, string $subject, int $line): array
{
    return [
        'path' => $path,
        'rule' => $rule,
        'subject' => $subject,
        'line' => $line,
        'key' => $path . '|' . $rule . '|' . $subject,
    ];
}

/** @param array<int,array{0:int,1:string,2:int}|string> $tokens */
function testIntegrityNextMeaningful(array $tokens, int $index): int
{
    for ($i = $index + 1, $size = count($tokens); $i < $size; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return $i;
    }
    return count($tokens);
}

/**
 * 扫描一份 PHP 源码，返回集成测试违规点。key 不含行号，移动位置不算新违规；
 * 同一 key 的出现次数单独比较，新增一次也会被计数闸拦下。
 *
 * @return list<array{path:string,rule:string,subject:string,line:int,key:string}>
 */
function testIntegrityScanCode(string $code, string $path): array
{
    $occurrences = [];
    $tokens = token_get_all($code);
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            continue;
        }
        [$id, $text, $line] = $token;
        if ($id === T_STRING) {
            $lower = strtolower($text);
            if (in_array($lower, ['marktestskipped', 'marktestincomplete'], true)) {
                $next = testIntegrityNextMeaningful($tokens, $index);
                if (($tokens[$next] ?? null) === '(') {
                    $rule = $lower === 'marktestskipped' ? 'test-skip' : 'test-incomplete';
                    $occurrences[] = testIntegrityOccurrence($path, $rule, $text, $line);
                }
            }
            // PHPUnit 原生替身同样是内存替身：对象/静态/普通函数三种调用形态都拦，
            // 方法名大小写不敏感与 PHP 运行口径一致；注释和字符串不会产出 T_STRING。
            if (in_array($lower, ['createstub', 'createconfiguredstub', 'createmock', 'createpartialmock', 'getmockbuilder'], true)) {
                $next = testIntegrityNextMeaningful($tokens, $index);
                if (($tokens[$next] ?? null) === '(') {
                    $occurrences[] = testIntegrityOccurrence($path, 'phpunit-double', $text, $line);
                }
            }
        }
        if (!in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        foreach (explode('\\', $text) as $segment) {
            if (preg_match('/^(?:Fake|Stub|InMemory)[A-Za-z0-9_]*$/', $segment) === 1) {
                $occurrences[] = testIntegrityOccurrence($path, 'memory-double', $segment, $line);
            }
        }
    }
    return $occurrences;
}

/**
 * @param list<array{path:string,rule:string,subject:string,line:int,key:string}> $occurrences
 * @return array<string,int>
 */
function testIntegrityCounts(array $occurrences): array
{
    $counts = [];
    foreach ($occurrences as $occurrence) {
        $key = $occurrence['key'];
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    ksort($counts, SORT_STRING);
    return $counts;
}

/** @return list<string> */
function testIntegrityIntegrationFiles(string $root): array
{
    $base = $root . '/' . TEST_INTEGRITY_INTEGRATION_DIR;
    if (!is_dir($base)) {
        return [];
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files, SORT_STRING);
    return $files;
}

/** @return list<array{path:string,rule:string,subject:string,line:int,key:string}> */
function testIntegrityScanTree(string $root): array
{
    $occurrences = [];
    foreach (testIntegrityIntegrationFiles($root) as $path) {
        $code = file_get_contents($root . '/' . $path);
        if ($code === false) {
            throw new RuntimeException('读取失败：' . $path);
        }
        foreach (testIntegrityScanCode($code, $path) as $occurrence) {
            $occurrences[] = $occurrence;
        }
    }
    return $occurrences;
}

/**
 * 基线一行一条：路径|规则|对象|次数 #原因。次数按同一 key 聚合。
 *
 * @return array<string,int>
 */
function testIntegrityParseBaseline(string $content, string $source): array
{
    $counts = [];
    foreach (explode("\n", $content) as $number => $raw) {
        $line = trim(explode('#', $raw, 2)[0]);
        if ($line === '') {
            continue;
        }
        $parts = explode('|', $line);
        if (count($parts) !== 4 || !preg_match('/^[1-9][0-9]*$/', $parts[3])) {
            throw new RuntimeException(sprintf('%s 第 %d 行格式错误：路径|规则|对象|次数', $source, $number + 1));
        }
        $key = implode('|', array_slice($parts, 0, 3));
        $counts[$key] = ($counts[$key] ?? 0) + (int) $parts[3];
    }
    ksort($counts, SORT_STRING);
    return $counts;
}

/**
 * 2026-12-18 宿主归位路径映射：server/src、server/tests、server/phpstan 已迁入
 * server/plugin/sandadmin。对照分支仍用旧路径，比较前统一折到新路径，避免纯搬家被误判净增。
 *
 * @param array<string,int> $counts
 * @return array<string,int>
 */
function testIntegrityNormalizeMovedPaths(array $counts): array
{
    $normalized = [];
    foreach ($counts as $key => $count) {
        $key = str_replace(
            ['server/tests/', 'server/src/', 'server/phpstan/'],
            ['server/plugin/sandadmin/tests/', 'server/plugin/sandadmin/src/', 'server/plugin/sandadmin/phpstan/'],
            $key,
        );
        $normalized[$key] = ($normalized[$key] ?? 0) + $count;
    }
    return $normalized;
}

/**
 * 返回 current 相对 base 的净增项。
 *
 * @param array<string,int> $current
 * @param array<string,int> $base
 * @return list<array{key:string,current:int,base:int}>
 */
function testIntegrityGrowth(array $current, array $base): array
{
    $current = testIntegrityNormalizeMovedPaths($current);
    $base = testIntegrityNormalizeMovedPaths($base);
    $growth = [];
    foreach ($current as $key => $count) {
        $before = $base[$key] ?? 0;
        if ($count > $before) {
            $growth[] = ['key' => $key, 'current' => $count, 'base' => $before];
        }
    }
    usort($growth, static fn (array $left, array $right): int => strcmp($left['key'], $right['key']));
    return $growth;
}

/**
 * 返回未被基线覆盖的当前违规项。
 *
 * @param array<string,int> $current
 * @param array<string,int> $baseline
 * @return list<array{key:string,current:int,baseline:int}>
 */
function testIntegrityUnregistered(array $current, array $baseline): array
{
    $missing = [];
    foreach ($current as $key => $count) {
        $registered = $baseline[$key] ?? 0;
        if ($count > $registered) {
            $missing[] = ['key' => $key, 'current' => $count, 'baseline' => $registered];
        }
    }
    usort($missing, static fn (array $left, array $right): int => strcmp($left['key'], $right['key']));
    return $missing;
}

/** 解码 PHP 字符串字面量；未知双引号转义按 PHP 口径保留反斜杠。 */
function testIntegrityDecodePhpString(string $literal): string
{
    if (strlen($literal) < 2) {
        return '';
    }
    $quote = $literal[0];
    $inner = substr($literal, 1, -1);
    if ($quote === "'") {
        return strtr($inner, ['\\\\' => '\\', '\\\'' => '\'']);
    }
    return preg_replace_callback(
        '/\\\\(?:\\\\|"|\$|n|r|t|v|e|f|x[0-9A-Fa-f]{1,2}|u\\{[0-9A-Fa-f]+\\}|[0-7]{1,3})/',
        static function (array $match): string {
            $escape = substr($match[0], 1);
            return match (true) {
                $escape === '\\' => '\\',
                $escape === '"' => '"',
                $escape === '$' => '$',
                $escape === 'n' => "\n",
                $escape === 'r' => "\r",
                $escape === 't' => "\t",
                $escape === 'v' => "\v",
                $escape === 'e' => "\e",
                $escape === 'f' => "\f",
                str_starts_with($escape, 'x') => chr(hexdec(substr($escape, 1))),
                str_starts_with($escape, 'u{') => html_entity_decode('&#x' . substr($escape, 2, -1) . ';', ENT_QUOTES, 'UTF-8'),
                preg_match('/^[0-7]/', $escape) === 1 => chr(octdec($escape)),
                default => $match[0],
            };
        },
        $inner,
    ) ?? '';
}

/**
 * 用 token 流递归解析 ResidentStateRule::ALLOWLIST。只接受字符串键和字符串/
 * 子数组值；遇到拼接、常量、heredoc 等无法静态确定的键时抛错，由门禁
 * fail-closed，而不是按空白名单放行。
 *
 * @return array<string,mixed>
 */
function testIntegrityParseArrayLiteral(array $tokens, int &$index): array
{
    $close = ']';
    $token = $tokens[$index] ?? null;
    if ($token === '[') {
        $index++;
    } elseif (is_array($token) && $token[0] === T_ARRAY && ($tokens[$index + 1] ?? null) === '(') {
        $close = ')';
        $index += 2;
    } else {
        throw new RuntimeException('ALLOWLIST 元素必须是数组字面量');
    }

    $result = [];
    while (true) {
        if (($tokens[$index] ?? null) === $close) {
            $index++;
            return $result;
        }

        $keyToken = $tokens[$index] ?? null;
        if (!is_array($keyToken) || $keyToken[0] !== T_CONSTANT_ENCAPSED_STRING) {
            throw new RuntimeException('ALLOWLIST 键必须是字符串字面量');
        }
        $key = testIntegrityDecodePhpString($keyToken[1]);
        $index++;

        $arrow = $tokens[$index] ?? null;
        if (!is_array($arrow) || $arrow[0] !== T_DOUBLE_ARROW) {
            throw new RuntimeException('ALLOWLIST 字符串键后必须紧跟 =>');
        }
        $index++;

        $valueToken = $tokens[$index] ?? null;
        if ($valueToken === '[' || (is_array($valueToken) && $valueToken[0] === T_ARRAY)) {
            $value = testIntegrityParseArrayLiteral($tokens, $index);
        } elseif (is_array($valueToken) && $valueToken[0] === T_CONSTANT_ENCAPSED_STRING) {
            $value = testIntegrityDecodePhpString($valueToken[1]);
            $index++;
        } else {
            throw new RuntimeException('ALLOWLIST 值必须是字符串或数组字面量');
        }
        $result[$key] = $value;

        $separator = $tokens[$index] ?? null;
        if ($separator === ',') {
            $index++;
            continue;
        }
        if ($separator === $close) {
            $index++;
            return $result;
        }
        throw new RuntimeException('ALLOWLIST 数组元素分隔符不符合常量数组结构');
    }
}

/**
 * 返回指定命名类在 token 流中的全部声明位置。匿名类与 ::class 魔术常量
 * 的下一个有效 token 都不是类名，天然不会混入。
 *
 * @param array<int,array{0:int,1:string,2:int}|string> $tokens
 * @return list<int>
 */
function testIntegrityClassDeclarations(array $tokens, string $className): array
{
    $positions = [];
    $size = count($tokens);
    for ($i = 0; $i + 1 < $size; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_CLASS) {
            continue;
        }
        $nameToken = $tokens[$i + 1];
        if (is_array($nameToken) && $nameToken[0] === T_STRING && $nameToken[1] === $className) {
            $positions[] = $i;
        }
    }
    return $positions;
}

/**
 * 定位类体花括号区间。extends/implements 段只允许接口名与逗号，出现其它
 * 结构说明声明形态无法确定；花括号不闭合同样无法确定，一律 fail-closed。
 *
 * @param array<int,array{0:int,1:string,2:int}|string> $tokens
 * @return array{0:int,1:int} 类体起止花括号的 token 下标
 */
function testIntegrityClassBodyRange(array $tokens, int $classIndex, string $className): array
{
    $size = count($tokens);
    $open = null;
    for ($j = $classIndex + 2; $j < $size; $j++) {
        $probe = $tokens[$j];
        if ($probe === '{') {
            $open = $j;
            break;
        }
        if ($probe === ',') {
            continue;
        }
        if (is_array($probe) && in_array($probe[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_EXTENDS, T_IMPLEMENTS], true)) {
            continue;
        }
        throw new RuntimeException($className . ' 类声明结构无法确定');
    }
    if ($open === null) {
        throw new RuntimeException($className . ' 类体缺失');
    }
    $depth = 0;
    for ($k = $open; $k < $size; $k++) {
        $current = $tokens[$k];
        if ($current === '{' || (is_array($current) && in_array($current[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ($current !== '}') {
            continue;
        }
        $depth--;
        if ($depth === 0) {
            return [$open, $k];
        }
    }
    throw new RuntimeException($className . ' 类体花括号不闭合');
}

/**
 * 提取 ResidentStateRule 类体内的 const ALLOWLIST。只接受恰好一处类声明、
 * 类体直接成员里恰好一处 const ALLOWLIST 赋值：前置诱饵类、其它类的同名
 * 常量、方法体内的同名文本都不算目标；类缺失、声明多处、候选多处或结构
 * 无法确定时一律 fail-closed，不放行任何提取不到的豁免条目。
 *
 * @return list<string>
 */
function testIntegrityParseResidentAllowlist(string $source): array
{
    $tokens = [];
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $tokens[] = $token;
    }

    $declarations = testIntegrityClassDeclarations($tokens, 'ResidentStateRule');
    if (count($declarations) !== 1) {
        throw new RuntimeException(sprintf('ResidentStateRule 类声明必须恰好一处，实际 %d 处', count($declarations)));
    }
    [$open, $close] = testIntegrityClassBodyRange($tokens, $declarations[0], 'ResidentStateRule');

    // 只看类体直接成员（depth 1）：方法签名、方法体、闭包内的同名文本都在
    // 更深一层，不会误认为常量声明。
    $candidates = [];
    $depth = 1;
    for ($i = $open + 1; $i < $close; $i++) {
        $token = $tokens[$i];
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ($token === '}') {
            $depth--;
            continue;
        }
        if ($depth !== 1 || !is_array($token) || $token[0] !== T_STRING || $token[1] !== 'ALLOWLIST') {
            continue;
        }
        if (($tokens[$i + 1] ?? null) !== '=') {
            continue;
        }
        $before = $tokens[$i - 1] ?? null;
        if (!is_array($before) || $before[0] !== T_CONST) {
            throw new RuntimeException('ResidentStateRule 内 ALLOWLIST 赋值不是常量声明，结构无法确定');
        }
        $candidates[] = $i;
    }
    if (count($candidates) !== 1) {
        throw new RuntimeException(sprintf('ResidentStateRule::ALLOWLIST 常量声明必须恰好一处，实际 %d 处', count($candidates)));
    }

    $index = $candidates[0] + 2;
    $allowlist = testIntegrityParseArrayLiteral($tokens, $index);
    // 数组字面量之后只允许语句结束：array_merge、+ 合并、拼接或任何尾随
    // 表达式都可能藏进扫描不到的豁免条目，一律 fail-closed 拒绝。
    if (($tokens[$index] ?? null) !== ';') {
        throw new RuntimeException('ResidentStateRule::ALLOWLIST 必须是单一字面量数组，禁止合并、拼接或其他尾随表达式');
    }

    $entries = [];
    foreach ($allowlist as $class => $properties) {
        if (!is_array($properties)) {
            throw new RuntimeException('ResidentStateRule::ALLOWLIST 类条目必须是属性数组');
        }
        foreach ($properties as $property => $reason) {
            $entries[] = $class . '::$' . $property;
        }
    }
    sort($entries, SORT_STRING);
    return $entries;
}

/** @return array<string,int> */
function testIntegrityListCounts(array $entries): array
{
    $counts = [];
    foreach ($entries as $entry) {
        $counts[$entry] = ($counts[$entry] ?? 0) + 1;
    }
    ksort($counts, SORT_STRING);
    return $counts;
}

/** @return array<string,int> */
function testIntegrityParseTypephpAllow(string $content): array
{
    $entries = [];
    foreach (explode("\n", $content) as $raw) {
        $entry = trim(explode('#', $raw, 2)[0]);
        if ($entry !== '') {
            $entries[] = $entry;
        }
    }
    return testIntegrityListCounts($entries);
}

function testIntegrityGitRead(string $root, string $ref, string $path): ?string
{
    $spec = $ref . ':' . $path;
    $check = [];
    $status = 1;
    exec('git -C ' . escapeshellarg($root) . ' cat-file -e ' . escapeshellarg($spec) . ' 2>/dev/null', $check, $status);
    if ($status !== 0) {
        return null;
    }
    $content = shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg($spec) . ' 2>/dev/null');
    if (is_string($content)) {
        return $content;
    }
    // shell_exec 对零字节标准输出返回 null；cat-file 已确认 blob 存在，空输出就是空文件。
    return '';
}

/** @return list<string> */
function testIntegrityGitIntegrationFiles(string $root, string $ref): array
{
    $output = shell_exec('git -C ' . escapeshellarg($root) . ' ls-tree -r --name-only '
        . escapeshellarg($ref) . ' -- ' . escapeshellarg(TEST_INTEGRITY_INTEGRATION_DIR) . ' '
        . escapeshellarg('server/tests/Integration') . ' 2>/dev/null');
    if (!is_string($output)) {
        return [];
    }
    $files = [];
    foreach (explode("\n", trim($output)) as $path) {
        if ($path !== '' && str_ends_with($path, '.php')) {
            $files[] = $path;
        }
    }
    sort($files, SORT_STRING);
    return $files;
}

/** @return array<string,int> */
function testIntegrityScanRef(string $root, string $ref): array
{
    $occurrences = [];
    foreach (testIntegrityGitIntegrationFiles($root, $ref) as $path) {
        $code = testIntegrityGitRead($root, $ref, $path);
        if ($code === null) {
            throw new RuntimeException('读取对照版本失败：' . $path);
        }
        foreach (testIntegrityScanCode($code, $path) as $occurrence) {
            $occurrences[] = $occurrence;
        }
    }
    return testIntegrityCounts($occurrences);
}

/** @param list<string> $argv */
function testIntegrityOption(array $argv, string $name): ?string
{
    foreach ($argv as $index => $arg) {
        if ($arg === $name && isset($argv[$index + 1])) {
            return $argv[$index + 1];
        }
    }
    return null;
}

/** @param list<string> $argv */
function testIntegrityMain(array $argv): int
{
    $root = dirname(__DIR__);
    $base = testIntegrityOption($argv, '--base')
        ?? getenv('TEST_INTEGRITY_BASE')
        ?: getenv('PRE_MERGE_BASE')
        ?: 'origin/main';
    $baselinePath = testIntegrityOption($argv, '--baseline') ?? $root . '/' . TEST_INTEGRITY_BASELINE;
    $allowExemptionGrowth = in_array('--allow-exemption-growth', $argv, true);

    $failures = [];
    try {
        $currentCounts = testIntegrityCounts(testIntegrityScanTree($root));
        $baselineContent = file_get_contents($baselinePath);
        if ($baselineContent === false) {
            $failures[] = '基线缺失：' . TEST_INTEGRITY_BASELINE;
            $baselineCounts = [];
        } else {
            $baselineCounts = testIntegrityParseBaseline($baselineContent, TEST_INTEGRITY_BASELINE);
        }
        foreach (testIntegrityUnregistered($currentCounts, $baselineCounts) as $item) {
            $failures[] = sprintf('集成测试新增未登记违规 %s（当前 %d，基线 %d）', $item['key'], $item['current'], $item['baseline']);
        }

        if (!is_string($base) || $base === '') {
            $failures[] = '缺少对照分支';
        } else {
            $baseCounts = testIntegrityScanRef($root, $base);
            foreach (testIntegrityGrowth($currentCounts, $baseCounts) as $item) {
                $failures[] = sprintf('集成测试违规相对 %s 净增 %s（%d -> %d）', $base, $item['key'], $item['base'], $item['current']);
            }

            $baseBaseline = testIntegrityGitRead($root, $base, TEST_INTEGRITY_BASELINE);
            if ($baseBaseline === null) {
                echo "INFO\t测试完整性基线首次登记，增长部分随本 PR 人审\n";
            } else {
                foreach (testIntegrityGrowth($baselineCounts, testIntegrityParseBaseline($baseBaseline, $base . ':' . TEST_INTEGRITY_BASELINE)) as $item) {
                    $failures[] = sprintf('测试完整性基线净增 %s（%d -> %d）', $item['key'], $item['base'], $item['current']);
                }
            }

            $residentFile = $root . '/' . TEST_INTEGRITY_RESIDENT_RULE;
            $residentSource = file_get_contents($residentFile);
            $baseResidentSource = testIntegrityGitRead($root, $base, TEST_INTEGRITY_RESIDENT_RULE)
                ?? testIntegrityGitRead($root, $base, 'server/phpstan/ResidentStateRule.php');
            if ($residentSource === false || $baseResidentSource === null) {
                $failures[] = '无法读取 ResidentStateRule 当前或对照版本';
            } else {
                $residentGrowth = testIntegrityGrowth(
                    testIntegrityListCounts(testIntegrityParseResidentAllowlist($residentSource)),
                    testIntegrityListCounts(testIntegrityParseResidentAllowlist($baseResidentSource)),
                );
                foreach ($residentGrowth as $item) {
                    $failures[] = sprintf('ResidentStateRule 豁免净增 %s（%d -> %d）', $item['key'], $item['base'], $item['current']);
                }
            }

            $typephpContent = file_get_contents($root . '/' . TEST_INTEGRITY_TYPEPHP_ALLOW);
            $baseTypephpContent = testIntegrityGitRead($root, $base, TEST_INTEGRITY_TYPEPHP_ALLOW);
            if ($typephpContent === false || $baseTypephpContent === null) {
                $failures[] = '无法读取 typephp-allow 当前或对照版本';
            } else {
                foreach (testIntegrityGrowth(testIntegrityParseTypephpAllow($typephpContent), testIntegrityParseTypephpAllow($baseTypephpContent)) as $item) {
                    $failures[] = sprintf('typephp-allow 豁免净增 %s（%d -> %d）', $item['key'], $item['base'], $item['current']);
                }
            }
        }
    } catch (RuntimeException $exception) {
        $failures[] = $exception->getMessage();
    }

    $exemptionGrowth = array_filter($failures, static fn (string $line): bool => str_contains($line, '豁免净增'));
    if ($allowExemptionGrowth && $exemptionGrowth !== []) {
        $failures = array_values(array_filter($failures, static fn (string $line): bool => !str_contains($line, '豁免净增')));
        echo "WARN\t显式审定标志已启用，放行静态豁免净增\n";
    }

    printf("计数\t集成违规=%d\t基线=%d\n", array_sum($currentCounts ?? []), array_sum($baselineCounts ?? []));
    foreach ($failures as $failure) {
        echo 'FAIL\t' . $failure . "\n";
    }
    if ($failures !== []) {
        return 1;
    }
    echo "PASS\t测试完整性与静态豁免只减不增\n";
    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(testIntegrityMain(array_slice($_SERVER['argv'], 1)));
}
