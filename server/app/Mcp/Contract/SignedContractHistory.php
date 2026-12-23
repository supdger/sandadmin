<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;
use SodiumException;

/**
 * 带 Ed25519 签名与逐文件摘要校验的只读发布历史目录。
 *
 * 目录形状：history.manifest.json + modules/<module_id>/<sequence>-<schema_version>.json。
 * 签名清单覆盖每个模块的完整发布链；加载时校验签名、连续序号、版本单调递增、文件摘要、
 * 文件内容与清单一致性，以及目录中没有多出来的历史文件。任一条件失败都按历史损坏拒绝。
 */
final class SignedContractHistory implements PublishedContractHistoryInterface
{
    public const FORMAT = 'sandadmin-mcp-published-contract-history/v1';

    private const MODULE_ID_PATTERN = '/\A[a-z][a-z0-9_]{1,63}\z/';
    private const VERSION_PATTERN = '/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/';
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

    /** @var array<string, array<string, mixed>> */
    private readonly array $latestDocuments;

    public function __construct(string $rootDirectory, string $verifyKey)
    {
        if (strlen($verifyKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('发布历史验签公钥长度不正确');
        }
        $root = realpath($rootDirectory);
        if ($root === false || !is_dir($root)) {
            throw self::corrupted('可信发布历史目录不存在或不可读');
        }

        $manifest = self::readJsonObjectFile($root . '/history.manifest.json', '可信发布历史清单缺失或不是合法 JSON 对象');
        self::assertExactKeys($manifest, ['format', 'modules', 'signature'], '可信发布历史清单');
        if (($manifest['format'] ?? null) !== self::FORMAT) {
            throw self::corrupted('可信发布历史清单格式不受支持');
        }
        $signatureValue = $manifest['signature'] ?? null;
        if (!is_string($signatureValue)) {
            throw self::corrupted('可信发布历史清单缺少签名');
        }
        $signature = base64_decode($signatureValue, true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw self::corrupted('可信发布历史清单签名编码无效');
        }

        $payload = $manifest;
        unset($payload['signature']);
        try {
            $signatureValid = sodium_crypto_sign_verify_detached($signature, self::canonicalJson($payload), $verifyKey);
        } catch (SodiumException) {
            $signatureValid = false;
        }
        if (!$signatureValid) {
            throw self::corrupted('可信发布历史清单签名校验失败');
        }

        $modules = $manifest['modules'] ?? null;
        if (!is_array($modules) || !array_is_list($modules)) {
            throw self::corrupted('可信发布历史清单 modules 必须是数组');
        }
        $this->latestDocuments = self::loadLatestDocuments($root, $modules);
    }

    public function latestPublished(string $moduleId): ?array
    {
        return $this->latestDocuments[$moduleId] ?? null;
    }

    /**
     * 生成签名前使用的确定性 JSON 字节；发布端和验签端必须使用同一规范化结果。
     *
     * @param array<string, mixed> $payload
     */
    public static function canonicalJson(array $payload): string
    {
        return self::canonicalValue($payload);
    }

    /**
     * @param list<mixed> $modules
     * @return array<string, array<string, mixed>>
     */
    private static function loadLatestDocuments(string $root, array $modules): array
    {
        $expectedModuleDirectories = [];
        $latestDocuments = [];
        $previousModuleId = null;
        foreach ($modules as $moduleEntry) {
            if (!is_array($moduleEntry) || array_is_list($moduleEntry)) {
                throw self::corrupted('可信发布历史模块条目必须是对象');
            }
            $moduleEntry = self::stringKeyedArray($moduleEntry);
            self::assertExactKeys($moduleEntry, ['module_id', 'entries'], '可信发布历史模块条目');
            $moduleId = $moduleEntry['module_id'] ?? null;
            if (!is_string($moduleId) || preg_match(self::MODULE_ID_PATTERN, $moduleId) !== 1) {
                throw self::corrupted('可信发布历史含有非法模块标识');
            }
            if (isset($expectedModuleDirectories[$moduleId])) {
                throw self::corrupted('可信发布历史模块标识重复');
            }
            if ($previousModuleId !== null && strcmp($moduleId, $previousModuleId) <= 0) {
                throw self::corrupted('可信发布历史模块清单未按模块标识排序');
            }
            $expectedModuleDirectories[$moduleId] = true;
            $latestDocuments[$moduleId] = self::loadModuleHistory($root, $moduleId, $moduleEntry['entries'] ?? null);
            $previousModuleId = $moduleId;
        }
        self::assertModuleDirectories($root . '/modules', $expectedModuleDirectories);

        return $latestDocuments;
    }

    /**
     * @param array<string, true> $expectedModuleDirectories
     */
    private static function assertModuleDirectories(string $modulesRoot, array $expectedModuleDirectories): void
    {
        if (!is_dir($modulesRoot) || is_link($modulesRoot)) {
            if ($expectedModuleDirectories !== []) {
                throw self::corrupted('可信发布历史 modules 目录缺失或不是普通目录');
            }
            return;
        }
        $entries = scandir($modulesRoot);
        if ($entries === false) {
            throw self::corrupted('可信发布历史 modules 目录不可读');
        }
        $presentDirectories = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!isset($expectedModuleDirectories[$entry])) {
                throw self::corrupted('可信发布历史含有清单外模块目录');
            }
            if (!is_dir($modulesRoot . '/' . $entry) || is_link($modulesRoot . '/' . $entry)) {
                throw self::corrupted('可信发布历史模块目录形态无效');
            }
            $presentDirectories[$entry] = true;
        }
        if (count($presentDirectories) !== count($expectedModuleDirectories)) {
            throw self::corrupted('可信发布历史模块目录缺失');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadModuleHistory(string $root, string $moduleId, mixed $entries): array
    {
        if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
            throw self::corrupted('模块发布历史 entries 必须是非空数组');
        }

        $directory = $root . '/modules/' . $moduleId;
        if (!is_dir($directory) || is_link($directory)) {
            throw self::corrupted('模块发布历史目录缺失或不是普通目录');
        }

        $expectedFiles = [];
        $latestDocument = null;
        $previousVersion = null;
        foreach ($entries as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw self::corrupted('模块发布历史条目必须是对象');
            }
            $entry = self::stringKeyedArray($entry);
            self::assertExactKeys($entry, ['sequence', 'schema_version', 'sha256'], '模块发布历史条目');
            $sequence = $entry['sequence'] ?? null;
            if (!is_int($sequence) || $sequence !== $index + 1) {
                throw self::corrupted('模块发布历史序号缺失、回退或断档');
            }
            $schemaVersion = $entry['schema_version'] ?? null;
            if (!is_string($schemaVersion) || preg_match(self::VERSION_PATTERN, $schemaVersion) !== 1) {
                throw self::corrupted('模块发布历史版本号无效');
            }
            if ($previousVersion !== null && version_compare($schemaVersion, $previousVersion, '<=')) {
                throw self::corrupted('模块发布历史版本回退或乱序');
            }
            $sha256 = $entry['sha256'] ?? null;
            if (!is_string($sha256) || preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
                throw self::corrupted('模块发布历史文件摘要无效');
            }

            $fileName = (string) $sequence . '-' . $schemaVersion . '.json';
            $expectedFiles[$fileName] = true;
            $path = $directory . '/' . $fileName;
            if (!is_file($path) || is_link($path)) {
                throw self::corrupted('模块发布历史文件缺失或不是普通文件');
            }
            $bytes = file_get_contents($path);
            if ($bytes === false || !hash_equals($sha256, hash('sha256', $bytes))) {
                throw self::corrupted('模块发布历史文件摘要校验失败');
            }
            $document = self::decodeJsonObject($bytes, '模块发布历史文件不是合法 JSON 对象');
            if (($document['module_id'] ?? null) !== $moduleId || ($document['schema_version'] ?? null) !== $schemaVersion) {
                throw self::corrupted('模块发布历史文件内容与签名清单不一致');
            }

            $latestDocument = $document;
            $previousVersion = $schemaVersion;
        }
        self::assertHistoryFiles($directory, $expectedFiles);

        return $latestDocument;
    }

    /**
     * @param array<string, true> $expectedFiles
     */
    private static function assertHistoryFiles(string $directory, array $expectedFiles): void
    {
        $entries = scandir($directory);
        if ($entries === false) {
            throw self::corrupted('模块发布历史目录不可读');
        }
        $presentFiles = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!isset($expectedFiles[$entry])) {
                throw self::corrupted('模块发布历史目录含有清单外文件');
            }
            if (!is_file($directory . '/' . $entry) || is_link($directory . '/' . $entry)) {
                throw self::corrupted('模块发布历史文件形态无效');
            }
            $presentFiles[$entry] = true;
        }
        if (count($presentFiles) !== count($expectedFiles)) {
            throw self::corrupted('模块发布历史文件缺失');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJsonObjectFile(string $path, string $error): array
    {
        if (!is_file($path) || is_link($path)) {
            throw self::corrupted($error);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw self::corrupted($error);
        }

        return self::decodeJsonObject($bytes, $error);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonObject(string $bytes, string $error): array
    {
        $decoded = json_decode($bytes, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw self::corrupted($error);
        }

        return self::stringKeyedArray($decoded);
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $expectedKeys
     */
    private static function assertExactKeys(array $data, array $expectedKeys, string $label): void
    {
        if (count($data) !== count($expectedKeys)) {
            throw self::corrupted($label . '属性数量不正确');
        }
        foreach ($expectedKeys as $key) {
            if (!array_key_exists($key, $data)) {
                throw self::corrupted($label . '缺少必需属性');
            }
        }
    }

    private static function canonicalValue(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $items = [];
                foreach ($value as $item) {
                    $items[] = self::canonicalValue($item);
                }

                return '[' . implode(',', $items) . ']';
            }

            $object = [];
            foreach ($value as $key => $item) {
                $object[(string) $key] = $item;
            }
            ksort($object, SORT_STRING);
            $pairs = [];
            foreach ($object as $key => $item) {
                $encodedKey = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($encodedKey)) {
                    throw new InvalidArgumentException('签名载荷含有无法规范化的对象键');
                }
                $pairs[] = $encodedKey . ':' . self::canonicalValue($item);
            }

            return '{' . implode(',', $pairs) . '}';
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new InvalidArgumentException('签名载荷含有无法规范化 JSON 的值');
        }

        return $encoded;
    }

    private static function corrupted(string $reason): PublishedContractHistoryException
    {
        return new PublishedContractHistoryException($reason);
    }
}
