<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件发行包供应链校验（D02 / P0-14 / N06）：
 * - 包 SHA-256 摘要核验；
 * - CycloneDX 1.5+ SBOM（sbom.cdx.json）解析与非空占位校验；
 * - Composer lockfile（composer.lock）解析与非空占位校验。
 * 全程内存只读校验，不抛异常，所有拒绝路径零副作用。
 */
final class PackageSupplyChain
{
    public const MIN_SBOM_SPEC_VERSION = '1.5';

    /**
     * 校验安装包文件的 SHA-256 摘要，返回实际摘要与问题列表。
     *
     * @return array{ok: bool, actual: ?string, problems: list<string>}
     */
    public static function verifyDigest(string $file, string $expectedSha256): array
    {
        if (!is_file($file)) {
            return ['ok' => false, 'actual' => null, 'problems' => [PackageText::message('supply_file_missing', ['file' => $file])]];
        }
        $normalizedExpected = strtolower(trim($expectedSha256));
        if (preg_match('/^[a-f0-9]{64}$/', $normalizedExpected) !== 1) {
            return ['ok' => false, 'actual' => null, 'problems' => [PackageText::message('supply_sha256_format_invalid')]];
        }
        $computed = hash_file('sha256', $file);
        if (!is_string($computed)) {
            return ['ok' => false, 'actual' => null, 'problems' => [PackageText::message('supply_sha256_unreadable')]];
        }
        if (!hash_equals($normalizedExpected, $computed)) {
            return ['ok' => false, 'actual' => $computed, 'problems' => [PackageText::message('supply_sha256_mismatch')]];
        }

        return ['ok' => true, 'actual' => $computed, 'problems' => []];
    }

    /**
     * 校验 CycloneDX SBOM（sbom.cdx.json），拒绝空文件占位、非法 JSON 及低于 1.5 的规范版本。
     *
     * @return array{ok: bool, spec_version: ?string, component_count: int, problems: list<string>}
     */
    public static function validateSbom(string $rawJson): array
    {
        if (trim($rawJson) === '') {
            return ['ok' => false, 'spec_version' => null, 'component_count' => 0, 'problems' => [PackageText::message('supply_sbom_empty')]];
        }
        $data = json_decode($rawJson, true);
        if (!is_array($data) || array_is_list($data)) {
            return ['ok' => false, 'spec_version' => null, 'component_count' => 0, 'problems' => [PackageText::message('supply_sbom_invalid_json')]];
        }

        $problems = [];
        $bomFormat = $data['bomFormat'] ?? null;
        if ($bomFormat !== 'CycloneDX') {
            $problems[] = PackageText::message('supply_sbom_bad_format');
        }

        $specVersion = $data['specVersion'] ?? null;
        if (!is_string($specVersion) || !PluginDatabaseRequirement::validVersion($specVersion)) {
            $problems[] = PackageText::message('supply_sbom_bad_spec');
            $specVersion = null;
        } elseif (PluginDatabaseRequirement::compareVersions($specVersion, self::MIN_SBOM_SPEC_VERSION) < 0) {
            $problems[] = PackageText::message('supply_sbom_spec_too_old', [
                'min' => self::MIN_SBOM_SPEC_VERSION,
                'actual' => $specVersion,
            ]);
        }

        $version = $data['version'] ?? null;
        if (!is_int($version) || $version < 1) {
            $problems[] = PackageText::message('supply_sbom_bad_version');
        }

        $metadata = $data['metadata'] ?? null;
        if (!is_array($metadata) || array_is_list($metadata)) {
            $problems[] = PackageText::message('supply_sbom_metadata_missing');
        } else {
            $component = $metadata['component'] ?? null;
            if (!is_array($component) || array_is_list($component) || !is_string($component['name'] ?? null) || trim($component['name']) === '') {
                $problems[] = PackageText::message('supply_sbom_component_name_missing');
            }
        }

        $components = $data['components'] ?? null;
        $componentCount = 0;
        if (!is_array($components) || !array_is_list($components)) {
            $problems[] = PackageText::message('supply_sbom_components_invalid');
        } else {
            foreach ($components as $index => $entry) {
                if (!is_array($entry) || array_is_list($entry)
                    || !is_string($entry['name'] ?? null) || trim($entry['name']) === ''
                    || !is_string($entry['type'] ?? null) || trim($entry['type']) === '') {
                    $problems[] = PackageText::message('supply_sbom_component_item_invalid', ['index' => (string) $index]);
                    continue;
                }
                $componentCount++;
            }
        }

        if ($problems !== []) {
            return ['ok' => false, 'spec_version' => $specVersion, 'component_count' => $componentCount, 'problems' => $problems];
        }

        return ['ok' => true, 'spec_version' => $specVersion, 'component_count' => $componentCount, 'problems' => []];
    }

    /**
     * 校验 Composer lockfile（composer.lock），无第三方依赖时也必须为合法结构，禁止空占位。
     *
     * @return array{ok: bool, package_count: int, content_hash: ?string, problems: list<string>}
     */
    public static function validateComposerLock(string $rawJson): array
    {
        if (trim($rawJson) === '') {
            return ['ok' => false, 'package_count' => 0, 'content_hash' => null, 'problems' => [PackageText::message('supply_lock_empty')]];
        }
        $data = json_decode($rawJson, true);
        if (!is_array($data) || array_is_list($data)) {
            return ['ok' => false, 'package_count' => 0, 'content_hash' => null, 'problems' => [PackageText::message('supply_lock_invalid_json')]];
        }

        $problems = [];
        $contentHash = $data['content-hash'] ?? null;
        if (!is_string($contentHash) || preg_match('/^[a-f0-9]{32,64}$/i', $contentHash) !== 1) {
            $problems[] = PackageText::message('supply_lock_hash_missing');
            $contentHash = null;
        }

        $packages = $data['packages'] ?? null;
        $packageCount = 0;
        if (!is_array($packages) || !array_is_list($packages)) {
            $problems[] = PackageText::message('supply_lock_packages_invalid');
        } else {
            foreach ($packages as $index => $pkg) {
                if (!is_array($pkg) || array_is_list($pkg)
                    || !is_string($pkg['name'] ?? null) || trim($pkg['name']) === ''
                    || !is_string($pkg['version'] ?? null) || trim($pkg['version']) === '') {
                    $problems[] = PackageText::message('supply_lock_package_item_invalid', ['index' => (string) $index]);
                    continue;
                }
                $packageCount++;
            }
        }

        $packagesDev = $data['packages-dev'] ?? [];
        if (!is_array($packagesDev) || !array_is_list($packagesDev)) {
            $problems[] = PackageText::message('supply_lock_packages_dev_invalid');
        }

        if ($problems !== []) {
            return ['ok' => false, 'package_count' => $packageCount, 'content_hash' => $contentHash, 'problems' => $problems];
        }

        return ['ok' => true, 'package_count' => $packageCount, 'content_hash' => $contentHash, 'problems' => []];
    }
}
