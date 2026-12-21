<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Emit\ContractEmitter;
use Sandadmin\CrudMcp\Plan\SpecNormalizer;
use Symfony\Component\Yaml\Yaml;

final class ContractEmitterTest extends TestCase
{
    public function testCreateBlockIsStructuredDeterministicAndDoesNotTouchOverlap(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'post_category',
            'title' => "岗位'分类",
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'big_count', 'type' => 'bigint', 'nullable' => true],
            ],
        ])->toArray();
        $source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/planner/minimal-contract.yaml');
        $emitter = new ContractEmitter();
        $first = $emitter->apply($source, $spec, 'create');
        $second = $emitter->apply($source, $spec, 'create');

        self::assertSame($first, $second);
        self::assertStringContainsString('  /api/admin/v1/posts:', $first);
        self::assertStringContainsString('  /api/admin/v1/post-categories:', $first);
        self::assertStringContainsString("title: '岗位''分类'", $first);
        self::assertStringContainsString("x-wire-type: 'bigint-string'", $first);
        $parsed = Yaml::parse($first);
        self::assertIsArray($parsed);
        $paths = $parsed['paths'] ?? [];
        self::assertIsArray($paths);
        self::assertArrayHasKey('/api/admin/v1/post-categories', $paths);
        self::assertArrayHasKey('/api/admin/v1/posts', $paths);
    }


    public function testExtendAddsOnlyMissingFieldsToStoreAndUpdateBodies(): void
    {
        $baseSpec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'post',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ])->toArray();
        $source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/planner/minimal-contract.yaml');
        // 先造出带 operationId 的既有资源契约，再模拟它缺少 sort 字段。
        $source = str_replace('  /api/admin/v1/posts:', '  /api/admin/v1/posts-old:', $source);
        $created = new ContractEmitter()->apply($source, $baseSpec, 'create');
        $extendSpec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'post',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'sort', 'type' => 'integer', 'default' => 0],
            ],
        ])->toArray();
        $extendSpec['missing_fields'] = ['sort'];

        $output = new ContractEmitter()->apply($created, $extendSpec, 'extend');
        self::assertSame(2, substr_count($output, '                sort: {type: integer'));
        self::assertSame(2, substr_count($output, 'required: [version, name, sort]') + substr_count($output, 'required: [name, sort]'));
        $parsed = Yaml::parse($output);
        self::assertIsArray($parsed);
    }

    public function testExtendKeepsExistingContractUnchanged(): void
    {
        $spec = new SpecNormalizer()->normalize([
            'module' => 'system',
            'resource' => 'post',
            'fields' => [['name' => 'name', 'type' => 'string']],
        ])->toArray();
        $source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/planner/minimal-contract.yaml');

        self::assertSame($source, new ContractEmitter()->apply($source, $spec, 'extend'));
    }
}
