<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PluginPackageManifest;

require_once dirname(__DIR__, 7) . '/tests/catalog/lib/CatalogValidator.php';

/** 目录发行条目与宿主安装闸 manifest 对同一兼容边界必须得出同一放行结论。 */
final class CatalogManifestParityTest extends TestCase
{
    #[DataProvider('compatibilityCases')]
    public function testCatalogAndHostManifestReachSameDecision(
        ?string $kernelMin,
        ?string $kernelMax,
        string $requiresRange,
        bool $expectedValid,
    ): void {
        $version = $this->releaseVersion($kernelMin, $kernelMax, ['sand-ai' => $requiresRange]);
        $catalog = $this->catalogWithRelease($version);
        $validator = new \CatalogValidator($this->catalogSchemaFile(), $this->trustKeyIds());
        $catalogResult = $validator->validateCatalog($catalog);
        $catalogValid = $catalogResult['errors'] === [];

        $manifestResult = PluginPackageManifest::parse($this->manifestJsonFromRelease($version));
        $manifestValid = $manifestResult['manifest'] !== null;

        self::assertSame($expectedValid, $catalogValid, '目录校验结论：' . implode('；', $catalogResult['errors']));
        self::assertSame($expectedValid, $manifestValid, '宿主 manifest 结论：' . implode('；', $manifestResult['problems']));
        self::assertSame($catalogValid, $manifestValid);
    }

    /** @return iterable<string, array{?string, ?string, string, bool}> */
    public static function compatibilityCases(): iterable
    {
        yield '正例：同主版本闭区间' => ['1.0.0', '1.9.9', '1.0.0,1.9.9', true];
        yield '正例：省略内核上限按同主版本向上兼容' => ['1.0.0', null, '1.0.0,1.9.9', true];
        yield '正例：依赖单下限按同主版本向上兼容' => ['1.0.0', '1.9.9', '1.0.0', true];
        yield '反例：内核区间颠倒' => ['1.9.9', '1.0.0', '1.0.0,1.9.9', false];
        yield '反例：内核区间跨主版本' => ['1.0.0', '2.0.0', '1.0.0,1.9.9', false];
        yield '反例：依赖仍用比较器范围' => ['1.0.0', '1.9.9', '>=1.0.0 <2.0.0', false];
        yield '反例：依赖区间颠倒' => ['1.0.0', '1.9.9', '1.9.9,1.0.0', false];
        yield '反例：依赖区间跨主版本' => ['1.0.0', '1.9.9', '1.0.0,2.9.9', false];
    }

    /**
     * @param array<string, mixed> $version
     * @return array<string, mixed>
     */
    private function catalogWithRelease(array $version): array
    {
        return [
            'schema_version' => '1.0.0',
            'contract' => [
                'status' => 'frozen_n00',
                'catalog_format' => 'sandadmin.plugin-catalog/1',
                'kernel_api_version' => '1.0.0',
                'manifest_contract_version' => '1.0.0',
                'updated_time' => '2026-12-21T00:00:00Z',
                'revision' => 1,
            ],
            'distribution' => [
                'trusted_sources' => [[
                    'id' => 'github-release',
                    'type' => 'github_release',
                    'host' => 'github.com',
                    'download_url_template' => 'https://github.com/{repository}/releases/download/{release_tag}/{file_name}',
                ]],
                'signature' => [
                    'required' => true,
                    'algorithm' => 'ed25519',
                    'detached' => true,
                    'key_source' => 'kernel_compiled_keyring',
                    'trusted_key_ids' => [$this->trustKeyIds()[0]],
                ],
            ],
            'database_policy' => [
                'supported_drivers' => ['pgsql', 'mysql'],
                'minimum_versions' => ['pgsql' => '15.0', 'mysql' => '8.4'],
            ],
            'retirement_policy' => [
                'deprecated_marker' => 'deprecated 表示仍在目录中提供但不再推荐新装；已安装实例可继续使用并收到升级或替换建议。',
                'retired_marker' => 'retired 表示停止对新安装开放，仅保留历史元数据用于已安装实例识别、升级决策和迁移指引。',
                'installed_data_rule' => '退役或下线不删除任何业务数据、迁移账本、权限授权历史或审计记录；清理只能走独立离线维护流程。',
                'notice_required' => '凡标记 deprecated 或 retired 的条目必须提供普通管理员可直接阅读的原因、影响和下一步建议，不得只给错误码。',
            ],
            'plugins' => [
                $this->plugin('sand-iam', 'supdger/sand-iam', $version),
                $this->plugin('sand-ai', 'supdger/sand-ai', $this->releaseVersion('1.0.0', '1.9.9', null, 'supdger/sand-ai')),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $version
     * @return array<string, mixed>
     */
    private function plugin(string $slug, string $repository, array $version): array
    {
        return [
            'slug' => $slug,
            'display_name' => $slug . ' 测试插件',
            'summary' => '目录与宿主兼容边界对照测试插件。',
            'license' => 'MIT',
            'publisher' => [
                'name' => 'supdger',
                'repository' => $repository,
                'homepage' => 'https://github.com/' . $repository,
            ],
            'lifecycle' => 'active',
            'versions' => [$version],
        ];
    }

    /**
     * @param array<string, string>|null $requires
     * @return array<string, mixed>
     */
    private function releaseVersion(?string $kernelMin, ?string $kernelMax, ?array $requires, string $repository = 'supdger/sand-iam'): array
    {
        $kernelApi = [];
        if ($kernelMin !== null) {
            $kernelApi['min'] = $kernelMin;
        }
        if ($kernelMax !== null) {
            $kernelApi['max'] = $kernelMax;
        }
        $version = [
            'version' => '1.0.0',
            'release_tag' => 'v1.0.0',
            'release_time' => '2026-12-01T00:00:00Z',
            'artifact' => [
                'file_name' => 'sand-iam-1.0.0.zip',
                'download_url' => 'https://github.com/' . $repository . '/releases/download/v1.0.0/sand-iam-1.0.0.zip',
                'sha256' => 'e7a26ffabc962ab08531abe768418e6fb5fad9c6a91812f844e71cc0a2f2b0b1',
                'size_bytes' => 1024000,
                'signature' => [
                    'algorithm' => 'ed25519',
                    'key_id' => $this->trustKeyIds()[0],
                    'signature_url' => 'https://github.com/' . $repository . '/releases/download/v1.0.0/sand-iam-1.0.0.zip.sig',
                    'signature_sha256' => '1d0b24fe2e2ce5d00a2ef8af32f3fbd961cfe5d178c549bdeab96d47f6ce2783',
                ],
                'sbom' => [
                    'file_name' => 'sand-iam-1.0.0.cdx.json',
                    'download_url' => 'https://github.com/' . $repository . '/releases/download/v1.0.0/sand-iam-1.0.0.cdx.json',
                    'sha256' => '1c659d0e863721b46272b8eb9f83c4e3f6857214c7e81f9beb63ccc9c2fc4317',
                ],
            ],
            'kernel_api' => $kernelApi,
            'database_requirements' => [
                'pgsql' => $this->databaseRequirement('15.0'),
                'mysql' => $this->databaseRequirement('8.4'),
            ],
            'unsupported_database_notices' => new \JsonEmptyObject(),
            'notes' => '目录与宿主兼容边界对照测试发行条目。',
        ];
        if ($requires !== null) {
            $version['requires'] = $requires;
        }

        return $version;
    }

    /** @return array<string, mixed> */
    private function databaseRequirement(string $minVersion): array
    {
        return [
            'min_version' => $minVersion,
            'extensions' => [
                'required' => [],
                'optional' => [],
            ],
        ];
    }

    /** @param array<string, mixed> $version */
    private function manifestJsonFromRelease(array $version): string
    {
        $kernelApi = $version['kernel_api'];
        self::assertIsArray($kernelApi);
        $databaseRequirements = $version['database_requirements'];
        self::assertIsArray($databaseRequirements);
        $manifest = [
            'app' => 'sand-iam',
            'version' => $version['version'],
            'databases' => array_keys($databaseRequirements),
        ];
        if (array_key_exists('min', $kernelApi)) {
            $manifest['kernel_api_min'] = $kernelApi['min'];
        }
        if (array_key_exists('max', $kernelApi)) {
            $manifest['kernel_api_max'] = $kernelApi['max'];
        }
        if (array_key_exists('requires', $version)) {
            $manifest['requires'] = $version['requires'];
        }
        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);

        return $json;
    }

    private function catalogSchemaFile(): string
    {
        return dirname(__DIR__, 7) . '/docs/contracts/catalog.schema.json';
    }

    /** @return list<string> */
    private function trustKeyIds(): array
    {
        $file = dirname(__DIR__, 4) . '/config/package-trust-test-keys.json';
        $raw = file_get_contents($file);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        $keys = $decoded['keys'] ?? [];
        self::assertIsArray($keys);
        $ids = [];
        foreach ($keys as $key) {
            if (is_array($key) && isset($key['kid']) && is_string($key['kid'])) {
                $ids[] = $key['kid'];
            }
        }
        $ids = array_values(array_unique($ids));
        self::assertNotEmpty($ids);

        return $ids;
    }
}
