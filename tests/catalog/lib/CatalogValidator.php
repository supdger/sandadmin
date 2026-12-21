<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/JsonSchemaValidator.php';

/** catalog.json 的 schema + N00 语义校验。 */
final class CatalogValidator
{
    private const RESERVED_IDENTIFIERS = [
        'system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel', 'plugin', 'plugins',
        'default', 'pgsql', 'mysql', 'public', 'admin', 'api', 'setup', 'health', 'auth',
        'mcp', 'security', 'lifecycle',
    ];

    public function __construct(private readonly string $schemaFile)
    {
    }

    /** @return array{data: array<string,mixed>|null, errors: list<string>} */
    public function validateFile(string $file): array
    {
        $json = file_get_contents($file);
        if ($json === false) {
            return ['data' => null, 'errors' => ['无法读取文件']];
        }

        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return ['data' => null, 'errors' => ['JSON 语法错误：' . $exception->getMessage()]];
        }
        $data = $this->convertDecodedJson($decoded);
        if (!is_array($data)) {
            return ['data' => null, 'errors' => ['顶层必须是 JSON object']];
        }

        try {
            $schema = json_decode((string) file_get_contents($this->schemaFile), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return ['data' => null, 'errors' => ['schema JSON 语法错误：' . $exception->getMessage()]];
        }

        $errors = (new JsonSchemaValidator())->validate($data, $schema);
        array_push($errors, ...$this->validateSemantics($data));

        return ['data' => $data, 'errors' => array_values(array_unique($errors))];
    }

    /** 保留空 object 与空 array 的差异，避免 PHP 关联数组解码歧义。 */
    private function convertDecodedJson(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if ($properties === []) {
                return new JsonEmptyObject();
            }
            $converted = [];
            foreach ($properties as $key => $child) {
                $converted[$key] = $this->convertDecodedJson($child);
            }

            return $converted;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $child): mixed => $this->convertDecodedJson($child), $value);
        }

        return $value;
    }

    /** @param array<string,mixed> $catalog @return list<string> */
    private function validateSemantics(array $catalog): array
    {
        $errors = [];
        if (!isset($catalog['plugins']) || !is_array($catalog['plugins'])) {
            return $errors;
        }
        $plugins = $catalog['plugins'];
        $slugs = [];
        foreach ($plugins as $index => $plugin) {
            if (!is_array($plugin) || !isset($plugin['slug']) || !is_string($plugin['slug'])) {
                continue;
            }
            $slug = $plugin['slug'];
            if (isset($slugs[$slug])) {
                $errors[] = 'plugins[' . $index . '].slug 插件 slug 重复：' . $slug;
            }
            $slugs[$slug] = true;
        }

        $trustedKeyIds = $catalog['distribution']['signature']['trusted_key_ids'] ?? [];
        if (!is_array($trustedKeyIds)) {
            $trustedKeyIds = [];
        }
        $trustedKeyLookup = array_fill_keys($trustedKeyIds, true);
        if ($plugins !== [] && $trustedKeyIds === []) {
            $errors[] = 'distribution.signature.trusted_key_ids 有插件条目时必须登记至少一个可信公钥标识';
        }

        foreach ($plugins as $pluginIndex => $plugin) {
            if (!is_array($plugin) || !isset($plugin['slug'], $plugin['lifecycle']) || !is_string($plugin['slug']) || !is_string($plugin['lifecycle'])) {
                continue;
            }
            $path = 'plugins[' . $pluginIndex . ']';
            $slug = $plugin['slug'];
            $stem = str_replace('-', '_', $slug);
            if (in_array($slug, self::RESERVED_IDENTIFIERS, true) || in_array($stem, self::RESERVED_IDENTIFIERS, true)) {
                $errors[] = $path . '.slug 命中保留字：' . $slug;
            }

            $lifecycle = $plugin['lifecycle'];
            if ($lifecycle === 'active' && array_key_exists('retirement', $plugin)) {
                $errors[] = $path . '.retirement active 插件不得携带退役字段';
            }
            if ($lifecycle !== 'active' && !array_key_exists('retirement', $plugin)) {
                $errors[] = $path . '.retirement deprecated/retired 插件必须携带退役说明';
            }
            if (isset($plugin['retirement']['replacement'])) {
                $replacement = $plugin['retirement']['replacement'];
                if ($replacement === $slug) {
                    $errors[] = $path . '.retirement.replacement 不能指向自身';
                } elseif ($replacement !== null && !isset($slugs[$replacement])) {
                    $errors[] = $path . '.retirement.replacement 指向目录中不存在的插件：' . $replacement;
                }
            }

            $seenVersions = [];
            $seenTags = [];
            if (!isset($plugin['versions']) || !is_array($plugin['versions'])) {
                continue;
            }
            foreach ($plugin['versions'] as $versionIndex => $version) {
                if (!is_array($version) || !isset($version['version'], $version['release_tag'])) {
                    continue;
                }
                $versionPath = $path . '.versions[' . $versionIndex . ']';
                if (isset($seenVersions[$version['version']])) {
                    $errors[] = $versionPath . '.version 版本号重复：' . $version['version'];
                }
                $seenVersions[$version['version']] = true;
                if (isset($seenTags[$version['release_tag']])) {
                    $errors[] = $versionPath . '.release_tag 标签重复：' . $version['release_tag'];
                }
                $seenTags[$version['release_tag']] = true;

                array_push($errors, ...$this->validateVersion($catalog, $plugin, $version, $versionPath, $trustedKeyLookup, $slugs));
            }
        }

        return $errors;
    }

    /**
     * @param array<string,mixed> $catalog
     * @param array<string,mixed> $plugin
     * @param array<string,mixed> $version
     * @param array<string,bool> $trustedKeyLookup
     * @param array<string,bool> $knownSlugs
     * @return list<string>
     */
    private function validateVersion(array $catalog, array $plugin, array $version, string $path, array $trustedKeyLookup, array $knownSlugs): array
    {
        $errors = [];

        if (!isset($version['kernel_api'], $version['database_requirements'], $version['unsupported_database_notices'], $version['artifact'])
            || !is_array($version['kernel_api'])
            || !is_array($version['database_requirements'])
            || !is_array($version['artifact'])
            || !isset($version['kernel_api']['min'])
        ) {
            return $errors;
        }

        $kernelMin = $version['kernel_api']['min'];
        $kernelMax = $version['kernel_api']['max'] ?? null;
        if ($this->compareVersions($kernelMin, $catalog['contract']['kernel_api_version']) > 0) {
            $errors[] = $path . '.kernel_api.min 高于目录对齐的内核 API 版本';
        }
        if ((int) explode('.', $kernelMin)[0] !== (int) explode('.', $catalog['contract']['kernel_api_version'])[0]) {
            $errors[] = $path . '.kernel_api.min 与目录内核 API 不在同一主版本';
        }
        if ($kernelMax !== null && $this->compareVersions($kernelMin, $kernelMax) > 0) {
            $errors[] = $path . '.kernel_api.min 不能高于 kernel_api.max';
        }

        $requirements = $version['database_requirements'];
        $supportedDrivers = $catalog['database_policy']['supported_drivers'];
        foreach (array_keys($requirements) as $driver) {
            if (!in_array($driver, $supportedDrivers, true)) {
                $errors[] = $path . '.database_requirements 含非法数据库声明：' . $driver;
                continue;
            }
            $min = $requirements[$driver]['min_version'];
            $floor = $catalog['database_policy']['minimum_versions'][$driver];
            if ($this->compareVersions($min, $floor) < 0) {
                $errors[] = $path . '.database_requirements.' . $driver . '.min_version 低于宿主底线 ' . $floor;
            }
        }

        $notices = $version['unsupported_database_notices'] instanceof JsonEmptyObject ? [] : $version['unsupported_database_notices'];
        if (!is_array($notices)) {
            return $errors;
        }
        foreach ($supportedDrivers as $driver) {
            $supported = array_key_exists($driver, $requirements);
            $hasNotice = array_key_exists($driver, $notices);
            if (!$supported && !$hasNotice) {
                $errors[] = $path . '.unsupported_database_notices 缺少 ' . $driver . ' 不兼容提示';
            }
            if ($supported && $hasNotice) {
                $errors[] = $path . '.unsupported_database_notices 不得给已支持的 ' . $driver . ' 写不兼容提示';
            }
        }

        if (isset($version['requires'])) {
            foreach ($version['requires'] as $dependency => $range) {
                if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', (string) $dependency) !== 1) {
                    $errors[] = $path . '.requires 依赖名不是合法插件 slug：' . $dependency;
                    continue;
                }
                if ($dependency === $plugin['slug']) {
                    $errors[] = $path . '.requires 插件不能依赖自身';
                }
                if (!isset($knownSlugs[$dependency])) {
                    $errors[] = $path . '.requires 依赖目录中不存在的插件：' . $dependency;
                }
            }
        }

        array_push($errors, ...$this->validateArtifact($catalog, $plugin, $version, $path . '.artifact', $trustedKeyLookup));

        return $errors;
    }

    /**
     * @param array<string,mixed> $catalog
     * @param array<string,mixed> $plugin
     * @param array<string,mixed> $version
     * @param array<string,bool> $trustedKeyLookup
     * @return list<string>
     */
    private function validateArtifact(array $catalog, array $plugin, array $version, string $path, array $trustedKeyLookup): array
    {
        $errors = [];
        $artifact = $version['artifact'];
        if (!isset($plugin['publisher']['repository'], $version['release_tag'], $artifact['download_url'], $artifact['file_name'])) {
            return $errors;
        }
        $repository = $plugin['publisher']['repository'];
        $tag = $version['release_tag'];

        $artifactError = $this->validateTrustedReleaseUrl(
            $catalog,
            $artifact['download_url'],
            $repository,
            $tag,
            $artifact['file_name'],
        );
        if ($artifactError !== null) {
            $errors[] = $path . '.download_url ' . $artifactError;
        }

        if (!isset($artifact['signature']) || !is_array($artifact['signature'])) {
            return $errors;
        }
        $signature = $artifact['signature'];
        if (!isset($signature['key_id'], $signature['signature_url'])) {
            return $errors;
        }
        if (!isset($trustedKeyLookup[$signature['key_id']])) {
            $errors[] = $path . '.signature.key_id 不在可信公钥标识集合内：' . $signature['key_id'];
        }
        $signatureFile = basename((string) parse_url($signature['signature_url'], PHP_URL_PATH));
        if (!str_ends_with($signatureFile, '.sig')) {
            $errors[] = $path . '.signature.signature_url 必须指向 .sig 分离签名文件';
        }
        $signatureError = $this->validateTrustedReleaseUrl(
            $catalog,
            $signature['signature_url'],
            $repository,
            $tag,
            $signatureFile,
        );
        if ($signatureError !== null) {
            $errors[] = $path . '.signature.signature_url ' . $signatureError;
        }

        if (isset($artifact['sbom'])) {
            $sbom = $artifact['sbom'];
            $sbomError = $this->validateTrustedReleaseUrl(
                $catalog,
                $sbom['download_url'],
                $repository,
                $tag,
                $sbom['file_name'],
            );
            if ($sbomError !== null) {
                $errors[] = $path . '.sbom.download_url ' . $sbomError;
            }
        }

        return $errors;
    }

    /** @param array<string,mixed> $catalog */
    private function validateTrustedReleaseUrl(array $catalog, string $url, string $repository, string $tag, string $fileName): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return 'URL 无法解析';
        }
        if (($parts['scheme'] ?? null) !== 'https') {
            return '必须使用 HTTPS';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '不得携带凭据、查询串或片段';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $trustedHosts = [];
        foreach ($catalog['distribution']['trusted_sources'] as $source) {
            $trustedHosts[] = strtolower($source['host']);
        }
        if (!in_array($host, $trustedHosts, true)) {
            return '来源不在可信发布源内：' . $host;
        }

        $path = (string) ($parts['path'] ?? '');
        $expected = '/' . $repository . '/releases/download/' . $tag . '/' . $fileName;
        if ($path !== $expected) {
            return '与仓库、tag 或资产名不一致，期望路径 ' . $expected;
        }

        return null;
    }

    /** 只比较点分数字版本，供最低版本与内核 API 边界使用。 */
    private function compareVersions(string $left, string $right): int
    {
        $a = array_map('intval', explode('.', $left));
        $b = array_map('intval', explode('.', $right));
        $count = max(count($a), count($b));
        for ($i = 0; $i < $count; $i++) {
            $x = $a[$i] ?? 0;
            $y = $b[$i] ?? 0;
            if ($x !== $y) {
                return $x <=> $y;
            }
        }

        return 0;
    }
}
