<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Http;

/**
 * 出网 TLS 校验禁用写法扫描（R61）：静态识别 verify=false、
 * VERIFYPEER=0/false、VERIFYHOST=0/1/false；统一入口不开放关闭证书校验。
 */
final class TlsVerificationScanner
{
    private const SCAN_DIRS = ['src', 'app', 'config', 'support'];

    /**
     * 扫描 server 根下的宿主源码与配置。
     * @return array{files: int, findings: list<array{file: string, line: int, rule: string, detail: string}>}
     */
    public static function scan(string $root): array
    {
        $files = [];
        foreach (self::SCAN_DIRS as $dir) {
            $base = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        $findings = [];
        foreach ($files as $path) {
            $code = file_get_contents($path);
            if ($code === false) {
                continue;
            }
            $relative = substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1);
            foreach (self::scanCode($code) as $hit) {
                $hit['file'] = $relative;
                $findings[] = $hit;
            }
        }

        return ['files' => count($files), 'findings' => $findings];
    }

    /**
     * 扫描一份 PHP 源码；返回不带 file 字段的命中表，便于单测逐条断言。
     * @return list<array{line: int, rule: string, detail: string}>
     */
    public static function scanCode(string $code): array
    {
        /** @var array<int, array{0:int,1:string,2:int}|string> $tokens */
        $tokens = token_get_all($code);
        $hits = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $name = self::optionName($tokens[$index]);
            if ($name === null) {
                continue;
            }
            $line = is_array($tokens[$index]) ? $tokens[$index][2] : 0;
            if ($name === 'verify') {
                $value = self::assignedScalar($tokens, $index);
                if (in_array($value, ['false', '0', '0.0'], true)) {
                    $hits[] = self::hit($line, 'verify 关闭证书校验', 'verify=false/0 会同时关闭证书链与主机名校验');
                }
                continue;
            }
            if ($name === 'CURLOPT_SSL_VERIFYPEER') {
                $value = self::assignedScalar($tokens, $index);
                if (in_array($value, ['false', '0', '0.0'], true)) {
                    $hits[] = self::hit($line, 'VERIFYPEER 关闭证书链校验', 'CURLOPT_SSL_VERIFYPEER 必须保持 true');
                }
                continue;
            }
            if ($name === 'CURLOPT_SSL_VERIFYHOST') {
                $value = self::assignedScalar($tokens, $index);
                if (in_array($value, ['false', '0', '0.0', '1', '1.0'], true)) {
                    $hits[] = self::hit($line, 'VERIFYHOST 未强制主机名校验', 'CURLOPT_SSL_VERIFYHOST 必须为 2，0/1 都不满足主机名校验');
                }
            }
        }

        return $hits;
    }

    /** @return array{line: int, rule: string, detail: string} */
    private static function hit(int $line, string $rule, string $detail): array
    {
        return ['line' => $line, 'rule' => $rule, 'detail' => $detail];
    }

    /**
     * 取出 option 名称；带引号的数组键按去引号后的文本归一。
     *
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function optionName(array|string $token): ?string
    {
        if (!is_array($token)) {
            return null;
        }
        if (!in_array($token[0], [T_STRING, T_CONSTANT_ENCAPSED_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            return null;
        }
        $text = $token[1];
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING && strlen($text) >= 2) {
            $text = substr($text, 1, -1);
        }
        $text = ltrim($text, '\\');

        return in_array($text, ['verify', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST'], true) ? $text : null;
    }

    /**
     * option 后面静态写死的标量值。覆盖三种写法：
     * ['verify' => false]、curl_setopt(..., OPTION, false)、$options['verify'] = false。
     *
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     */
    private static function assignedScalar(array $tokens, int $index): ?string
    {
        $operatorIndex = self::nextMeaningful($tokens, $index + 1);
        if (($tokens[$operatorIndex] ?? null) === ']') {
            $operatorIndex = self::nextMeaningful($tokens, $operatorIndex + 1);
        }
        $operator = $tokens[$operatorIndex] ?? null;
        $isAssignment = $operator === '='
            || $operator === ','
            || (is_array($operator) && $operator[0] === T_DOUBLE_ARROW);
        if (!$isAssignment) {
            return null;
        }

        $valueIndex = self::nextMeaningful($tokens, $operatorIndex + 1);
        $value = $tokens[$valueIndex] ?? null;
        if (!is_array($value)) {
            return null;
        }
        if ($value[0] === T_STRING) {
            return strtolower($value[1]);
        }
        if (in_array($value[0], [T_LNUMBER, T_DNUMBER], true)) {
            return strtolower($value[1]);
        }

        return null;
    }

    /**
     * @param array<int, array{0:int,1:string,2:int}|string> $tokens
     */
    private static function nextMeaningful(array $tokens, int $index): int
    {
        $count = count($tokens);
        for ($cursor = $index; $cursor < $count; $cursor++) {
            $token = $tokens[$cursor];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $cursor;
        }

        return $count;
    }
}
