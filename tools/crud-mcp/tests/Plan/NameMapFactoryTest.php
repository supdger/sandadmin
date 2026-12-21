<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Plan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Plan\NameMapFactory;

final class NameMapFactoryTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public static function names(): array
    {
        return [
            'multi_word' => ['system', 'mcp_server', 'mcp_servers', 'mcpServer', 'mcpServers', 'sand_system_mcp_server'],
            'category' => ['system', 'category', 'categories', 'category', 'categories', 'sand_system_category'],
            'status' => ['system', 'status', 'statuses', 'status', 'statuses', 'sand_system_status'],
            'person' => ['system', 'person', 'people', 'person', 'people', 'sand_system_person'],
            'overlap_child' => ['system', 'post_category', 'post_categories', 'postCategory', 'postCategories', 'sand_system_post_category'],
        ];
    }

    #[DataProvider('names')]
    public function testNameMap(
        string $module,
        string $resource,
        string $pluralSnake,
        string $singularCamel,
        string $pluralCamel,
        string $table,
    ): void {
        $map = new NameMapFactory()->create(['module' => $module, 'resource' => $resource]);

        self::assertSame($pluralSnake, $map->pluralSnake);
        self::assertSame($singularCamel, $map->singularCamel);
        self::assertSame($pluralCamel, $map->pluralCamel);
        self::assertSame($table, $map->tableName);
        self::assertSame('/api/admin/v1/' . str_replace('_', '-', $pluralSnake), $map->apiPath);
    }

    public function testOverlappingResourceKeepsFullLastWordPlural(): void
    {
        $post = new NameMapFactory()->create(['module' => 'system', 'resource' => 'post']);
        $child = new NameMapFactory()->create(['module' => 'system', 'resource' => 'post_category']);

        self::assertSame('posts', $post->pluralSnake);
        self::assertSame('post_categories', $child->pluralSnake);
        self::assertNotSame($post->apiPath, $child->apiPath);
    }
}
