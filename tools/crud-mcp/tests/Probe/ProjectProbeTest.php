<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Probe;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Probe\ProjectProbe;

final class ProjectProbeTest extends TestCase
{
    public function testInspectsRealHostShapeReadonly(): void
    {
        $root = dirname(__DIR__, 4);
        $before = $this->hashFiles($root);
        $profile = new ProjectProbe()->inspect($root);
        $after = $this->hashFiles($root);

        self::assertSame($before, $after);
        self::assertSame($root, $profile->repoRoot);
        self::assertSame('server/plugin/sandadmin', $profile->backendRoot);
        self::assertSame('admin-web', $profile->frontendRoot);
        self::assertSame('contract/openapi.yaml', $profile->contractPath);
        self::assertContains('present:contract/openapi.yaml', $profile->capabilities);
        self::assertContains('id_strategy:valid', $profile->capabilities);
        self::assertContains('crud_sample:post', $profile->capabilities);
        self::assertContains('crud_sample:announcement', $profile->capabilities);
        self::assertContains('confidence:high', $profile->capabilities);
        self::assertContains('server/plugin/sandadmin/database/migrations/mysql/0040_add_ai_knowledge_chunk_org_collection_index.sql', $profile->publishedMigrations);
    }

    /**
     * @return array<string, string>
     */
    private function hashFiles(string $root): array
    {
        $paths = [
            'contract/openapi.yaml',
            'server/plugin/sandadmin/database/id-strategy.json',
            'admin-web/src/routes/index.tsx',
            'admin-web/src/i18n/i18n.ts',
        ];
        $hashes = [];
        foreach ($paths as $path) {
            $hash = hash_file('sha256', $root . '/' . $path);
            self::assertIsString($hash);
            $hashes[$path] = $hash;
        }

        return $hashes;
    }
}
