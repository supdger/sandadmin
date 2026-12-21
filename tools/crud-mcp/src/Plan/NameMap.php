<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

/**
 * CRUD 资源全部派生名的不可变映射。
 */
final readonly class NameMap
{
    public function __construct(
        public string $module,
        public string $modulePascal,
        public string $moduleCamel,
        public string $moduleKebab,
        public string $resource,
        public string $singularSnake,
        public string $pluralSnake,
        public string $singularPascal,
        public string $pluralPascal,
        public string $singularCamel,
        public string $pluralCamel,
        public string $singularKebab,
        public string $pluralKebab,
        public string $tableName,
        public string $apiPath,
        public string $permissionBase,
        public string $constantBase,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'module' => $this->module,
            'module_pascal' => $this->modulePascal,
            'module_camel' => $this->moduleCamel,
            'module_kebab' => $this->moduleKebab,
            'resource' => $this->resource,
            'singular_snake' => $this->singularSnake,
            'plural_snake' => $this->pluralSnake,
            'singular_pascal' => $this->singularPascal,
            'plural_pascal' => $this->pluralPascal,
            'singular_camel' => $this->singularCamel,
            'plural_camel' => $this->pluralCamel,
            'singular_kebab' => $this->singularKebab,
            'plural_kebab' => $this->pluralKebab,
            'table_name' => $this->tableName,
            'api_path' => $this->apiPath,
            'permission_base' => $this->permissionBase,
            'constant_base' => $this->constantBase,
        ];
    }
}
