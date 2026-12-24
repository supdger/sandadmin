<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 装配代次开关：宿主 config/plugin/sandadmin/assembly.php 逐键覆盖内核默认值。
 *
 * 开关决定后续 PHP 能否加载，因此只解析字面量、不执行文件；出现函数调用、
 * 常量或未知键一律拒启，环境变量也就无从改写它。
 */
final readonly class AssemblySwitch
{
    private const KEYS = ['enabled', 'root', 'active_release', 'active_path'];

    private function __construct(
        public ?bool $enabled,
        public ?string $root,
        public ?string $activeRelease,
        public ?string $activePath,
    ) {
    }

    public static function read(string $hostRoot, string $kernelRoot): self
    {
        $values = [];
        foreach ([$kernelRoot . '/config/assembly.php', $hostRoot . '/config/plugin/sandadmin/assembly.php'] as $file) {
            if (is_file($file) || is_link($file)) {
                $values = array_replace($values, self::parse($file));
            }
        }
        $enabled = $values['enabled'] ?? null;

        return new self(
            enabled: is_bool($enabled) ? $enabled : null,
            root: self::text($values, 'root'),
            activeRelease: self::text($values, 'active_release'),
            activePath: self::text($values, 'active_path'),
        );
    }

    /** @param array<string, bool|string|null> $values */
    private static function text(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, bool|string|null> */
    private static function parse(string $file): array
    {
        $code = is_readable($file) ? file_get_contents($file) : false;
        if (!is_string($code)) {
            throw KernelLocationException::invalidAssembly($file, '装配开关文件不可读');
        }
        $texts = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            if (!$token->isIgnorable()) {
                $texts[] = $token->text;
            }
        }
        if (array_slice($texts, 0, 6) === ['declare', '(', 'strict_types', '=', '1', ')']) {
            $texts = array_slice($texts, 7);
        }
        if (array_slice($texts, 0, 2) !== ['return', '['] || array_slice($texts, -2) !== [']', ';']) {
            throw self::notLiteral($file);
        }

        $values = [];
        $entries = array_slice($texts, 2, -2);
        for ($i = 0, $count = count($entries); $i < $count; $i += 4) {
            $key = self::literal($entries[$i], $file);
            if (
                !is_string($key)
                || !in_array($key, self::KEYS, true)
                || array_key_exists($key, $values)
                || ($entries[$i + 1] ?? null) !== '=>'
                || !isset($entries[$i + 2])
                || ($entries[$i + 3] ?? ',') !== ','
            ) {
                throw self::notLiteral($file);
            }
            $value = self::literal($entries[$i + 2], $file);
            if ($key === 'enabled' ? !is_bool($value) : is_bool($value)) {
                throw KernelLocationException::invalidAssembly($file, '装配开关取值类型非法：' . $key);
            }
            $values[$key] = $value;
        }

        return $values;
    }

    private static function literal(string $text, string $file): bool|string|null
    {
        $keyword = strtolower($text);
        if ($keyword === 'true' || $keyword === 'false') {
            return $keyword === 'true';
        }
        if ($keyword === 'null') {
            return null;
        }
        if (preg_match("/^'([^'\\\\]*)'$/", $text, $match) !== 1) {
            throw self::notLiteral($file);
        }

        return trim($match[1]);
    }

    private static function notLiteral(string $file): KernelLocationException
    {
        return KernelLocationException::invalidAssembly(
            $file,
            '装配开关只允许 return 字面量数组，键限 ' . implode('、', self::KEYS),
        );
    }
}
