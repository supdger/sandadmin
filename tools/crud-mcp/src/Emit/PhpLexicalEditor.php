<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * PHP token_get_all 符号分类、词法定位、单偏移替换与残留检查。
 */
final readonly class PhpLexicalEditor
{
    public function replaceOnce(string $source, string $symbol, string $replacement): string
    {
        return $this->replaceSymbol($source, $symbol, $replacement, null);
    }

    public function replaceAt(string $source, string $symbol, string $replacement, int $occurrence): string
    {
        return $this->replaceSymbol($source, $symbol, $replacement, $occurrence);
    }

    /**
     * @return list<array{kind: string, text: string, start: int, end: int, line: int}>
     */
    public function scan(string $source, string $symbol): array
    {
        if ($symbol === '') {
            $this->reject('查找符号不能为空', []);
        }
        $tokens = token_get_all($source);
        $hits = [];
        $offset = 0;
        foreach ($tokens as $token) {
            if (is_string($token)) {
                $offset += strlen($token);
                continue;
            }
            [$id, $text, $line] = $token;
            $length = strlen($text);
            $hit = $this->match($id, $text, $symbol);
            if ($hit !== null) {
                $hits[] = [
                    'kind' => $hit['kind'],
                    'text' => $hit['text'],
                    'start' => $offset + $hit['shift'],
                    'end' => $offset + $hit['shift'] + strlen($hit['text']),
                    'line' => $line,
                ];
            }
            $offset += $length;
        }

        return $hits;
    }

    private function replaceSymbol(string $source, string $symbol, string $replacement, ?int $occurrence): string
    {
        if ($symbol === $replacement) {
            $this->reject('替换前后内容相同，拒绝空操作', ['symbol' => $symbol]);
        }
        $hits = $this->scan($source, $symbol);
        if ($hits === []) {
            $this->reject('词法扫描未找到目标符号', ['symbol' => $symbol]);
        }
        if ($occurrence === null && count($hits) !== 1) {
            $this->reject('目标符号出现多次，必须显式指定第几次出现', [
                'symbol' => $symbol,
                'count' => count($hits),
            ]);
        }
        $index = $occurrence === null ? 0 : $occurrence - 1;
        if ($index < 0 || !isset($hits[$index])) {
            $this->reject('指定符号出现次序不存在', [
                'symbol' => $symbol,
                'occurrence' => $occurrence,
                'count' => count($hits),
            ]);
        }

        $hit = $hits[$index];
        $output = substr($source, 0, $hit['start']) . $replacement . substr($source, $hit['end']);
        $this->assertResidual($source, $output, $symbol, $occurrence === null ? 0 : count($hits) - 1);

        return $output;
    }

    private function assertResidual(string $source, string $output, string $symbol, int $allowed): void
    {
        $after = $this->scan($output, $symbol);
        if (count($after) !== $allowed) {
            $this->reject('替换后目标符号残留数量不符合预期', [
                'symbol' => $symbol,
                'expected' => $allowed,
                'actual' => count($after),
                'source_bytes' => strlen($source),
                'updated_bytes' => strlen($output),
            ]);
        }
    }


    public function insertIntoClass(string $source, string $class, string $text, string $guard): string
    {
        if ($guard !== '' && $this->hasGuard($source, $guard)) {
            return $source;
        }
        $tokens = token_get_all($source);
        $offset = 0;
        $classEnd = -1;
        $depth = 0;
        $inClass = false;
        $seenClass = false;
        foreach ($tokens as $index => $token) {
            $textToken = is_string($token) ? $token : $token[1];
            if (is_array($token) && $token[0] === T_STRING && $token[1] === $class) {
                for ($before = $index - 1; $before >= 0; $before--) {
                    $prior = $tokens[$before];
                    if (is_array($prior) && in_array($prior[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    if (is_array($prior) && $prior[0] === T_CLASS) {
                        $seenClass = true;
                    }
                    break;
                }
            }
            if ($seenClass && $textToken === '{') {
                $depth++;
                $inClass = true;
            } elseif ($inClass && $textToken === '}') {
                $depth--;
                if ($depth === 0) {
                    $classEnd = $offset;
                    break;
                }
            }
            $offset += strlen($textToken);
        }
        if ($classEnd < 0) {
            $this->reject('PHP 类词法边界不存在，拒绝盲目拼接', ['class' => $class]);
        }
        $output = substr($source, 0, $classEnd) . $text . substr($source, $classEnd);
        if ($guard !== '' && !$this->hasGuard($output, $guard)) {
            $this->reject('PHP 词法插入后目标片段缺失', ['class' => $class]);
        }

        return $output;
    }

    private function hasGuard(string $source, string $guard): bool
    {
        $needle = $this->significantTokens(token_get_all("<?php " . $guard));
        if ($needle === []) {
            return false;
        }
        $haystack = $this->significantTokens(token_get_all($source));
        $limit = count($haystack) - count($needle);
        for ($index = 0; $index <= $limit; $index++) {
            $same = true;
            foreach ($needle as $step => $part) {
                if (($haystack[$index + $step] ?? null) !== $part) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return list<string>
     */
    private function significantTokens(array $tokens): array
    {
        $result = [];
        foreach ($tokens as $token) {
            if (is_string($token)) {
                $result[] = 'char:' . $token;
                continue;
            }
            if (in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $result[] = 'token:' . $token[0] . ':' . $token[1];
        }

        return $result;
    }

    /**
     * @return array{kind: string, text: string, shift: int}|null
     */
    private function match(int $id, string $text, string $symbol): ?array
    {
        if ($id === T_STRING && $text === $symbol) {
            return ['kind' => 'identifier', 'text' => $text, 'shift' => 0];
        }
        if ($id === T_VARIABLE && ltrim($text, '$') === ltrim($symbol, '$')) {
            return ['kind' => 'variable', 'text' => $text, 'shift' => 0];
        }
        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            if ($text === $symbol) {
                return ['kind' => 'quoted_string', 'text' => $text, 'shift' => 0];
            }
            $quote = substr($text, 0, 1);
            if (($quote === "'" || $quote === '"') && substr($text, 1, -1) === $symbol) {
                return ['kind' => 'string_content', 'text' => $symbol, 'shift' => 1];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function reject(string $message, array $context): never
    {
        throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, $message, $context);
    }
}
