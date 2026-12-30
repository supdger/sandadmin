<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Closure;
use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Infra\AssemblyManifestLoader;
use Sandadmin\Infra\Auth\WeakPasswordList;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Migration\AssemblyMigrationPlan;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginPackageManifest;

/**
 * 网页首次安装。安装前宿主配置和数据库都不可用，因此这里只使用安装期连接；
 * 请求结束不写进程级状态，安装完成后的运行配置靠 worker 优雅重载接管。
 */
final class SetupService
{
    /** @var Closure(array<string, string>): PDO */
    private readonly Closure $connectDatabase;

    /** @var Closure(array<string, string>, string, PDO): int */
    private readonly Closure $runMigration;

    /** @var Closure(string): bool */
    private readonly Closure $signalReload;

    /** @var Closure(array<string, string>, string, string, string, string, PDO): array{created:bool,username:string,user_id:int|null,existing_username:string|null} */
    private readonly Closure $createAdmin;

    /** @var Closure(array<string, string>, string, PDO): void */
    private readonly Closure $bootstrapBundledPlugins;

    private readonly SetupLayout $layout;

    /**
     * @param null|Closure(array<string, string>): PDO $connectDatabase 测试注入
     * @param null|Closure(array<string, string>, string, PDO): int $runMigration 测试注入
     * @param null|Closure(string): bool $signalReload 测试注入
     * @param null|Closure(array<string, string>, string, string, string, string, PDO): array{created:bool,username:string,user_id:int|null,existing_username:string|null} $createAdmin 测试注入
     * @param null|Closure(array<string, string>, string, PDO): void $bootstrapBundledPlugins 测试注入
     */
    public function __construct(
        private readonly string $serverRoot,
        ?Closure $connectDatabase = null,
        ?Closure $runMigration = null,
        ?Closure $signalReload = null,
        ?Closure $createAdmin = null,
        ?SetupLayout $layout = null,
        ?Closure $bootstrapBundledPlugins = null,
    ) {
        if (trim($serverRoot) === '') {
            throw new \InvalidArgumentException(ErrorText::detail('setup_server_root_required'));
        }
        $this->layout = $layout ?? SetupLayout::fromServerRoot($serverRoot);
        $this->connectDatabase = $connectDatabase ?? self::connectRuntimeDatabase(...);
        $this->runMigration = $runMigration ?? self::runRuntimeMigration(...);
        $this->signalReload = $signalReload ?? self::signalRuntimeReload(...);
        $this->createAdmin = $createAdmin ?? self::createRuntimeAdmin(...);
        $this->bootstrapBundledPlugins = $bootstrapBundledPlugins ?? self::bootstrapRuntimeBundledPlugins(...);
    }

    /** @param array<string, string> $values */
    private static function connectRuntimeDatabase(#[\SensitiveParameter] array $values): PDO
    {
        return SetupEnvironment::connectDatabase($values);
    }

    /** @param array<string, string> $env */
    private static function runRuntimeMigration(#[\SensitiveParameter] array $env, string $root, PDO $session): int
    {
        return MigrationCommand::execute(
            [
                'migrate.php',
                'up',
                '--dsn=' . SetupEnvironment::databaseUrl($env),
                '--recovery-point=' . 'initial-install-' . gmdate('Ymd-His'),
            ],
            $root,
            new LockedSessionProvider($session),
            [
                'APP_ENV' => $env['APP_ENV'] ?? 'local',
                'DB_TYPE' => $env['DB_TYPE'] ?? '',
                'DB_HOST' => $env['DB_HOST'] ?? '',
                'DB_PORT' => $env['DB_PORT'] ?? '',
                'DB_NAME' => $env['DB_NAME'] ?? '',
                'DB_USER' => $env['DB_USER'] ?? '',
                'DB_PASSWORD' => $env['DB_PASSWORD'] ?? '',
            ],
        );
    }

    /**
     * @param array<string, string> $env
     * @return array{created:bool,username:string,user_id:int|null,existing_username:string|null}
     */
    private static function createRuntimeAdmin(
        #[\SensitiveParameter] array $env,
        string $username,
        #[\SensitiveParameter] string $password,
        string $phone,
        string $nickname,
        PDO $session,
    ): array {
        $dbal = (new LockedSessionProvider($session))->connect(SetupEnvironment::databaseUrl($env));

        return (new AdminInitializer($dbal))->initialize($username, $password, $phone, $nickname);
    }

    /**
     * 在任何迁移写入前核对随包插件清单、依赖与核心 API。首装库可能还没有宿主账本表，
     * 因此已安装版本查询必须先确认表存在；校验通过后，正式迁移才允许携带插件命名空间。
     *
     * @param array<string, string> $env
     */
    public static function validateRuntimeBundledPlugins(#[\SensitiveParameter] array $env, string $serverRoot, PDO $session): void
    {
        $manifest = AssemblyManifestLoader::active($serverRoot);
        if ($manifest === null || self::bundledPluginVersions($manifest) === []) {
            return;
        }

        $dbal = (new LockedSessionProvider($session))->connect(SetupEnvironment::databaseUrl($env));
        try {
            $dialect = MigrationDialect::fromConnection($dbal);
            $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
            self::validatedBundledPluginSet($dbal, $driver, $serverRoot, $manifest);
        } finally {
            $dbal->close();
        }
    }

    /**
     * 升级前核对候选制品随包插件的清单摘要、数据库支持、核心 API 与依赖；只读，不迁移、不入账。
     *
     * @param array<string, mixed> $manifest
     */
    public static function assertBundledPluginSet(\Doctrine\DBAL\Connection $dbal, string $serverRoot, array $manifest): void
    {
        $driver = MigrationDialect::fromConnection($dbal) === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        self::validatedBundledPluginSet($dbal, $driver, $serverRoot, $manifest);
    }

    /**
     * 含随包插件的签名制品在首装落锁前，必须完成随包插件的数据库迁移与安装账本入账，
     * 否则重载/重启后 ContractIntegrityGuard 会因空账本与非空签名装配不匹配而拒启。
     *
     * @param array<string, string> $env
     */
    public static function bootstrapRuntimeBundledPlugins(#[\SensitiveParameter] array $env, string $serverRoot, PDO $session): void
    {
        $manifest = AssemblyManifestLoader::active($serverRoot);
        if ($manifest === null || self::bundledPluginVersions($manifest) === []) {
            return;
        }

        $dbal = (new LockedSessionProvider($session))->connect(SetupEnvironment::databaseUrl($env));
        try {
            $dialect = MigrationDialect::fromConnection($dbal);
            $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
            self::bootstrapBundledPluginSet($dbal, $driver, $serverRoot, $manifest);
        } finally {
            $dbal->close();
        }
    }

    /**
     * 在给定 DBAL 连接上执行随包插件校验、方言迁移与安装账本入账。
     *
     * @param 'mysql'|'pgsql' $driver
     * @param array<string, mixed> $manifest
     */
    public static function bootstrapBundledPluginSet(
        \Doctrine\DBAL\Connection $dbal,
        string $driver,
        string $serverRoot,
        array $manifest,
    ): void {
        $validated = self::validatedBundledPluginSet($dbal, $driver, $serverRoot, $manifest);
        $plugins = $validated['plugins'];
        if ($plugins === []) {
            return;
        }

        $migrationDirs = $validated['migration_dirs'];
        if ($migrationDirs !== []) {
            try {
                $dialect = $driver === 'mysql' ? MigrationDialect::Mysql : MigrationDialect::Postgres;
                [$catalog, $schema] = AssemblyMigrationPlan::forMigrationDirs($serverRoot, $dialect, $migrationDirs);
                $runner = new MigrationRunner(
                    $dbal,
                    $catalog,
                    new ManualRecoveryPoint('initial-install-' . gmdate('Ymd-His')),
                    'setup',
                    $schema,
                    MigrationDownPolicy::production(),
                );
                $runner->upgrade();
            } catch (\Throwable $error) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_migration_failed', ['plugin' => implode(',', array_keys($migrationDirs))]),
                    ErrorCodeRegistry::DB_CONNECTION_FAILED,
                    422,
                );
            }
        }

        $registry = new DbalPluginRegistry($dbal);
        foreach ($plugins as $app => $plugin) {
            $registry->recordInstall($app, $plugin['display_name'], $plugin['version'], $plugin['manifest_sha256']);
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, string>
     */
    private static function bundledPluginVersions(array $manifest): array
    {
        $rawVersions = $manifest['plugin_versions'] ?? [];
        if (!is_array($rawVersions) || $rawVersions === []) {
            return [];
        }

        $pluginVersions = [];
        foreach ($rawVersions as $app => $version) {
            if (is_string($app) && is_string($version) && $app !== '' && $app !== 'sandadmin') {
                $pluginVersions[$app] = $version;
            }
        }
        ksort($pluginVersions, SORT_STRING);

        return $pluginVersions;
    }

    /** @return array<string, string> */
    private static function installedPluginVersions(\Doctrine\DBAL\Connection $dbal): array
    {
        if (!$dbal->createSchemaManager()->tablesExist(['sand_system_plugin'])) {
            return [];
        }

        return (new DbalPluginRegistry($dbal))->installedVersions();
    }

    /**
     * 校验并收集签名装配声明的随包插件；不写迁移、不写安装账本。
     *
     * @param 'mysql'|'pgsql' $driver
     * @param array<string, mixed> $manifest
     * @return array{
     *     plugins: array<string, array{version: string, display_name: string, manifest_sha256: string, migration_dir: string|null}>,
     *     migration_dirs: array<string, string>
     * }
     */
    private static function validatedBundledPluginSet(
        \Doctrine\DBAL\Connection $dbal,
        string $driver,
        string $serverRoot,
        array $manifest,
    ): array {
        $pluginVersions = self::bundledPluginVersions($manifest);
        if ($pluginVersions === []) {
            return ['plugins' => [], 'migration_dirs' => []];
        }
        $rawDigests = is_array($manifest['plugin_manifest_sha256'] ?? null)
            ? $manifest['plugin_manifest_sha256']
            : [];

        /** @var array<string, string>|null $availableVersions */
        $availableVersions = null;
        /** @var array<string, array{version: string, display_name: string, manifest_sha256: string, migration_dir: string|null}> $plugins */
        $plugins = [];
        foreach ($pluginVersions as $app => $version) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $app) !== 1) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_manifest_invalid', ['plugin' => $app]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $pluginDir = rtrim($serverRoot, '/') . '/plugin/' . $app;
            $manifestPath = $pluginDir . '/manifest.json';
            if (!is_file($manifestPath) || is_link($manifestPath)) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_manifest_invalid', ['plugin' => $app]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $manifestRaw = file_get_contents($manifestPath);
            if (!is_string($manifestRaw)) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_manifest_invalid', ['plugin' => $app]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $observedSha = hash('sha256', $manifestRaw);
            $expectedSha = $rawDigests[$app] ?? null;
            if (is_string($expectedSha) && !hash_equals($expectedSha, $observedSha)) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_manifest_invalid', ['plugin' => $app]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $parsed = PluginPackageManifest::parse($manifestRaw);
            $packageManifest = $parsed['manifest'];
            if ($packageManifest === null || $packageManifest->app !== $app) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_manifest_invalid', ['plugin' => $app]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            if (!in_array($driver, $packageManifest->databases, true)) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_db_unsupported', ['plugin' => $app, 'driver' => $driver]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $availableVersions ??= array_merge(self::installedPluginVersions($dbal), $pluginVersions);
            $gateProblems = self::bundledPluginGateProblems($packageManifest, $availableVersions);
            if ($gateProblems !== []) {
                throw new SetupException(
                    ErrorText::detail('setup_bundled_plugin_requirements_unmet', [
                        'plugin' => $app,
                        'reason' => implode('；', $gateProblems),
                    ]),
                    ErrorCodeRegistry::VALIDATION_FAILED,
                    422,
                );
            }
            $decoded = json_decode($manifestRaw, true);
            $displayName = is_array($decoded) && is_string($decoded['name'] ?? null) && trim($decoded['name']) !== ''
                ? trim($decoded['name'])
                : $app;
            $migrationDir = $pluginDir . '/database/migrations/' . $driver;
            $plugins[$app] = [
                'version' => $version,
                'display_name' => $displayName,
                'manifest_sha256' => $observedSha,
                'migration_dir' => is_dir($migrationDir) && !is_link($migrationDir) ? $migrationDir : null,
            ];
        }

        $migrationDirs = [];
        foreach ($plugins as $app => $plugin) {
            $migrationDir = $plugin['migration_dir'];
            if (!is_string($migrationDir)) {
                continue;
            }
            $sqlFiles = glob($migrationDir . '/*.sql');
            if (is_array($sqlFiles) && $sqlFiles !== []) {
                $migrationDirs[$app] = $migrationDir;
            }
        }

        return ['plugins' => $plugins, 'migration_dirs' => $migrationDirs];
    }

    /**
     * 与一般离线安装闸同口径核对核心 API 与插件依赖；同一签名装配内随包携带的
     * 依赖版本视为本次可一起入账，装配外依赖必须已经在账本中安装。
     *
     * @param array<string, string> $availableVersions 已安装或同批随包插件版本
     * @return list<string>
     */
    private static function bundledPluginGateProblems(PluginPackageManifest $manifest, array $availableVersions): array
    {
        $problems = [];
        if (!KernelApiVersion::satisfies($manifest->kernelApiMin, $manifest->kernelApiMax)) {
            $problems[] = ErrorText::detail('setup_bundled_plugin_kernel_api_incompatible', [
                'min' => $manifest->kernelApiMin,
                'max' => $manifest->kernelApiMax,
                'current' => KernelApiVersion::CURRENT,
            ]);
        }
        foreach ($manifest->requires as $dep => $range) {
            $ends = explode(',', $range);
            $depMin = trim($ends[0]);
            $depMax = trim($ends[1] ?? '');
            $depVersion = $availableVersions[$dep] ?? null;
            if ($depVersion === null) {
                $problems[] = ErrorText::detail('setup_bundled_plugin_dependency_missing', [
                    'dependency' => $dep,
                    'range' => $range,
                ]);
            } elseif (!KernelApiVersion::isSemver($depVersion)
                || KernelApiVersion::compare($depVersion, $depMin) < 0
                || KernelApiVersion::compare($depVersion, $depMax) > 0) {
                $problems[] = ErrorText::detail('setup_bundled_plugin_dependency_version_mismatch', [
                    'dependency' => $dep,
                    'version' => $depVersion,
                    'range' => $range,
                ]);
            }
        }

        return $problems;
    }

    private static function signalRuntimeReload(string $root): bool
    {
        if (!function_exists('posix_kill') || !defined('SIGUSR2')) {
            return false;
        }
        $pidFile = SetupLayout::fromServerRoot($root)->pidPath();
        $raw = is_file($pidFile) ? file_get_contents($pidFile) : false;
        $pid = is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1 ? (int) trim($raw) : 0;

        return $pid > 0 && @posix_kill($pid, SIGUSR2);
    }

    public static function runtime(): self
    {
        return new self(dirname(__DIR__, 5));
    }

    public function serverRoot(): string
    {
        return $this->serverRoot;
    }

    public function layout(): SetupLayout
    {
        return $this->layout;
    }

    /** 校验一次性安装令牌；不匹配或令牌文件不存在一律 fail-closed 返回 403。 */
    public function verifySetupToken(#[\SensitiveParameter] string $token): void
    {
        if (!SetupToken::verify($this->serverRoot, $token, $this->layout)) {
            throw new SetupException(
                ErrorText::detail('setup_token_invalid'),
                ErrorCodeRegistry::SETUP_TOKEN_INVALID,
                403,
            );
        }
    }

    /** 是否已写入安装完成锁（runtime/install.lock）。 */
    public function hasInstallLock(): bool
    {
        return SetupLock::completionExists($this->serverRoot, $this->layout);
    }

    /** 未落安装锁且存在既有配置时，状态检查才需要探测数据库，也代表可能处于安装中断待恢复状态。 */
    public function needsDbProbe(): bool
    {
        return !$this->hasInstallLock() && $this->hasExistingConfig();
    }

    /**
     * installed 采用 fail-closed 口径：
     * 1. 已有 install.lock 时优先直接依据安装锁返回已安装状态，不再建立数据库连接；
     * 2. 未落锁且无既有配置时直接返回未安装，不连接数据库；
     * 3. 未落锁且存在既有配置时，仅在受控路径（probeDb=true）探测数据库，否则 fail-closed。
     *
     * @return array{installed: bool, lock_exists: bool, admin_exists: bool|null}
     */
    public function status(bool $probeDb = true): array
    {
        if (SetupLock::completionExists($this->serverRoot, $this->layout)) {
            return [
                'installed' => true,
                'lock_exists' => true,
                'admin_exists' => null,
            ];
        }
        if (!$this->hasExistingConfig()) {
            return [
                'installed' => false,
                'lock_exists' => false,
                'admin_exists' => false,
            ];
        }
        if (!$probeDb) {
            return [
                'installed' => true,
                'lock_exists' => false,
                'admin_exists' => null,
            ];
        }
        $adminExists = $this->adminExists();

        return [
            'installed' => $adminExists !== false,
            'lock_exists' => false,
            'admin_exists' => $adminExists,
        ];
    }

    /**
     * SPA 重定向判定：不向匿名 GET 暴露裸 PDO 连接面。
     * 只要 install.lock 或任意既有配置（.env / 进程 DB_* / SAND_CRYPTO_KEY）存在，
     * 一律视为已配置/已安装，不跳转 /install，也不在每个匿名请求上建数据库连接。
     */
    public function isInstalled(): bool
    {
        if (SetupLock::completionExists($this->serverRoot, $this->layout)) {
            return true;
        }

        return $this->hasExistingConfig();
    }

    /**
     * @return array{passed: bool, items: list<array{key: string, name: string, ok: bool, detail: string}>}
     */
    public function environmentCheck(): array
    {
        $this->assertNotInstalled();
        $items = [];
        $phpOk = version_compare(PHP_VERSION, '8.4.0', '>=');
        $items[] = [
            'key' => 'php_version',
            'name' => ErrorText::detail('setup_php_version_name'),
            'ok' => $phpOk,
            'detail' => ErrorText::detail($phpOk ? 'setup_php_version_ok' : 'setup_php_version_fail', ['version' => PHP_VERSION]),
        ];

        $databaseDriver = extension_loaded('pdo_pgsql') || extension_loaded('pdo_mysql');
        $driverNames = [];
        if (extension_loaded('pdo_pgsql')) {
            $driverNames[] = 'pdo_pgsql';
        }
        if (extension_loaded('pdo_mysql')) {
            $driverNames[] = 'pdo_mysql';
        }
        $items[] = [
            'key' => 'database_driver',
            'name' => ErrorText::detail('setup_database_driver_name'),
            'ok' => $databaseDriver,
            'detail' => $databaseDriver
                ? ErrorText::detail('setup_database_driver_enabled', ['drivers' => implode(', ', $driverNames)])
                : ErrorText::detail('setup_database_driver_missing'),
        ];

        foreach (['openssl' => 'setup_openssl_name', 'mbstring' => 'setup_mbstring_name'] as $extension => $nameKey) {
            $loaded = extension_loaded($extension);
            $items[] = [
                'key' => 'extension_' . $extension,
                'name' => ErrorText::detail($nameKey),
                'ok' => $loaded,
                'detail' => $loaded
                    ? ErrorText::detail('setup_extension_enabled')
                    : ErrorText::detail('setup_extension_missing', ['extension' => $extension]),
            ];
        }

        $runtimeWritable = $this->layout->isRuntimeWritable();
        $items[] = [
            'key' => 'runtime_writable',
            'name' => ErrorText::detail('setup_runtime_writable_name'),
            'ok' => $runtimeWritable,
            'detail' => ErrorText::detail($runtimeWritable ? 'setup_runtime_writable_ok' : 'setup_runtime_writable_fail'),
        ];

        // 原子替换 .env 需要先在目标目录写临时文件；只读宿主可通过独立可写卷挂载 SANDADMIN_ENV_FILE。
        $envWritable = $this->layout->isEnvWritable();
        $items[] = [
            'key' => 'config_writable',
            'name' => ErrorText::detail('setup_config_writable_name'),
            'ok' => $envWritable,
            'detail' => ErrorText::detail($envWritable ? 'setup_config_writable_ok' : 'setup_config_writable_fail'),
        ];

        $passed = true;
        foreach ($items as $item) {
            if (!$item['ok']) {
                $passed = false;
                break;
            }
        }

        return ['passed' => $passed, 'items' => $items];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: true, driver: string, server_version: string, message: string}
     */
    public function testDatabase(array $body): array
    {
        $this->assertNotInstalled();
        $database = $this->databaseInput($body);
        $pdo = $this->connectChecked($this->databaseForCheck($database, $this->existingEnv()));
        try {
            $version = $this->serverVersion($pdo);
            $this->assertSupportedVersion($pdo, $version);
        } finally {
            unset($pdo);
        }

        return [
            'ok' => true,
            'driver' => $database['DB_TYPE'],
            'server_version' => $version,
            'message' => ErrorText::detail('setup_db_connect_ok'),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{installed: true, admin_user_id: int, reload_signaled: bool, message: string}
     */
    public function install(array $body): array
    {
        $this->assertNotInstalled();
        $database = $this->databaseInput($body);
        $admin = $this->adminInput($body);
        $siteOrigin = $this->siteOriginInput($body);

        try {
            $lockHandle = SetupLock::acquireInstalling($this->serverRoot, $this->layout);
        } catch (\RuntimeException $error) {
            throw new SetupException($error->getMessage(), ErrorCodeRegistry::VALIDATION_FAILED, 422);
        }
        if (!$lockHandle instanceof \SplFileObject) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_IN_PROGRESS),
                ErrorCodeRegistry::SETUP_IN_PROGRESS,
                409,
            );
        }
        try {
            $this->assertNotInstalled();
            $envPath = $this->envPath();
            $previousEnv = is_file($envPath) ? file_get_contents($envPath) : null;
            $previousEnv = is_string($previousEnv) ? $previousEnv : null;
            $existingState = $this->readExistingEnv();
            $existingEnv = $existingState['values'];
            try {
                $env = SetupEnvironment::defaultEnv($database, $existingEnv, $siteOrigin, true, $existingState['raw']);
            } catch (\RuntimeException $error) {
                throw new SetupException($error->getMessage(), ErrorCodeRegistry::VALIDATION_FAILED, 422);
            }

            // 使用合并后的最终配置（含最终 APP_ENV）连接校验，避免预检通、重载后拒启。
            // 同一条目标库会话持有跨实例初始化锁，迁移和建管理员也只用它写库，落完成锁前再核对持锁。
            $pdo = $this->connectChecked($env);
            try {
                $version = $this->serverVersion($pdo);
                $this->assertSupportedVersion($pdo, $version);
                $userId = SetupCoordinator::runExclusive(
                    $pdo,
                    function () use ($pdo, $env, $envPath, $previousEnv, $admin, $database): int {
                        $targetInstalled = SetupCoordinator::installationCompleted($pdo);
                        if ($targetInstalled === true) {
                            throw new SetupException(
                                ErrorText::forCode(ErrorCodeRegistry::SETUP_ALREADY_INSTALLED),
                                ErrorCodeRegistry::SETUP_ALREADY_INSTALLED,
                                409,
                            );
                        }
                        if ($targetInstalled === null) {
                            throw new SetupException(
                                ErrorText::detail('setup_state_uncertain'),
                                ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE,
                                503,
                            );
                        }
                        if (!$this->layout->isEnvWritable()) {
                            throw new SetupException(
                                ErrorText::detail('setup_config_writable_fail'),
                                ErrorCodeRegistry::VALIDATION_FAILED,
                                422,
                            );
                        }
                        $renderedEnv = SetupEnvironment::renderEnv($env);
                        SetupEnvironment::writePrivateFile($envPath, $renderedEnv);
                        $migrationDone = false;

                        try {
                            self::validateRuntimeBundledPlugins($env, $this->serverRoot, $pdo);
                            $migrationCode = ($this->runMigration)($env, $this->serverRoot, $pdo);
                            if ($migrationCode !== 0) {
                                throw new SetupException(
                                    ErrorText::detail('setup_migration_failed'),
                                    ErrorCodeRegistry::DB_CONNECTION_FAILED,
                                    422,
                                );
                            }
                            $migrationDone = true;
                            SetupCoordinator::assertHeld($pdo);

                            ($this->bootstrapBundledPlugins)($env, $this->serverRoot, $pdo);
                            $adminResult = ($this->createAdmin)(
                                $env,
                                $admin['username'],
                                $admin['password'],
                                $admin['phone'],
                                $admin['nickname'],
                                $pdo,
                            );
                            $createdUserId = $adminResult['user_id'];
                            if (!is_int($createdUserId) || $createdUserId <= 0) {
                                throw new \RuntimeException(ErrorText::detail('setup_admin_id_missing'));
                            }
                            SetupCoordinator::assertHeld($pdo);
                            SetupLock::writeCompletion($this->serverRoot, $createdUserId, $this->layout);
                            SetupToken::destroy($this->serverRoot, $this->layout);

                            return $createdUserId;
                        } catch (SetupException $error) {
                            throw $error;
                        } catch (\InvalidArgumentException $error) {
                            throw new SetupException(
                                $error->getMessage(),
                                ErrorCodeRegistry::VALIDATION_FAILED,
                                422,
                            );
                        } catch (\Throwable $error) {
                            $this->logSanitizedError('setup.install', $error, $database['DB_PASSWORD']);
                            throw new SetupException(
                                ErrorText::detail('setup_install_failed'),
                                ErrorCodeRegistry::INTERNAL_ERROR,
                                500,
                            );
                        } finally {
                            if (!$migrationDone) {
                                $this->restoreOwnedEnv($pdo, $env, $envPath, $previousEnv, $renderedEnv);
                            }
                        }
                    },
                );
            } finally {
                unset($pdo);
            }

            $reloadSignaled = ($this->signalReload)($this->serverRoot);

            return [
                'installed' => true,
                'admin_user_id' => $userId,
                'reload_signaled' => $reloadSignaled,
                'message' => ErrorText::detail($reloadSignaled ? 'setup_done_reload' : 'setup_done_no_reload'),
            ];
        } finally {
            SetupLock::releaseInstalling($lockHandle);
        }
    }

    /**
     * 严禁 fail-open：
     * 1. 已有 install.lock 或数据库已存在超管/完成记录 → 409 SETUP_ALREADY_INSTALLED；
     * 2. 存在 .env 或进程环境已配 DB_HOST/DB_URL/SAND_CRYPTO_KEY 但数据库不可达（adminExists === null）→ 503 拒绝重装。
     */
    private function assertNotInstalled(): void
    {
        if (SetupLock::completionExists($this->serverRoot, $this->layout)) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_ALREADY_INSTALLED),
                ErrorCodeRegistry::SETUP_ALREADY_INSTALLED,
                409,
            );
        }
        $adminExists = $this->adminExists();
        if ($adminExists === true) {
            throw new SetupException(
                ErrorText::forCode(ErrorCodeRegistry::SETUP_ALREADY_INSTALLED),
                ErrorCodeRegistry::SETUP_ALREADY_INSTALLED,
                409,
            );
        }
        if ($adminExists === null && $this->hasExistingConfig()) {
            throw new SetupException(
                ErrorText::detail('setup_state_uncertain'),
                ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE,
                503,
            );
        }
    }

    public function hasExistingConfig(): bool
    {
        if (is_file($this->envPath())) {
            return true;
        }
        foreach (['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY'] as $key) {
            if ($this->processEnv($key) !== '') {
                return true;
            }
        }

        return false;
    }

    private function processEnv(string $key): string
    {
        $value = getenv($key);
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
        $super = $_ENV[$key] ?? null;

        return is_string($super) ? trim($super) : '';
    }

    /** @return array<string, string> */
    private function processDatabaseEnv(): array
    {
        $keys = [
            'APP_ENV',
            'DB_TYPE',
            'DB_HOST',
            'DB_PORT',
            'DB_NAME',
            'DB_USER',
            'DB_PASSWORD',
            'DB_URL',
            'DB_TLS_MODE',
            'DB_TLS_CA',
            'DB_TLS_CERT',
            'DB_TLS_KEY',
            'DB_CONNECTION_MODE',
            'DB_ALLOW_INSECURE_TRANSPORT',
            'DB_INSECURE_TRANSPORT_REF',
        ];
        $values = [];
        foreach ($keys as $key) {
            $value = $this->processEnv($key);
            if ($value !== '') {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /** @return array<string, string> */
    private function existingEnv(): array
    {
        return $this->readExistingEnv()['values'];
    }

    /** @return array{values: array<string, string>, raw: array<string, string>} */
    private function readExistingEnv(): array
    {
        $envPath = $this->envPath();
        if (!is_file($envPath)) {
            return ['values' => [], 'raw' => []];
        }
        try {
            return SetupEnvironment::parseDotenvState($envPath);
        } catch (\Throwable $error) {
            throw new SetupException($error->getMessage(), ErrorCodeRegistry::VALIDATION_FAILED, 422);
        }
    }

    /**
     * 连接探测必须与随后写入的部署环境一致，否则生产 TLS 策略会在安装时才暴露。
     *
     * @param array<string, string> $database
     * @param array<string, string> $existing
     * @return array<string, string>
     */
    private function databaseForCheck(array $database, array $existing): array
    {
        $appEnvironment = trim($existing['APP_ENV'] ?? '');
        if ($appEnvironment !== '') {
            $database['APP_ENV'] = $appEnvironment;
        }

        return $database;
    }

    private function adminExists(): ?bool
    {
        $envPath = $this->envPath();
        if (!is_file($envPath) && !$this->hasExistingConfig()) {
            return false;
        }
        try {
            $env = is_file($envPath)
                ? SetupEnvironment::parseDotenvFile($envPath)
                : $this->processDatabaseEnv();
            if ($env === []) {
                return null;
            }
            $env['DB_CONNECT_TIMEOUT'] = '1';
            $pdo = ($this->connectDatabase)($env);
            try {
                // 检查任意未软删超管或已完成安装标记，避免因管理员临时停用解锁重装。
                $userStmt = $pdo->query('SELECT COUNT(*) FROM sand_system_user WHERE is_super AND delete_time IS NULL');
                $userCount = $userStmt === false ? 0 : $userStmt->fetchColumn();
                if (is_numeric($userCount) && (int) $userCount > 0) {
                    return true;
                }
                $installStmt = $pdo->query("SELECT COUNT(*) FROM sand_system_installation WHERE id = 1 AND setup_state = 'completed'");
                $installCount = $installStmt === false ? 0 : $installStmt->fetchColumn();

                return is_numeric($installCount) && (int) $installCount > 0;
            } finally {
                unset($pdo);
            }
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, string> $database
     */
    private function connectChecked(#[\SensitiveParameter] array $database): PDO
    {
        $database['DB_CONNECT_TIMEOUT'] = '3';
        try {
            $pdo = ($this->connectDatabase)($database);
            $pdo->query('SELECT 1');

            return $pdo;
        } catch (SetupException $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->logSanitizedError('setup.connect_db', $error, $database['DB_PASSWORD'] ?? '');
            throw new SetupException(
                $this->publicDatabaseErrorMessage($error),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_host_error')]],
            );
        }
    }

    /** 对外错误脱敏：只返回固定中文分类提示，严禁回显原始 PDO/OpenSSL/文件系统异常文本。 */
    private function publicDatabaseErrorMessage(\Throwable $error): string
    {
        $raw = $error->getMessage();
        if ($raw === 'setup_pdo_mysql_missing' || $raw === 'setup_pdo_pgsql_missing') {
            return ErrorText::detail('setup_extension_missing', ['extension' => $raw === 'setup_pdo_mysql_missing' ? 'pdo_mysql' : 'pdo_pgsql']);
        }
        $lower = strtolower($raw);
        if (str_contains($lower, 'timeout') || str_contains($lower, 'timed out')) {
            return ErrorText::detail('setup_db_timeout');
        }
        if (
            str_contains($lower, 'password authentication failed')
            || str_contains($lower, 'access denied')
            || str_contains($lower, '28p01')
            || str_contains($lower, '1045')
        ) {
            return ErrorText::detail('setup_db_auth_failed');
        }
        if (
            str_contains($lower, 'unknown database')
            || str_contains($lower, 'does not exist')
            || str_contains($lower, '3d000')
            || str_contains($lower, '1049')
        ) {
            return ErrorText::detail('setup_db_not_found');
        }
        if (
            str_contains($lower, 'ssl')
            || str_contains($lower, 'tls')
            || str_contains($lower, 'certificate')
            || str_contains($lower, 'verify-full')
        ) {
            return ErrorText::detail('setup_db_tls_failed');
        }

        return ErrorText::detail('setup_db_connection_failed');
    }

    private function logSanitizedError(string $context, \Throwable $error, #[\SensitiveParameter] string $password): void
    {
        $message = $error->getMessage();
        if ($password !== '') {
            $message = str_replace($password, '***', $message);
            $message = str_replace(rawurlencode($password), '***', $message);
        }
        error_log($context . ' ' . $error::class . ': ' . trim($message));
    }

    private function serverVersion(PDO $pdo): string
    {
        $driver = $this->pdoDriver($pdo);
        $statement = $driver === 'mysql'
            ? $pdo->query('SELECT VERSION()')
            : $pdo->query("SELECT current_setting('server_version')");
        $version = $statement === false ? '' : $statement->fetchColumn();
        if (!is_string($version) || trim($version) === '') {
            throw new SetupException(ErrorText::detail('setup_db_version_read_failed'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }

        return trim($version);
    }

    private function assertSupportedVersion(PDO $pdo, string $version): void
    {
        $driver = $this->pdoDriver($pdo);
        if (preg_match('/^(\d+)\.(\d+)/', $version, $match) !== 1) {
            throw new SetupException(ErrorText::detail('setup_db_version_invalid'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }
        if ($driver === 'mysql' && stripos($version, 'mariadb') !== false) {
            throw new SetupException(
                ErrorText::detail('setup_db_mariadb_unsupported'),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_mariadb_unsupported')]],
            );
        }
        $major = (int) $match[1];
        $minor = (int) $match[2];
        $supported = $driver === 'mysql'
            ? ($major > 8 || ($major === 8 && $minor >= 4))
            : $major >= 15;
        if (!$supported) {
            $need = ErrorText::detail($driver === 'mysql' ? 'setup_mysql_requirement' : 'setup_pgsql_requirement');
            throw new SetupException(
                ErrorText::detail('setup_db_version_low', ['version' => $version, 'need' => $need]),
                ErrorCodeRegistry::DB_CONNECTION_FAILED,
                422,
                ['db_host' => [ErrorText::detail('setup_db_version_low_field', ['need' => $need])]],
            );
        }
    }

    private function pdoDriver(PDO $pdo): string
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver) || $driver === '') {
            throw new SetupException(ErrorText::detail('setup_db_version_read_failed'), ErrorCodeRegistry::DB_CONNECTION_FAILED, 422);
        }

        return $driver;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private function databaseInput(array $body): array
    {
        /** @var array<string, list<string>> $fields */
        $fields = [];
        $type = strtolower(trim($this->stringValue($body, 'db_type', 'pgsql')));
        if (!in_array($type, ['pgsql', 'mysql'], true)) {
            $fields['db_type'][] = ErrorText::detail('setup_db_type_invalid');
            $type = 'pgsql';
        }
        $host = trim($this->stringValue($body, 'db_host'));
        if ($host === '' || strlen($host) > 255 || preg_match('/[;\x00-\x1f\x7f]/', $host) === 1) {
            $fields['db_host'][] = ErrorText::detail('setup_db_host_invalid');
        }
        $portRaw = trim($this->stringValue($body, 'db_port', $type === 'mysql' ? '3306' : '5432'));
        if (preg_match('/^\d+$/', $portRaw) !== 1 || (int) $portRaw < 1 || (int) $portRaw > 65535) {
            $fields['db_port'][] = ErrorText::detail('setup_db_port_invalid');
        }
        $name = trim($this->stringValue($body, 'db_name'));
        if ($name === '' || strlen($name) > 128 || preg_match('/[;\x00-\x1f\x7f]/', $name) === 1) {
            $fields['db_name'][] = ErrorText::detail('setup_db_name_invalid');
        }
        $user = trim($this->stringValue($body, 'db_user'));
        if ($user === '') {
            $fields['db_user'][] = ErrorText::detail('setup_db_user_required');
        } elseif (strlen($user) > 256 || preg_match('/[;\x00-\x1f\x7f]/', $user) === 1) {
            $fields['db_user'][] = ErrorText::detail('setup_db_user_invalid');
        }
        $password = $this->stringValue($body, 'db_password');
        if (strlen($password) > 256 || str_contains($password, "\0")) {
            $fields['db_password'][] = ErrorText::detail('setup_db_password_invalid');
        }

        // 严禁网页安装向导接收任意服务器绝对路径 TLS 证书参数，防 Local File Oracle 与客户端证书外带。
        $tlsMode = strtolower(trim($this->stringValue($body, 'db_tls_mode')));
        if ($tlsMode === 'verify-full') {
            $fields['db_tls_mode'][] = ErrorText::detail('setup_tls_web_forbidden');
        } elseif (!in_array($tlsMode, ['', 'disable'], true)) {
            $fields['db_tls_mode'][] = ErrorText::detail('setup_db_tls_mode_invalid');
        }
        foreach (['db_tls_ca', 'db_tls_cert', 'db_tls_key'] as $key) {
            if (trim($this->stringValue($body, $key)) !== '') {
                $fields[$key][] = ErrorText::detail('setup_tls_web_forbidden');
            }
        }
        if ($fields !== []) {
            throw SetupException::validation($fields);
        }

        return [
            'DB_TYPE' => $type,
            'DB_HOST' => $host,
            'DB_PORT' => $portRaw,
            'DB_NAME' => $name,
            'DB_USER' => $user,
            'DB_PASSWORD' => $password,
            'DB_TLS_MODE' => $tlsMode,
            'DB_TLS_CA' => '',
            'DB_TLS_CERT' => '',
            'DB_TLS_KEY' => '',
            'DB_CONNECT_TIMEOUT' => '3',
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{username: string, phone: string, nickname: string, password: string}
     */
    private function adminInput(array $body): array
    {
        /** @var array<string, list<string>> $fields */
        $fields = [];
        $username = trim($this->stringValue($body, 'admin_username'));
        if (preg_match('/^[A-Za-z0-9_]{4,20}$/', $username) !== 1) {
            $fields['admin_username'][] = ErrorText::detail('setup_admin_username_invalid');
        }
        $phone = trim($this->stringValue($body, 'admin_phone'));
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            $fields['admin_phone'][] = ErrorText::detail('setup_admin_phone_invalid');
        }
        if (preg_match('/\A[0-9]{11}\z/', $username) === 1 && $username !== $phone) {
            $fields['admin_username'][] = ErrorText::detail('setup_admin_numeric_username');
        }
        $nickname = trim($this->stringValue($body, 'admin_nickname'));
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            $fields['admin_nickname'][] = ErrorText::detail('setup_admin_nickname_invalid');
        }
        $password = $this->stringValue($body, 'admin_password');
        if (mb_strlen($password, 'UTF-8') < 12 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            $fields['admin_password'][] = ErrorText::detail('setup_admin_password_invalid');
        }
        if (strcasecmp($password, $username) === 0) {
            $fields['admin_password'][] = ErrorText::detail('setup_admin_password_same');
        }
        if ($this->isWeakPassword($password)) {
            $fields['admin_password'][] = ErrorText::detail('setup_admin_password_weak');
        }
        if ($fields !== []) {
            throw SetupException::validation($fields);
        }

        return ['username' => $username, 'phone' => $phone, 'nickname' => $nickname, 'password' => $password];
    }

    /**
     * 后台访问地址必须由安装表单显式提交并严格按 CsrfConfig::parseStrictOrigin() 校验，
     * 严禁从 HTTP Origin 请求头自动推导写入 SAND_SITE_ORIGIN。
     *
     * @param array<string, mixed> $body
     */
    private function siteOriginInput(array $body): string
    {
        $raw = trim($this->stringValue($body, 'site_origin'));
        $parsed = $raw === '' ? null : CsrfConfig::parseStrictOrigin($raw);
        if ($parsed === null) {
            throw SetupException::validation([
                'site_origin' => [ErrorText::detail('setup_site_origin_invalid')],
            ]);
        }

        return $parsed;
    }

    private function isWeakPassword(#[\SensitiveParameter] string $password): bool
    {
        if (WeakPasswordRuntime::isWeak($password)) {
            return true;
        }
        if (WeakPasswordRuntime::ready()) {
            return false;
        }
        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resource' . DIRECTORY_SEPARATOR . 'security' . DIRECTORY_SEPARATOR . 'weak-passwords.txt';

        return WeakPasswordList::fromFile($path)->isWeak($password);
    }

    /** @param array<string, mixed> $body */
    private function stringValue(array $body, string $key, string $default = ''): string
    {
        $value = $body[$key] ?? $default;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $default;
    }

    private function envPath(): string
    {
        return $this->layout->envFile;
    }

    /**
     * 失锁后须用新会话抢到锁并确认目标库仍未装完才还原，避免删掉接手者写下的 .env。
     *
     * @param array<string, string> $env
     */
    private function restoreOwnedEnv(PDO $session, #[\SensitiveParameter] array $env, string $envPath, ?string $previousEnv, string $renderedEnv): void
    {
        if (SetupCoordinator::isHeld($session)) {
            $this->restoreEnv($envPath, $previousEnv, $renderedEnv);

            return;
        }
        try {
            $fresh = $this->connectChecked($env);
            SetupCoordinator::runExclusive($fresh, function () use ($fresh, $envPath, $previousEnv, $renderedEnv): void {
                if (SetupCoordinator::installationCompleted($fresh) === false) {
                    $this->restoreEnv($envPath, $previousEnv, $renderedEnv);
                }
            });
        } catch (\Throwable) {
            // 无法确认归属时保留现有配置。
        }
    }

    private function restoreEnv(string $envPath, ?string $previousEnv, string $renderedEnv): void
    {
        $current = is_file($envPath) ? file_get_contents($envPath) : false;
        if (!is_string($current) || !hash_equals($renderedEnv, $current)) {
            return;
        }
        if ($previousEnv === null) {
            @unlink($envPath);
            return;
        }
        SetupEnvironment::writePrivateFile($envPath, $previousEnv);
    }
}
