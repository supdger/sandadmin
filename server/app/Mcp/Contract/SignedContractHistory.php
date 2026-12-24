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
 * 签名清单覆盖每个模块的完整发布链，并与独立最新检查点绑定。加载时逐份校验原始 JSON、
 * 所有相邻版本演进、文件摘要与完整目录；读取时重新核对检查点，拒绝已过期的缓存快照。
 * v2 新增必填 sequence；旧清单升级必须重新签名，并经独立可信来源登记检查点，
 * 禁止以待校验的历史目录自举检查点。
 */
final class SignedContractHistory implements PublishedContractHistoryInterface
{
    public const FORMAT = 'sandadmin-mcp-published-contract-history/v2';

    private const MODULE_ID_PATTERN = '/\A[a-z][a-z0-9_]{1,63}\z/';
    private const VERSION_PATTERN = '/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/';
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

    /** @var array<string, array<string, mixed>> */
    private readonly array $latestDocuments;

    private readonly int $sequence;

    private readonly string $sha256;

    public function __construct(
        string $rootDirectory,
        string $verifyKey,
        private readonly TrustedHistoryCheckpointInterface $checkpoint,
    ) {
        if (strlen($verifyKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('发布历史验签公钥长度不正确');
        }
        $root = realpath($rootDirectory);
        if ($root === false || !is_dir($root)) {
            throw self::corrupted('可信发布历史目录不存在或不可读');
        }

        $manifest = self::readJsonObjectFile($root . '/history.manifest.json', '可信发布历史清单缺失或不是合法 JSON 对象');
        self::assertExactKeys($manifest, ['format', 'sequence', 'modules', 'signature'], '可信发布历史清单');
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
        $payloadBytes = self::canonicalJson($payload);
        try {
            $signatureValid = sodium_crypto_sign_verify_detached($signature, $payloadBytes, $verifyKey);
        } catch (SodiumException) {
            $signatureValid = false;
        }
        if (!$signatureValid) {
            throw self::corrupted('可信发布历史清单签名校验失败');
        }
        $sequence = $manifest['sequence'] ?? null;
        if (!is_int($sequence) || $sequence < 0) {
            throw self::corrupted('可信发布历史清单 sequence 必须是非负整数');
        }
        $this->sequence = $sequence;
        $this->sha256 = hash('sha256', $payloadBytes);
        $this->assertCurrentCheckpoint();

        $modules = $manifest['modules'] ?? null;
        if (!is_array($modules) || !array_is_list($modules)) {
            throw self::corrupted('可信发布历史清单 modules 必须是数组');
        }
        $this->latestDocuments = self::loadLatestDocuments($root, $modules, $sequence, new BlueprintValidator());
        $this->assertCurrentCheckpoint();
    }

    public function latestPublished(string $moduleId): ?array
    {
        $this->assertCurrentCheckpoint();

        return $this->latestDocuments[$moduleId] ?? null;
    }

    private function assertCurrentCheckpoint(): void
    {
        $checkpoint = $this->checkpoint->latestCheckpoint();
        self::assertExactKeys($checkpoint, ['sequence', 'sha256'], '独立最新发布历史检查点');
        $sequence = $checkpoint['sequence'] ?? null;
        $sha256 = $checkpoint['sha256'] ?? null;
        if (!is_int($sequence) || $sequence < 0 || !is_string($sha256) || preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
            throw self::corrupted('独立最新发布历史检查点格式无效');
        }
        if ($sequence !== $this->sequence || !hash_equals($sha256, $this->sha256)) {
            throw self::corrupted('发布历史快照与独立最新检查点不一致，拒绝旧快照或回滚');
        }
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
    private static function loadLatestDocuments(
        string $root,
        array $modules,
        int $sequence,
        BlueprintValidator $validator,
    ): array {
        $expectedModuleDirectories = [];
        $latestDocuments = [];
        $previousModuleId = null;
        $entryCount = 0;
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
            $entries = $moduleEntry['entries'] ?? null;
            if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
                throw self::corrupted('模块发布历史 entries 必须是非空数组');
            }
            $entryCount += count($entries);
            $latestDocuments[$moduleId] = self::loadModuleHistory($root, $moduleId, $entries, $validator);
            $previousModuleId = $moduleId;
        }
        if ($entryCount !== $sequence) {
            throw self::corrupted('发布历史清单 sequence 与完整历史条目总数不一致');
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
     * @param non-empty-list<mixed> $entries
     * @return array<string, mixed>
     */
    private static function loadModuleHistory(
        string $root,
        string $moduleId,
        array $entries,
        BlueprintValidator $validator,
    ): array {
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
            if ($index === 0 && $schemaVersion !== '1.0.0') {
                throw self::corrupted('模块发布历史首版必须是 1.0.0');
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
            self::assertValidBlueprint($validator->validateJson($bytes), '模块发布历史原始契约预检失败');
            $document = self::decodeJsonObject($bytes, '模块发布历史文件不是合法 JSON 对象');
            if (($document['module_id'] ?? null) !== $moduleId || ($document['schema_version'] ?? null) !== $schemaVersion) {
                throw self::corrupted('模块发布历史文件内容与签名清单不一致');
            }
            if ($latestDocument !== null) {
                self::assertValidBlueprint(
                    $validator->validateEvolution($latestDocument, $document),
                    '模块发布历史相邻版本演进校验失败',
                );
            }

            $latestDocument = $document;
            $previousVersion = $schemaVersion;
        }
        self::assertHistoryFiles($directory, $expectedFiles);

        return $latestDocument;
    }

    /** @param list<ValidationError> $errors */
    private static function assertValidBlueprint(array $errors, string $prefix): void
    {
        if ($errors === []) {
            return;
        }
        $details = [];
        foreach (array_slice($errors, 0, 5) as $error) {
            $details[] = $error->code . '@' . $error->jsonPath . '：' . $error->reason;
        }

        throw self::corrupted($prefix . '：' . implode('；', $details));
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
