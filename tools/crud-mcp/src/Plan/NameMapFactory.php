<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 显式单复数词典与命名风格归一器。
 */
final readonly class NameMapFactory
{
    /** @var array<string, string> */
    private const array IRREGULAR = [
        'category' => 'categories',
        'status' => 'statuses',
        'person' => 'people',
        'child' => 'children',
        'man' => 'men',
        'woman' => 'women',
        'foot' => 'feet',
        'tooth' => 'teeth',
        'mouse' => 'mice',
        'goose' => 'geese',
        'ox' => 'oxen',
        'leaf' => 'leaves',
        'life' => 'lives',
        'knife' => 'knives',
        'wife' => 'wives',
    ];

    /** @var list<string> */
    private const array UNCOUNTABLE = ['news', 'series', 'species'];

    /**
     * @param array<string, mixed> $spec
     */
    public function create(array $spec): NameMap
    {
        $module = $this->snake($this->required($spec, 'module'));
        $resource = $this->snake($this->required($spec, 'resource'));
        $singular = isset($spec['singular']) && is_string($spec['singular'])
            ? $this->snake($spec['singular'])
            : $resource;
        $plural = isset($spec['plural']) && is_string($spec['plural'])
            ? $this->snake($spec['plural'])
            : $this->pluralize($singular);

        if ($singular === $plural && !in_array($this->lastWord($singular), self::UNCOUNTABLE, true)) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '资源单复数不能相同，需显式给出不规则复数',
                ['resource' => $resource, 'singular' => $singular],
            );
        }

        $singularPascal = $this->pascal($singular);
        $pluralPascal = $this->pascal($plural);
        $singularKebab = str_replace('_', '-', $singular);
        $pluralKebab = str_replace('_', '-', $plural);
        $tableModule = str_replace('_', '', $module);

        $modulePascal = $this->pascal($module);

        return new NameMap(
            module: $module,
            modulePascal: $modulePascal,
            moduleCamel: lcfirst($modulePascal),
            moduleKebab: str_replace('_', '-', $module),
            resource: $resource,
            singularSnake: $singular,
            pluralSnake: $plural,
            singularPascal: $singularPascal,
            pluralPascal: $pluralPascal,
            singularCamel: lcfirst($singularPascal),
            pluralCamel: lcfirst($pluralPascal),
            singularKebab: $singularKebab,
            pluralKebab: $pluralKebab,
            tableName: 'sand_' . $tableModule . '_' . $singular,
            apiPath: '/api/admin/v1/' . $pluralKebab,
            permissionBase: $module . ':' . $singularKebab,
            constantBase: strtoupper($module . '_' . $singular),
        );
    }

    public function snake(string $value): string
    {
        $spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', trim($value));
        $lower = strtolower((string) $spaced);
        $clean = (string) preg_replace('/[^a-z0-9]+/', '_', $lower);
        $clean = trim((string) preg_replace('/_+/', '_', $clean), '_');
        if ($clean === '' || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $clean) !== 1) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '名称必须能归一为小写蛇形',
                ['value' => $value],
            );
        }

        return $clean;
    }

    public function pluralize(string $snake): string
    {
        $parts = explode('_', $snake);
        $last = array_pop($parts);
        if ($last === '') {
            return $snake;
        }
        if (in_array($last, self::UNCOUNTABLE, true)) {
            $pluralLast = $last;
        } elseif (isset(self::IRREGULAR[$last])) {
            $pluralLast = self::IRREGULAR[$last];
        } elseif (preg_match('/[^aeiou]y$/', $last) === 1) {
            $pluralLast = substr($last, 0, -1) . 'ies';
        } elseif (preg_match('/(s|x|z|ch|sh)$/', $last) === 1) {
            $pluralLast = $last . 'es';
        } else {
            $pluralLast = $last . 's';
        }
        $parts[] = $pluralLast;

        return implode('_', $parts);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function required(array $spec, string $key): string
    {
        $value = $spec[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '规格缺少必需的字符串字段',
                ['field' => $key],
            );
        }

        return $value;
    }

    private function pascal(string $snake): string
    {
        $words = explode('_', $snake);
        $result = '';
        foreach ($words as $word) {
            $result .= ucfirst($word);
        }

        return $result;
    }

    private function lastWord(string $snake): string
    {
        $parts = explode('_', $snake);

        return (string) end($parts);
    }
}
