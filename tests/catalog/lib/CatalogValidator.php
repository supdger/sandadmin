<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/JsonSchemaValidator.php';

/** catalog.json 的 schema + N00 语义校验。 */
final class CatalogValidator
{
    private const TRUSTED_RELEASE_HOST = 'github.com';
    private const TRUSTED_RELEASE_URL_TEMPLATE = 'https://github.com/{repository}/releases/download/{release_tag}/{file_name}';

    private const RESERVED_IDENTIFIERS = [
        'system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel', 'plugin', 'plugins',
        'default', 'pgsql', 'mysql', 'public', 'admin', 'api', 'setup', 'health', 'auth',
        'mcp', 'security', 'lifecycle',
    ];

    private const RESERVED_TABLE_PREFIXES = [
        'sand_system_', 'sand_host_', 'sand_core_', 'sand_kernel_',
    ];

    /** @param list<string> $trustKeyIds 内核制品信任根登记的公钥标识。 */
    public function __construct(private readonly string $schemaFile, private readonly array $trustKeyIds = [])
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

        return $this->validateCatalog($data);
    }

    /**
     * @param array<string,mixed> $data
     * @return array{data: array<string,mixed>|null, errors: list<string>}
     */
    public function validateCatalog(array $data): array
    {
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
        array_push($errors, ...$this->validateTrustedSourceDeclaration($catalog));
        if (!isset($catalog['plugins']) || !is_array($catalog['plugins'])) {
            return $errors;
        }
        $plugins = $catalog['plugins'];
        $slugs = [];
        $pluginsBySlug = [];
        $normalizedOwners = [];
        $tablePrefixOwners = [];
        foreach ($plugins as $index => $plugin) {
            if (!is_array($plugin) || !isset($plugin['slug']) || !is_string($plugin['slug'])) {
                continue;
            }
            $slug = $plugin['slug'];
            if (isset($slugs[$slug])) {
                $errors[] = 'plugins[' . $index . '].slug 插件 slug 重复：' . $slug;
            }
            $slugs[$slug] = true;
            $pluginsBySlug[$slug] = $plugin;

            $stem = $this->pluginStem($slug);
            $normalizedChecks = [
                'app' => $this->normalizeIdentifier($slug),
                'stem' => $this->normalizeIdentifier($stem),
            ];
            foreach ($normalizedChecks as $dimension => $normalized) {
                $ownerKey = $dimension . ':' . $normalized;
                if (isset($normalizedOwners[$ownerKey])) {
                    $errors[] = 'plugins[' . $index . '].slug 与 plugins[' . $normalizedOwners[$ownerKey] . '].slug 规范化命名冲突（' . $dimension . '）：' . $slug;
                } else {
                    $normalizedOwners[$ownerKey] = $index;
                }
            }

            $tablePrefix = $this->tablePrefixForSlug($slug);
            foreach ($tablePrefixOwners as $otherPrefix => $otherIndex) {
                if ($tablePrefix === $otherPrefix || str_starts_with($tablePrefix, $otherPrefix) || str_starts_with($otherPrefix, $tablePrefix)) {
                    $errors[] = 'plugins[' . $index . '].slug 与 plugins[' . $otherIndex . '].slug 表前缀存在包含冲突：' . $tablePrefix . ' 与 ' . $otherPrefix;
                    break;
                }
            }
            $tablePrefixOwners[$tablePrefix] = $index;
        }

        $trustedKeyIds = $catalog['distribution']['signature']['trusted_key_ids'] ?? [];
        if (!is_array($trustedKeyIds)) {
            $trustedKeyIds = [];
        }
        $trustedKeyLookup = array_fill_keys($this->trustKeyIds, true);
        foreach ($trustedKeyIds as $trustedKeyId) {
            if (is_string($trustedKeyId) && !isset($trustedKeyLookup[$trustedKeyId])) {
                $errors[] = 'distribution.signature.trusted_key_ids 含非内核信任根公钥标识：' . $trustedKeyId;
            }
        }
        if ($plugins !== [] && $trustedKeyIds === []) {
            $errors[] = 'distribution.signature.trusted_key_ids 有插件条目时必须登记至少一个可信公钥标识';
        }
        if ($plugins !== [] && $this->trustKeyIds === []) {
            $errors[] = 'distribution.signature.trusted_key_ids 有插件条目时内核信任根必须登记至少一个公钥标识';
        }

        foreach ($plugins as $pluginIndex => $plugin) {
            if (!is_array($plugin) || !isset($plugin['slug'], $plugin['lifecycle']) || !is_string($plugin['slug']) || !is_string($plugin['lifecycle'])) {
                continue;
            }
            $path = 'plugins[' . $pluginIndex . ']';
            $slug = $plugin['slug'];
            if ($this->isReservedSlug($slug)) {
                $errors[] = $path . '.slug 命中保留字或保留别名：' . $slug;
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

                array_push($errors, ...$this->validateVersion($catalog, $plugin, $version, $versionPath, $trustedKeyLookup, $pluginsBySlug));
            }
        }

        array_push($errors, ...$this->validateDependencyResolutions($plugins, $slugs));

        return $errors;
    }

    /**
     * @param array<string,mixed> $catalog
     * @param array<string,mixed> $plugin
     * @param array<string,mixed> $version
     * @param array<string,bool> $trustedKeyLookup
     * @param array<string,array<string,mixed>> $pluginsBySlug
     * @return list<string>
     */
    private function validateVersion(array $catalog, array $plugin, array $version, string $path, array $trustedKeyLookup, array $pluginsBySlug): array
    {
        $errors = [];

        if (!isset($version['kernel_api'], $version['database_requirements'], $version['unsupported_database_notices'], $version['artifact'])
            || !is_array($version['kernel_api'])
            || !is_array($version['database_requirements'])
            || !is_array($version['artifact'])
            || !isset($version['kernel_api']['min'])
            || !is_string($version['kernel_api']['min'])
            || (array_key_exists('max', $version['kernel_api']) && !is_string($version['kernel_api']['max']))
        ) {
            return $errors;
        }

        $kernelMin = $version['kernel_api']['min'];
        $kernelMax = array_key_exists('max', $version['kernel_api']) && is_string($version['kernel_api']['max'])
            ? $version['kernel_api']['max']
            : explode('.', $kernelMin)[0] . '.999999.999999';
        if ($this->compareVersions($kernelMin, $kernelMax) > 0) {
            $errors[] = $path . '.kernel_api.min 不能高于 kernel_api.max';
        }
        if ((int) explode('.', $kernelMin)[0] !== (int) explode('.', $kernelMax)[0]) {
            $errors[] = $path . '.kernel_api.min 与 kernel_api.max 不在同一主版本';
        }
        $catalogKernel = $catalog['contract']['kernel_api_version'];
        if (($plugin['lifecycle'] ?? null) !== 'retired') {
            if ($this->compareVersions($kernelMin, $catalogKernel) > 0 || $this->compareVersions($catalogKernel, $kernelMax) > 0) {
                $errors[] = $path . '.kernel_api 闭区间必须覆盖目录对齐的内核 API 版本';
            }
            if ((int) explode('.', $kernelMin)[0] !== (int) explode('.', $catalogKernel)[0]) {
                $errors[] = $path . '.kernel_api.min 与目录内核 API 不在同一主版本';
            }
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
                $dependency = (string) $dependency;
                if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $dependency) !== 1) {
                    $errors[] = $path . '.requires 依赖名不是合法插件 slug：' . $dependency;
                    continue;
                }
                if ($dependency === $plugin['slug']) {
                    $errors[] = $path . '.requires 插件不能依赖自身';
                }
                if (!isset($pluginsBySlug[$dependency])) {
                    $errors[] = $path . '.requires 依赖目录中不存在的插件：' . $dependency;
                    continue;
                }
                if (!is_string($range) || $this->parseDependencyRange($range) === null) {
                    $errors[] = $path . '.requires 依赖版本区间必须是同主版本 min,max 闭区间或单下限 min：' . $dependency;
                    continue;
                }
                if (!$this->hasMatchingDependencyVersion($pluginsBySlug[$dependency], $range)) {
                    $errors[] = $path . '.requires 依赖版本范围无匹配：' . $dependency . ' ' . $range;
                }
            }
        }

        array_push($errors, ...$this->validateArtifact($plugin, $version, $path . '.artifact', $trustedKeyLookup));

        return $errors;
    }

    /**
     * @param array<string,mixed> $plugin
     * @param array<string,mixed> $version
     * @param array<string,bool> $trustedKeyLookup
     * @return list<string>
     */
    private function validateArtifact(array $plugin, array $version, string $path, array $trustedKeyLookup): array
    {
        $errors = [];
        $artifact = $version['artifact'];
        if (!isset($plugin['publisher']['repository'], $version['release_tag'], $artifact['download_url'], $artifact['file_name'])) {
            return $errors;
        }
        $repository = $plugin['publisher']['repository'];
        $tag = $version['release_tag'];

        $artifactError = $this->validateTrustedReleaseUrl(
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
            $errors[] = $path . '.signature.key_id 不在内核信任根公钥标识集合内：' . $signature['key_id'];
        }
        $signatureFile = basename((string) parse_url($signature['signature_url'], PHP_URL_PATH));
        if (!str_ends_with($signatureFile, '.sig') && !str_ends_with($signatureFile, '.asc')) {
            $errors[] = $path . '.signature.signature_url 必须指向 .sig 或 .asc 分离签名文件';
        }
        $signatureError = $this->validateTrustedReleaseUrl(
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

    private function validateTrustedReleaseUrl(string $url, string $repository, string $tag, string $fileName): ?string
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
        if ($host !== self::TRUSTED_RELEASE_HOST) {
            return '来源不在可信发布源内：' . $host;
        }
        if (isset($parts['port'])) {
            return '必须省略端口并使用 HTTPS 默认 443 端口';
        }

        $path = (string) ($parts['path'] ?? '');
        $normalizationError = $this->releasePathNormalizationError($path);
        if ($normalizationError !== null) {
            return $normalizationError;
        }
        $expected = '/' . $repository . '/releases/download/' . $tag . '/' . $fileName;
        if ($path !== $expected) {
            return '与仓库、tag 或资产名不一致，期望路径 ' . $expected;
        }

        return null;
    }

    /** URL path 必须是未编码、无空段、无点段的规范 GitHub Release 路径。 */
    private function releasePathNormalizationError(string $path): ?string
    {
        if ($path === '' || !str_starts_with($path, '/')) {
            return '路径未规范化：必须以单个斜杠开头';
        }
        if (str_contains($path, '%')) {
            return '路径未规范化：不得包含百分号编码或编码穿越变体';
        }
        if (str_contains($path, '\\')) {
            return '路径未规范化：不得包含反斜杠';
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '') {
                return '路径未规范化：不得包含空路径段';
            }
            if ($segment === '.' || $segment === '..') {
                return '路径未规范化：不得包含点路径段';
            }
        }

        return null;
    }

    /** @param array<string,mixed> $catalog @return list<string> */
    private function validateTrustedSourceDeclaration(array $catalog): array
    {
        $sources = $catalog['distribution']['trusted_sources'] ?? null;
        if (!is_array($sources)) {
            return [];
        }
        if (count($sources) !== 1 || !is_array($sources[0] ?? null)) {
            return ['distribution.trusted_sources 首期必须且只能登记规范 GitHub Release 来源'];
        }

        $source = $sources[0];
        $errors = [];
        $expected = [
            'id' => 'github-release',
            'type' => 'github_release',
            'host' => self::TRUSTED_RELEASE_HOST,
            'download_url_template' => self::TRUSTED_RELEASE_URL_TEMPLATE,
        ];
        foreach ($expected as $field => $expectedValue) {
            if (($source[$field] ?? null) !== $expectedValue) {
                $errors[] = 'distribution.trusted_sources[0].' . $field . ' 必须硬编码锁定为 ' . $expectedValue;
            }
        }

        return $errors;
    }

    private function normalizeIdentifier(string $value): string
    {
        return str_replace(['-', '_'], '', strtolower($value));
    }

    private function pluginStem(string $slug): string
    {
        $stem = str_starts_with($slug, 'sand-') ? substr($slug, 5) : $slug;

        return str_replace('-', '_', $stem);
    }

    private function tablePrefixForSlug(string $slug): string
    {
        return 'sand_' . $this->pluginStem($slug) . '_';
    }

    private function isReservedSlug(string $slug): bool
    {
        if ($this->isReservedName($slug) || $this->isReservedName($this->pluginStem($slug))) {
            return true;
        }

        $tablePrefix = $this->tablePrefixForSlug($slug);
        foreach (self::RESERVED_TABLE_PREFIXES as $reservedPrefix) {
            if (str_starts_with($tablePrefix, $reservedPrefix)) {
                return true;
            }
        }

        return false;
    }

    private function isReservedName(string $identifier): bool
    {
        $normalizedIdentifier = $this->normalizeIdentifier($identifier);
        foreach (self::RESERVED_IDENTIFIERS as $reserved) {
            if ($normalizedIdentifier === $this->normalizeIdentifier($reserved)) {
                return true;
            }
        }

        return $this->isReservedIdentifierCombination($normalizedIdentifier);
    }

    /** 判断去掉分隔符后的标识是否完全由保留字拼接而成。 */
    private function isReservedIdentifierCombination(string $normalizedSlug): bool
    {
        $tokens = [];
        foreach (self::RESERVED_IDENTIFIERS as $reserved) {
            $tokens[$this->normalizeIdentifier($reserved)] = true;
        }
        $tokens = array_keys($tokens);
        $length = strlen($normalizedSlug);
        $reachable = array_fill(0, $length + 1, false);
        $reachable[0] = true;
        for ($position = 0; $position < $length; $position++) {
            if (!$reachable[$position]) {
                continue;
            }
            foreach ($tokens as $token) {
                $tokenLength = strlen($token);
                if (substr($normalizedSlug, $position, $tokenLength) === $token) {
                    $reachable[$position + $tokenLength] = true;
                }
            }
        }

        return $reachable[$length];
    }

    /** @param array<string,mixed> $dependencyPlugin */
    private function hasMatchingDependencyVersion(array $dependencyPlugin, string $range): bool
    {
        $versions = $dependencyPlugin['versions'] ?? [];
        if (!is_array($versions)) {
            return false;
        }
        foreach ($versions as $candidate) {
            if (!is_array($candidate) || !isset($candidate['version']) || !is_string($candidate['version'])) {
                continue;
            }
            if ($this->versionSatisfiesRange($candidate['version'], $range)) {
                return true;
            }
        }

        return false;
    }

    /** 宿主 manifest 口径：requires 接受 "min,max" 闭区间或单下限 "min"（同主版本向上兼容）。 */
    private function versionSatisfiesRange(string $version, string $range): bool
    {
        $bounds = $this->parseDependencyRange($range);
        if ($bounds === null) {
            return false;
        }

        return $this->compareVersions($version, $bounds['min']) >= 0
            && $this->compareVersions($version, $bounds['max']) <= 0;
    }

    /** @return array{min: string, max: string}|null */
    private function parseDependencyRange(string $range): ?array
    {
        $ends = explode(',', $range);
        $semver = '/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/';
        if (count($ends) === 1) {
            $min = trim($ends[0]);
            if (preg_match($semver, $min) !== 1) {
                return null;
            }

            return ['min' => $min, 'max' => explode('.', $min)[0] . '.999999.999999'];
        }
        if (count($ends) !== 2) {
            return null;
        }
        $min = trim($ends[0]);
        $max = trim($ends[1]);
        if (preg_match($semver, $min) !== 1 || preg_match($semver, $max) !== 1) {
            return null;
        }
        if ($this->compareVersions($min, $max) > 0 || explode('.', $min)[0] !== explode('.', $max)[0]) {
            return null;
        }

        return ['min' => $min, 'max' => $max];
    }

    /**
     * @param array<mixed> $plugins
     * @param array<string,bool> $knownSlugs
     * @return list<string>
     */
    private function validateDependencyResolutions(array $plugins, array $knownSlugs): array
    {
        $versionsBySlug = $this->collectVersionMap($plugins, $knownSlugs);
        $errors = [];
        foreach ($versionsBySlug as $slug => $versions) {
            $slug = (string) $slug;
            foreach ($versions as $version => $metadata) {
                $version = (string) $version;
                if (!$metadata['installable']) {
                    continue;
                }
                foreach ($metadata['databases'] as $driver) {
                    if ($this->resolveRelease($slug, $version, $versionsBySlug, $driver, true) !== null) {
                        continue;
                    }
                    if ($this->resolveRelease($slug, $version, $versionsBySlug, $driver, false) === null) {
                        $errors[] = '依赖版本无可安装组合：' . $slug . ' ' . $version . '（' . $driver . ' 无未退役可安装组合）';
                    } else {
                        $errors[] = '存在多插件依赖环：' . $slug . ' ' . $version . ' 在 ' . $driver . ' 没有可安装的无环版本组合';
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<mixed> $plugins
     * @param array<string,bool> $knownSlugs
     * @return array<string,array<string,array{requires: array<string,string>, databases: list<string>, installable: bool}>>
     */
    private function collectVersionMap(array $plugins, array $knownSlugs): array
    {
        $versionsBySlug = [];
        foreach ($plugins as $plugin) {
            if (!is_array($plugin) || !isset($plugin['slug']) || !is_string($plugin['slug']) || !isset($plugin['versions']) || !is_array($plugin['versions'])) {
                continue;
            }
            $slug = $plugin['slug'];
            $installable = ($plugin['lifecycle'] ?? 'active') !== 'retired';
            foreach ($plugin['versions'] as $version) {
                if (!is_array($version) || !isset($version['version']) || !is_string($version['version'])) {
                    continue;
                }
                $requires = [];
                if (isset($version['requires']) && is_array($version['requires'])) {
                    foreach ($version['requires'] as $dependency => $range) {
                        $dependency = (string) $dependency;
                        if ($dependency === $slug || !isset($knownSlugs[$dependency]) || !is_string($range)) {
                            continue;
                        }
                        $requires[$dependency] = $range;
                    }
                }
                $databases = [];
                if (isset($version['database_requirements']) && is_array($version['database_requirements'])) {
                    foreach (array_keys($version['database_requirements']) as $driver) {
                        if (in_array($driver, ['pgsql', 'mysql'], true)) {
                            $databases[] = (string) $driver;
                        }
                    }
                }
                $versionsBySlug[$slug][$version['version']] = [
                    'requires' => $requires,
                    'databases' => $databases,
                    'installable' => $installable,
                ];
            }
        }

        return $versionsBySlug;
    }

    /**
     * @param array<string,array<string,array{requires: array<string,string>, databases: list<string>, installable: bool}>> $versionsBySlug
     * @return array<string,string>|null
     */
    private function resolveRelease(string $slug, string $version, array $versionsBySlug, string $driver, bool $acyclic): ?array
    {
        return $this->searchInstallSet([$slug => $version], $versionsBySlug, $driver, $acyclic, new ArrayObject());
    }

    /**
     * @param array<string,string> $assignment
     * @param array<string,array<string,array{requires: array<string,string>, databases: list<string>, installable: bool}>> $versionsBySlug
     * @param ArrayObject<string,bool> $dead
     * @return array<string,string>|null
     */
    private function searchInstallSet(array $assignment, array $versionsBySlug, string $driver, bool $acyclic, ArrayObject $dead): ?array
    {
        $key = $driver . '|' . $this->installSetKey($assignment);
        if (isset($dead[$key])) {
            return null;
        }
        $result = $this->searchInstallStep($assignment, $versionsBySlug, $driver, $acyclic, $dead);
        if ($result === null) {
            $dead[$key] = true;
        }

        return $result;
    }

    /**
     * @param array<string,string> $assignment
     * @param array<string,array<string,array{requires: array<string,string>, databases: list<string>, installable: bool}>> $versionsBySlug
     * @param ArrayObject<string,bool> $dead
     * @return array<string,string>|null
     */
    private function searchInstallStep(array $assignment, array $versionsBySlug, string $driver, bool $acyclic, ArrayObject $dead): ?array
    {
        foreach ($assignment as $slug => $version) {
            $slug = (string) $slug;
            foreach (($versionsBySlug[$slug][$version] ?? ['requires' => []])['requires'] as $dependency => $range) {
                $dependency = (string) $dependency;
                if (isset($assignment[$dependency])) {
                    if (!$this->versionSatisfiesRange($assignment[$dependency], $range)) {
                        return null;
                    }
                    continue;
                }

                foreach (($versionsBySlug[$dependency] ?? []) as $candidate => $metadata) {
                    $candidate = (string) $candidate;
                    if (!$metadata['installable'] || !in_array($driver, $metadata['databases'], true)) {
                        continue;
                    }
                    if (!$this->versionSatisfiesRange($candidate, $range)) {
                        continue;
                    }
                    $next = $assignment;
                    $next[$dependency] = $candidate;
                    if ($acyclic && $this->assignmentHasCycle($next, $versionsBySlug)) {
                        continue;
                    }
                    $result = $this->searchInstallSet($next, $versionsBySlug, $driver, $acyclic, $dead);
                    if ($result !== null) {
                        return $result;
                    }
                }

                return null;
            }
        }

        if ($acyclic && $this->assignmentHasCycle($assignment, $versionsBySlug)) {
            return null;
        }

        return $assignment;
    }

    /** @param array<string,string> $assignment */
    private function installSetKey(array $assignment): string
    {
        $parts = [];
        foreach ($assignment as $slug => $version) {
            $parts[] = $slug . '=' . $version;
        }
        sort($parts);

        return implode(';', $parts);
    }

    /**
     * @param array<string,string> $assignment
     * @param array<string,array<string,array{requires: array<string,string>, databases: list<string>, installable: bool}>> $versionsBySlug
     */
    private function assignmentHasCycle(array $assignment, array $versionsBySlug): bool
    {
        $state = [];
        $visit = function (string $slug) use (&$visit, &$state, $assignment, $versionsBySlug): bool {
            if (($state[$slug] ?? null) === 'visiting') {
                return true;
            }
            if (($state[$slug] ?? null) === 'done') {
                return false;
            }
            $state[$slug] = 'visiting';
            $requires = ($versionsBySlug[$slug][$assignment[$slug]] ?? ['requires' => []])['requires'];
            foreach ($requires as $dependency => $range) {
                $dependency = (string) $dependency;
                if (!isset($assignment[$dependency]) || !$this->versionSatisfiesRange($assignment[$dependency], $range)) {
                    continue;
                }
                if ($visit($dependency)) {
                    return true;
                }
            }
            $state[$slug] = 'done';

            return false;
        };

        foreach (array_keys($assignment) as $slug) {
            if ($visit((string) $slug)) {
                return true;
            }
        }

        return false;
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
