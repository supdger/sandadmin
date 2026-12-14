<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold;

use InvalidArgumentException;

final readonly class PluginDefinition
{
    private const MAX_TABLE_LENGTH = 53;

    /**
     * @param list<string> $databases
     */
    public function __construct(
        public string $app,
        public string $stem,
        public string $namespace,
        public string $title,
        public string $resource,
        public string $resourceClass,
        public string $resourcePlural,
        public string $table,
        public string $permissionDomain,
        public array $databases,
    ) {
    }

    /** @param list<string> $databases */
    public static function make(string $app, string $title, string $resource = 'record', array $databases = ['pgsql', 'mysql']): self
    {
        $app = trim($app);
        if (preg_match('/^sand-[a-z0-9]+(?:-[a-z0-9]+)*$/', $app) !== 1) {
            throw new InvalidArgumentException('插件标识必须是 sand- 开头的连字符小写，例如 sand-oa');
        }
        if (preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/', $resource) !== 1) {
            throw new InvalidArgumentException('资源名必须是小写蛇形单数，例如 record 或 leave_request');
        }
        $title = trim($title);
        if ($title === '') {
            throw new InvalidArgumentException('插件中文名不能为空');
        }
        $titleLength = preg_match_all('/./us', $title);
        if ($titleLength === false) {
            throw new InvalidArgumentException('插件中文名必须是合法 UTF-8');
        }
        if ($titleLength > 80 || strpbrk($title, "\"'\\") !== false || preg_match('/[\x00-\x1F\x7F]/', $title) === 1) {
            throw new InvalidArgumentException('插件中文名不能超过 80 字，且不能包含引号、反斜杠或控制字符');
        }
        $stem = substr($app, 5);
        $namespace = 'Sand' . self::pascal($stem);
        $resourceClass = self::pascal($resource);
        $resourcePlural = self::pluralPath($resource);
        sort($databases, SORT_STRING);
        $databases = array_values(array_unique($databases));
        foreach ($databases as $database) {
            if (!in_array($database, ['mysql', 'pgsql'], true)) {
                throw new InvalidArgumentException('数据库只支持 pgsql 与 mysql');
            }
        }
        if ($databases === []) {
            throw new InvalidArgumentException('至少声明一种数据库');
        }

        $table = 'sand_' . str_replace('-', '_', $stem) . '_' . $resource;
        if (strlen($table) > self::MAX_TABLE_LENGTH) {
            throw new InvalidArgumentException('插件名与资源名组合后的表名过长，索引名会超过数据库 63 字符上限');
        }

        return new self(
            $app,
            $stem,
            $namespace,
            $title,
            $resource,
            $resourceClass,
            $resourcePlural,
            $table,
            'sand_' . str_replace('-', '_', $stem),
            $databases,
        );
    }

    private static function pluralPath(string $resource): string
    {
        $parts = explode('_', $resource);
        $last = array_pop($parts);
        $parts[] = self::pluralWord($last);

        return implode('-', $parts);
    }

    private static function pluralWord(string $word): string
    {
        if (preg_match('/(s|x|z|ch|sh)$/', $word) === 1) {
            return $word . 'es';
        }
        if (preg_match('/[^aeiou]y$/', $word) === 1) {
            return substr($word, 0, -1) . 'ies';
        }

        return $word . 's';
    }

    private static function pascal(string $slug): string
    {
        $parts = preg_split('/[-_]/', $slug) ?: [];
        $words = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $words[] = ucfirst($part);
            }
        }

        return implode('', $words);
    }
}
