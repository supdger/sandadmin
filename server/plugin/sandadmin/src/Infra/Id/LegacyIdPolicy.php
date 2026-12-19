<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 存量自增表切换到应用发号的过渡策略。
 * compat 保留各 writer 在既有方言下的原行为；leased 只对 id-strategy.json
 * 登记的受控表发号。策略进程内只装配一次，证据必须把目标库、发行版、
 * 存量下界、writer 清单与旧 writer 排干记录绑定到同一次签核；启动期再
 * 实读水位，区分尚未切换、已切换重启和 task_run 延期推进三种状态。
 */
final class LegacyIdPolicy
{
    public const TABLE_FILE = 'sand_system_file';
    public const TABLE_SESSION = 'sand_system_session';
    public const TABLE_LIFECYCLE_REQUEST = 'sand_system_lifecycle_request';
    public const TABLE_AUDIT_LOG = 'sand_system_audit_log';
    public const TABLE_IDEMPOTENCY_KEY = 'sand_system_idempotency_key';
    public const TABLE_TASK_RUN = 'sand_system_task_run';

    public const WRITER_USER_EXPORT_TASK = 'Sandadmin\\Module\\Org\\UserService::export';
    public const WRITER_USER_EXPORT_FILE = 'Sandadmin\\Module\\Org\\UserExportFile::write';
    public const WRITER_PACKAGE_STORE = 'Sandadmin\\Module\\Package\\PackageOps::storePackage';
    public const WRITER_USER_SESSION = 'Sandadmin\\Module\\Org\\UserService::issueSession';

    private const MODE_COMPAT = 'compat';
    private const MODE_LEASED = 'leased';

    private const EXPECTED_CONTROLLED_TABLES = [
        self::TABLE_FILE,
        self::TABLE_SESSION,
        self::TABLE_LIFECYCLE_REQUEST,
        self::TABLE_AUDIT_LOG,
        self::TABLE_IDEMPOTENCY_KEY,
    ];

    /** compat 下仍显式发号的存量 MySQL 写点； leased 再扩大到受控表全集。 */
    private const COMPAT_MYSQL_WRITERS = [
        self::TABLE_FILE => [
            self::WRITER_USER_EXPORT_FILE,
            self::WRITER_PACKAGE_STORE,
        ],
        self::TABLE_SESSION => [
            self::WRITER_USER_SESSION,
        ],
        self::TABLE_TASK_RUN => [
            self::WRITER_USER_EXPORT_TASK,
        ],
    ];

    /** @var list<string> */
    private readonly array $controlledTables;

    /** @var array<string, list<string>> */
    private readonly array $writers;

    /**
     * @param list<string> $controlledTables
     * @param array<string, list<string>> $writers
     */
    private function __construct(
        private readonly string $mode,
        private readonly ?int $floor,
        private readonly ?string $evidence,
        array $controlledTables,
        array $writers,
    ) {
        $this->controlledTables = $controlledTables;
        $this->writers = $writers;
    }

    /**
     * 生产启动由 LegacyIdGuard 传入物理目标摘要；无上下文时 leased 必失败。
     * @param array<string, array{max_id:string,next_value:string,sequence_stable:bool}>|null $actualWatermarks 启动期实读水位
     * @param array<string, mixed>|null $activation 目标库内已核验的首次激活登记
     */
    public static function fromEnvironment(?string $targetDigest = null, ?array $actualWatermarks = null, ?array $activation = null): self
    {
        return self::fromArray([
            'mode' => self::env('DB_LEGACY_SNOWFLAKE_MODE'),
            'floor' => self::env('DB_LEGACY_SNOWFLAKE_FLOOR'),
            'evidence' => self::env('DB_LEGACY_SNOWFLAKE_EVIDENCE'),
            'tables' => self::env('DB_LEGACY_SNOWFLAKE_TABLES'),
            'task_run_activation' => self::env('DB_LEGACY_SNOWFLAKE_TASK_RUN'),
            'drain_proof_file' => self::env('DB_LEGACY_SNOWFLAKE_DRAIN_FILE'),
            'signing_pubkey' => self::env('DB_LEGACY_SNOWFLAKE_SIGNING_PUBKEY'),
            'app_env' => self::env('APP_ENV'),
            'target_digest' => $targetDigest,
            'actual_watermarks' => $actualWatermarks,
            'activation' => $activation,
        ]);
    }

    /**
     * 按当前进程数据库连接装配策略。leased 首次启动先要求实读水位与排干证明一致，
     * 再把签核绑定写入目标库激活登记；后续重启必须读到同一登记，不能靠大 id 猜测已切换。
     */
    public static function mountPdo(?\PDO $pdo): void
    {
        $targetDigest = null;
        $actualWatermarks = null;
        $activation = null;
        $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
        $leased = is_string($mode) && trim($mode) === self::MODE_LEASED;
        if ($leased) {
            if (!$pdo instanceof \PDO) {
                throw new SnowflakeConfigException('leased 模式缺少可探测的数据库物理目标');
            }
            $targetDigest = LegacyIdTarget::digestPdo($pdo);
            $actualWatermarks = LegacyIdWatermark::readPdo($pdo);
            $activation = LegacyIdActivation::readPdo($pdo);
        }
        $policy = self::fromEnvironment($targetDigest, $actualWatermarks, $activation);
        if ($leased && $activation === null) {
            // 到这里说明首次启动的水位核对已经通过；登记只许插入不许覆盖，随后复读防并发抢写。
            LegacyIdActivation::ensurePdo($pdo, self::buildActivationBinding($policy));
            $activation = LegacyIdActivation::readPdo($pdo);
            $policy = self::fromEnvironment($targetDigest, $actualWatermarks, $activation);
        }
        // compat 不携带目标证据，可在无发号器的只读 CLI 按环境重建； leased 只有在
        // 发号许可生命周期已经存在时才托管。无许可 CLI 只做启动校验，controlled writer 随后仍 fail-closed。
        if (SnowflakeRuntime::hasGenerator()) {
            self::mount($policy);
        }
    }

    /** 装配进程内唯一不可变策略；宿主是发号许可实例，策略随许可生命周期一起销毁。 */
    public static function mount(self $policy): void
    {
        SnowflakeRuntime::mountLegacyIdPolicy($policy);
    }

    /** writer 统一取启动装配结果。裸 CLI 只允许落到 compat；leased 必须先由启动门禁装入许可生命周期。 */
    public static function current(): self
    {
        $current = SnowflakeRuntime::legacyIdPolicy();
        if ($current instanceof self) {
            return $current;
        }
        $mode = getenv('DB_LEGACY_SNOWFLAKE_MODE');
        if (is_string($mode) && trim($mode) === self::MODE_LEASED) {
            throw new SnowflakeConfigException('leased 模式缺少发号许可托管的存量编号策略');
        }

        return self::fromEnvironment();
    }

    /**
     * task_run 仍处于延期激活集合：该表的 writer 判定在 compat 与 leased 下完全一致，
     * 因此无许可 CLI 可用 compat 清单判定；需要显式取号的 writer 仍会在 nextFor 处因无许可失败。
     */
    public static function currentForTaskRun(): self
    {
        $current = SnowflakeRuntime::legacyIdPolicy();
        if ($current instanceof self) {
            return $current;
        }

        return self::fromArray(['mode' => self::MODE_COMPAT]);
    }

    /** 测试隔离专用；生产运行期不得调用。 */
    public static function resetForTests(): void
    {
        SnowflakeRuntime::clearLegacyPolicy();
    }

    /**
     * 无 I/O 运行期就绪判定：compat 不依赖数据库装配；leased 必须已在当前发号许可上托管策略。
     */
    public static function isReady(): bool
    {
        $mode = self::env('DB_LEGACY_SNOWFLAKE_MODE');
        if (!is_string($mode) || trim($mode) !== self::MODE_LEASED) {
            return true;
        }
        $mounted = SnowflakeRuntime::legacyIdPolicy();

        return $mounted instanceof self && $mounted->isLeased();
    }

    /**
     * @param array<string, mixed> $config 测试与启动配置入口；键名与 fromEnvironment 一致
     */
    public static function fromArray(array $config): self
    {
        [$controlledTables, $writers] = self::manifestControlledTables();
        $mode = $config['mode'] ?? null;
        if ($mode === null || $mode === '') {
            $mode = self::MODE_COMPAT;
        }
        if (!is_string($mode) || !in_array($mode, [self::MODE_COMPAT, self::MODE_LEASED], true)) {
            throw new SnowflakeConfigException('DB_LEGACY_SNOWFLAKE_MODE 只支持 compat 或 leased');
        }

        $floor = self::floorValue($config['floor'] ?? null);
        $evidence = self::evidenceValue($config['evidence'] ?? null);
        if (self::truthy($config['task_run_activation'] ?? null)) {
            throw new SnowflakeConfigException('task_run 尚未完成安全发号交接，本期禁止激活统一雪花');
        }
        self::assertTableSelection($config['tables'] ?? null, $controlledTables);

        if ($mode === self::MODE_LEASED) {
            if ($floor === null) {
                throw new SnowflakeConfigException('leased 模式缺少 DB_LEGACY_SNOWFLAKE_FLOOR 正十进制下界');
            }
            if ($evidence === null) {
                throw new SnowflakeConfigException('leased 模式缺少经签核的切换证据');
            }
            self::assertEvidenceBinding($evidence, $floor, $writers, $config);
        }

        return new self($mode, $floor, $evidence, $controlledTables, $writers);
    }

    /**
     * 判断 writer 本期是否应显式绑定 id。compat 只保留基线已经存在的 MySQL
     * 显式雪花写点；leased 才覆盖本期受控表全集。task_run 其余 writer 继续默认取号。
     */
    public function useExplicitId(string $table, string $writer, bool $isMysql = false): bool
    {
        if (in_array($table, $this->controlledTables, true)) {
            $this->assertWriter($table, $writer);
            if ($this->mode === self::MODE_LEASED) {
                return true;
            }

            return $isMysql && in_array($writer, self::COMPAT_MYSQL_WRITERS[$table] ?? [], true);
        }
        if ($table === self::TABLE_TASK_RUN) {
            $this->assertWriter($table, $writer);

            return $isMysql && in_array($writer, self::COMPAT_MYSQL_WRITERS[self::TABLE_TASK_RUN], true);
        }

        return false;
    }

    /**
     * 取过渡写入号。内部唯一发号来源是 SnowflakeRuntime::next()；
     * 新号没有越过签核下界时按发号失败处理，绝不循环取号等待越界。
     */
    public function nextFor(string $table, string $writer = '', bool $isMysql = false): int
    {
        $isControlled = in_array($table, $this->controlledTables, true);
        if (!$isControlled && $table !== self::TABLE_TASK_RUN) {
            throw new \RuntimeException('表未登记为存量编号切换受控表');
        }
        if (!$this->useExplicitId($table, $writer, $isMysql)) {
            throw new \RuntimeException('当前模式不允许该 writer 显式发号');
        }

        $id = SnowflakeRuntime::next();
        if ($this->mode === self::MODE_LEASED && $isControlled && $this->floor !== null && $id <= $this->floor) {
            throw new \RuntimeException('新发号未越过已签核的存量编号下界，拒绝写入');
        }

        return $id;
    }

    public function isLeased(): bool
    {
        return $this->mode === self::MODE_LEASED;
    }

    /** 供切换审计登记引用；返回值只是签核凭据索引，不含密钥材料。 */
    public function evidenceReference(): ?string
    {
        return $this->evidence;
    }

    /** 本期需要核验排干水位的受控表与延期 task_run 全集。
     * @return list<string>
     */
    public static function listWatermarkTables(): array
    {
        return array_merge(self::EXPECTED_CONTROLLED_TABLES, [self::TABLE_TASK_RUN]);
    }

    /** 当前仓内受控 writer 清单摘要，供签核证据与排干证明共同绑定。 */
    public static function writerInventoryDigest(): string
    {
        [$controlled, $writers] = self::manifestControlledTables();
        $inventory = [];
        foreach (self::listWatermarkTables() as $table) {
            $entries = $writers[$table];
            sort($entries);
            $inventory[$table] = $entries;
        }
        ksort($inventory);
        $encoded = json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new SnowflakeConfigException('无法序列化 writer 清单摘要');
        }

        return 'sha256:' . hash('sha256', $encoded);
    }

    /** 当前迁移文件的最新 release_version；证据必须绑定同一发行版。 */
    public static function releaseVersion(): string
    {
        $files = glob(dirname(__DIR__, 3) . '/database/migrations/[0-9][0-9][0-9][0-9]_*.sql');
        if (!is_array($files) || $files === []) {
            throw new SnowflakeConfigException('缺少宿主迁移文件，无法确认发行版');
        }
        $release = null;
        foreach ($files as $file) {
            if (str_ends_with($file, '.down.sql')) {
                continue;
            }
            $head = file_get_contents($file, false, null, 0, 2048);
            if (!is_string($head) || preg_match('/迁移版本（release_version）：\s*([0-9][0-9A-Za-z.\-]*)/', $head, $match) !== 1) {
                throw new SnowflakeConfigException('迁移文件头缺少 release_version：' . basename($file));
            }
            if ($release === null || version_compare($match[1], $release, '>')) {
                $release = $match[1];
            }
        }
        if ($release === null) {
            throw new SnowflakeConfigException('无法从迁移文件确认发行版');
        }

        return $release;
    }

    private function assertWriter(string $table, string $writer): void
    {
        $known = $this->writers[$table] ?? [];
        if (!in_array($writer, $known, true)) {
            throw new \RuntimeException('发现未登记的存量编号 writer，冻结切换写入');
        }
    }

    /**
     * @param array<string, list<string>> $writers
     * @param array<string, mixed> $config
     */
    private static function assertEvidenceBinding(string $evidence, int $floor, array $writers, array $config): void
    {
        $parts = self::evidenceParts($evidence);
        foreach (['target', 'release', 'floor', 'writers', 'drain', 'recovery', 'approval'] as $required) {
            if (($parts[$required] ?? '') === '') {
                throw new SnowflakeConfigException('切换证据缺少 ' . $required . ' 绑定字段');
            }
        }
        $targetDigest = $config['target_digest'] ?? null;
        if (!is_string($targetDigest) || preg_match('/^sha256:[0-9a-f]{64}$/', $targetDigest) !== 1) {
            throw new SnowflakeConfigException('leased 模式缺少启动期探测的物理目标摘要');
        }
        if ($parts['target'] !== $targetDigest) {
            throw new SnowflakeConfigException('切换证据目标摘要与当前物理数据库不一致');
        }
        $release = is_string($config['release_version'] ?? null) && $config['release_version'] !== ''
            ? $config['release_version']
            : self::releaseVersion();
        if ($parts['release'] !== $release) {
            throw new SnowflakeConfigException('切换证据发行版与当前迁移发行版不一致');
        }
        if ($parts['floor'] !== (string) $floor) {
            throw new SnowflakeConfigException('切换证据下界与 DB_LEGACY_SNOWFLAKE_FLOOR 不一致');
        }
        if ($parts['writers'] !== self::writerInventoryDigest()) {
            throw new SnowflakeConfigException('切换证据 writer 清单摘要与当前仓内登记不一致');
        }
        self::assertReference($parts['recovery'], 'recovery');
        self::assertReference($parts['approval'], 'approval');
        $activated = self::assertActivation($config['activation'] ?? null, $parts, $floor, $release);
        self::assertDrainProof(
            $parts,
            $floor,
            $release,
            $config['drain_proof_file'] ?? null,
            $config['actual_watermarks'] ?? null,
            $activated,
            $config['signing_pubkey'] ?? null,
            $config['app_env'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    private static function buildActivationBinding(self $policy): array
    {
        $evidence = $policy->evidenceReference();
        $floor = $policy->floor;
        if ($evidence === null || $floor === null) {
            throw new SnowflakeConfigException('compat 模式禁止写入存量编号激活登记');
        }
        $parts = self::evidenceParts($evidence);

        return [
            'version' => 1,
            'target' => $parts['target'],
            'release' => $parts['release'],
            'floor' => (string) $floor,
            'writers' => $parts['writers'],
            'drain' => $parts['drain'],
            'recovery' => $parts['recovery'],
            'approval' => $parts['approval'],
            'activated_epoch_seconds' => time(),
        ];
    }

    /**
     * 已有激活登记必须和本次签核逐字段一致；返回是否可按已激活重启处理。
     *
     * @param array<string, string> $parts
     */
    private static function assertActivation(mixed $value, array $parts, int $floor, string $release): bool
    {
        if ($value === null) {
            return false;
        }
        if (!is_array($value)) {
            throw new SnowflakeConfigException('存量编号激活登记结构不正确');
        }
        if (($value['version'] ?? null) !== 1) {
            throw new SnowflakeConfigException('存量编号激活登记版本不受支持');
        }
        $activatedAt = $value['activated_epoch_seconds'] ?? null;
        if (!is_int($activatedAt) || $activatedAt < 1) {
            throw new SnowflakeConfigException('存量编号激活登记缺少有效激活时间');
        }
        $expected = [
            'target' => $parts['target'],
            'release' => $release,
            'floor' => (string) $floor,
            'writers' => $parts['writers'],
            'drain' => $parts['drain'],
            'recovery' => $parts['recovery'],
            'approval' => $parts['approval'],
        ];
        foreach ($expected as $field => $wanted) {
            if (($value[$field] ?? null) !== $wanted) {
                throw new SnowflakeConfigException('存量编号激活登记未绑定当前 ' . $field);
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $parts
     */
    private static function assertDrainProof(
        array $parts,
        int $floor,
        string $release,
        mixed $fileValue,
        mixed $actualWatermarks,
        bool $activated,
        mixed $signingPubkey = null,
        mixed $appEnv = null,
    ): void {
        if (!is_string($fileValue) || trim($fileValue) === '') {
            throw new SnowflakeConfigException('leased 模式缺少 DB_LEGACY_SNOWFLAKE_DRAIN_FILE 旧 writer 排干证明');
        }
        $path = trim($fileValue);
        $raw = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($raw) || $raw === '') {
            throw new SnowflakeConfigException('旧 writer 排干证明不可读');
        }
        try {
            $proof = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new SnowflakeConfigException('旧 writer 排干证明不是合法 JSON', 0, $error);
        }
        if (!is_array($proof)) {
            throw new SnowflakeConfigException('旧 writer 排干证明结构不正确');
        }
        $expected = [
            'target' => $parts['target'],
            'release' => $release,
            'floor' => (string) $floor,
            'writers' => self::writerInventoryDigest(),
            'recovery' => $parts['recovery'],
            'approval' => $parts['approval'],
        ];
        foreach ($expected as $field => $value) {
            if (($proof[$field] ?? null) !== $value) {
                throw new SnowflakeConfigException('旧 writer 排干证明未绑定当前 ' . $field);
            }
        }
        if (($proof['version'] ?? null) !== 2) {
            throw new SnowflakeConfigException('旧 writer 排干证明必须使用 version=2 的水位结构');
        }
        $observedAt = $proof['observed_epoch_seconds'] ?? null;
        $drainedAt = $proof['drained_epoch_seconds'] ?? null;
        if (!is_int($observedAt) || $observedAt < 1 || !is_int($drainedAt) || $drainedAt < $observedAt) {
            throw new SnowflakeConfigException('旧 writer 排干证明缺少有效观测/排干时间');
        }
        self::assertWriterShutdown($proof['writer_shutdown'] ?? null);
        self::assertDrainWatermarks($proof['tables'] ?? null, $floor, $actualWatermarks, $activated);
        self::assertTrustedSignature($proof, $signingPubkey, $appEnv);
        $digest = 'sha256:' . hash('sha256', $raw);
        if ($parts['drain'] !== $digest) {
            throw new SnowflakeConfigException('切换证据 drain 摘要不是当前排干证明文件');
        }
    }

    /**
     * 核验审批与停机引用的可信签核来源：
     * - 生产环境必须配置 Ed25519 签核公钥（DB_LEGACY_SNOWFLAKE_SIGNING_PUBKEY）并校验排干证明签名；
     * - 非生产环境只要配置了公钥或证明携带 signature 字段，同样严格验签，拒绝伪造签核。
     *
     * @param array<array-key, mixed> $proof
     */
    private static function assertTrustedSignature(array $proof, mixed $signingPubkey, mixed $appEnv): void
    {
        $env = is_string($appEnv) ? strtolower(trim($appEnv)) : '';
        $isProduction = in_array($env, ['prod', 'production'], true);
        $pubkeyBase64 = is_string($signingPubkey) ? trim($signingPubkey) : '';
        $signatureBase64 = is_string($proof['signature'] ?? null) ? trim($proof['signature']) : '';

        if ($isProduction && $pubkeyBase64 === '') {
            throw new SnowflakeConfigException('生产环境 leased 切换必须配置可信签核公钥 DB_LEGACY_SNOWFLAKE_SIGNING_PUBKEY');
        }
        if ($pubkeyBase64 === '' && $signatureBase64 === '') {
            return;
        }
        if ($pubkeyBase64 === '' || $signatureBase64 === '') {
            throw new SnowflakeConfigException('排干证明签核公钥与签名必须同时存在且合法');
        }
        $pubkey = base64_decode($pubkeyBase64, true);
        $signature = base64_decode($signatureBase64, true);
        if (!is_string($pubkey) || strlen($pubkey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new SnowflakeConfigException('可信签核公钥格式非法');
        }
        if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new SnowflakeConfigException('排干证明签核签名格式非法');
        }
        $payload = $proof;
        unset($payload['signature']);
        self::recursiveKeySort($payload);
        try {
            $canonical = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $error) {
            throw new SnowflakeConfigException('排干证明载荷无法规范化验签', 0, $error);
        }
        if (!sodium_crypto_sign_verify_detached($signature, $canonical, $pubkey)) {
            throw new SnowflakeConfigException('排干证明（含审批与停机引用）可信签核验签失败');
        }
    }

    /** @param array<array-key, mixed> $data */
    private static function recursiveKeySort(array &$data): void
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as &$value) {
            if (is_array($value)) {
                self::recursiveKeySort($value);
            }
        }
    }

    /** writer_shutdown 必须把“哪些 writer 已停”绑定到同一份仓内清单与独立停止记录。 */
    private static function assertWriterShutdown(mixed $value): void
    {
        if (!is_array($value)) {
            throw new SnowflakeConfigException('旧 writer 排干证明缺少 writer_shutdown 结构');
        }
        $reference = $value['reference'] ?? null;
        if (!is_string($reference)) {
            throw new SnowflakeConfigException('旧 writer 排干证明缺少 writer_shutdown.reference');
        }
        self::assertReference($reference, 'writer_shutdown.reference');
        if (($value['writers'] ?? null) !== self::writerInventoryDigest()) {
            throw new SnowflakeConfigException('writer_shutdown 未绑定当前 writer 清单');
        }
        $stoppedAt = $value['stopped_epoch_seconds'] ?? null;
        if (!is_int($stoppedAt) || $stoppedAt < 1) {
            throw new SnowflakeConfigException('writer_shutdown 缺少有效停止时间');
        }
    }

    /** 每表水位防止只凭一句“已排干”切换；未切换表必须与启动实读一致。 */
    private static function assertDrainWatermarks(mixed $value, int $floor, mixed $actualValue, bool $activated): void
    {
        if (!is_array($value)) {
            throw new SnowflakeConfigException('旧 writer 排干证明缺少 tables 水位结构');
        }
        [, $writers] = self::manifestControlledTables();
        $expectedTables = self::listWatermarkTables();
        sort($expectedTables);
        $actualTables = array_keys($value);
        sort($actualTables);
        if ($actualTables !== $expectedTables) {
            throw new SnowflakeConfigException('旧 writer 排干证明 tables 与受控/延期表集合不一致');
        }
        $actualRows = self::normalizeActualRows($actualValue, $expectedTables);
        foreach ($expectedTables as $table) {
            $row = $value[$table] ?? null;
            if (!is_array($row)) {
                throw new SnowflakeConfigException('旧 writer 排干证明缺少 ' . $table . ' 水位');
            }
            $maxId = self::parseProofDecimal($row['max_id'] ?? null, $table . '.max_id', true);
            $nextValue = self::parseProofDecimal($row['next_value'] ?? null, $table . '.next_value', false);
            if ($maxId > $floor || $nextValue > $floor) {
                throw new SnowflakeConfigException('旧 writer 排干证明 ' . $table . ' 水位超过签核 floor');
            }
            $actualRow = $actualRows[$table];
            $writerCount = $row['writer_count'] ?? null;
            if (!is_int($writerCount) || $writerCount !== count($writers[$table] ?? [])) {
                throw new SnowflakeConfigException('旧 writer 排干证明 ' . $table . ' writer_count 与清单不一致');
            }
            if ($table === self::TABLE_TASK_RUN) {
                // task_run 本期未切换：激活后默认取号和既有 MySQL 导出雪花都允许继续前进。
                // 首次登记前仍不得让延期表越过签核 floor，否则 proof 已失去排干边界意义。
                if (!$activated && ((int) $actualRow['max_id'] > $floor || (int) $actualRow['next_value'] > $floor)) {
                    throw new SnowflakeConfigException('延期 task_run 实读水位超过签核 floor');
                }
                continue;
            }
            if (!$activated && ($maxId !== $actualRow['max_id'] || $nextValue !== $actualRow['next_value'])) {
                // 没有目标库激活登记时，任何水位漂移都按旧 writer 晚到处理；不能用大 id 猜测已切换。
                throw new SnowflakeConfigException('旧 writer 排干证明 ' . $table . ' 水位与启动实测数据库不一致');
            }
            if ($activated && $actualRow['sequence_stable'] && $nextValue !== $actualRow['next_value']) {
                // PostgreSQL 显式雪花不推进 identity；激活后默认序列再动说明有绕过门禁的默认写。
                throw new SnowflakeConfigException('受控表 ' . $table . ' 激活后默认序列发生未授权推进');
            }
        }
    }

    /**
     * @param list<string> $expectedTables
     * @return array<string, array{max_id:string,next_value:string,sequence_stable:bool}>
     */
    private static function normalizeActualRows(mixed $value, array $expectedTables): array
    {
        if (!is_array($value)) {
            throw new SnowflakeConfigException('leased 模式缺少启动期实读数据库水位');
        }
        $actualTables = array_keys($value);
        sort($actualTables);
        if ($actualTables !== $expectedTables) {
            throw new SnowflakeConfigException('启动期实读水位表集合与受控/延期表集合不一致');
        }
        $rows = [];
        foreach ($expectedTables as $table) {
            $row = $value[$table] ?? null;
            if (!is_array($row)) {
                throw new SnowflakeConfigException('启动期实读水位缺少 ' . $table);
            }
            $sequenceStable = $row['sequence_stable'] ?? null;
            if (!is_bool($sequenceStable)) {
                throw new SnowflakeConfigException('启动期实读水位缺少 ' . $table . ' 序列推进语义');
            }
            $rows[$table] = [
                'max_id' => self::parseProofDecimal($row['max_id'] ?? null, 'actual.' . $table . '.max_id', true),
                'next_value' => self::parseProofDecimal($row['next_value'] ?? null, 'actual.' . $table . '.next_value', false),
                'sequence_stable' => $sequenceStable,
            ];
        }

        return $rows;
    }

    private static function parseProofDecimal(mixed $value, string $field, bool $allowZero): string
    {
        if (!is_string($value) || preg_match($allowZero ? '/^(0|[1-9][0-9]*)$/' : '/^[1-9][0-9]*$/', $value) !== 1) {
            throw new SnowflakeConfigException('旧 writer 排干证明 ' . $field . ' 必须是十进制字符串');
        }
        if (strlen($value) > 18) {
            throw new SnowflakeConfigException('旧 writer 排干证明 ' . $field . ' 超出 bigint 安全范围');
        }

        return $value;
    }

    /** @return array{0: list<string>, 1: array<string, list<string>>} */
    private static function manifestControlledTables(): array
    {
        $path = dirname(__DIR__, 3) . '/database/id-strategy.json';
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new SnowflakeConfigException('缺少 server/plugin/sandadmin/database/id-strategy.json 编号策略清单');
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new SnowflakeConfigException('编号策略清单不是合法 JSON', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new SnowflakeConfigException('编号策略清单结构不正确');
        }
        $controlled = self::stringList($decoded['controlled_tables'] ?? null, 'controlled_tables');
        $expected = self::EXPECTED_CONTROLLED_TABLES;
        $selected = $controlled;
        sort($expected);
        sort($selected);
        if ($selected !== $expected) {
            throw new SnowflakeConfigException('编号策略清单的受控表集合与本期契约不一致');
        }
        $deferred = self::stringList($decoded['deferred_tables'] ?? null, 'deferred_tables');
        if ($deferred !== [self::TABLE_TASK_RUN]) {
            throw new SnowflakeConfigException('task_run 必须留在延期激活集合');
        }
        $tables = $decoded['tables'] ?? null;
        if (!is_array($tables)) {
            throw new SnowflakeConfigException('编号策略清单缺少 tables');
        }
        $writers = [];
        foreach (self::listWatermarkTables() as $table) {
            $entry = $tables[$table] ?? null;
            if (!is_array($entry)) {
                throw new SnowflakeConfigException('编号策略清单缺少受控表 ' . $table);
            }
            foreach (['physical_key', 'write_strategy', 'target_strategy', 'cutover_gate'] as $field) {
                if (!is_string($entry[$field] ?? null) || $entry[$field] === '') {
                    throw new SnowflakeConfigException('编号策略清单字段不完整：' . $table . '.' . $field);
                }
            }
            $writers[$table] = self::stringList($entry['writers'] ?? null, $table . '.writers');
        }

        return [$controlled, $writers];
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $label): array
    {
        if (!is_array($value)) {
            throw new SnowflakeConfigException('编号策略清单字段不是数组：' . $label);
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new SnowflakeConfigException('编号策略清单字段含空字符串：' . $label);
            }
            if (in_array($item, $items, true)) {
                throw new SnowflakeConfigException('编号策略清单字段重复：' . $label);
            }
            $items[] = $item;
        }

        return $items;
    }

    private static function floorValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            if ($value < 1) {
                throw new SnowflakeConfigException('DB_LEGACY_SNOWFLAKE_FLOOR 必须是正十进制整数');
            }

            return $value;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/', trim($value)) !== 1) {
            throw new SnowflakeConfigException('DB_LEGACY_SNOWFLAKE_FLOOR 必须是正十进制字符串');
        }
        $digits = trim($value);
        $maxDigits = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($maxDigits) || (strlen($digits) === strlen($maxDigits) && strcmp($digits, $maxDigits) > 0)) {
            throw new SnowflakeConfigException('DB_LEGACY_SNOWFLAKE_FLOOR 超出 PHP int64 范围');
        }

        return (int) $digits;
    }

    private static function evidenceValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new SnowflakeConfigException('切换证据必须是字符串引用');
        }
        $evidence = trim($value);
        if ($evidence === '' || strlen($evidence) > 768 || preg_match('/[\x00-\x1F\x7F]/', $evidence) === 1) {
            throw new SnowflakeConfigException('切换证据引用格式不正确');
        }
        self::evidenceParts($evidence);

        return $evidence;
    }

    /** @return array<string, string> */
    private static function evidenceParts(string $evidence): array
    {
        $parts = [];
        foreach (explode(';', $evidence) as $piece) {
            $pair = explode('=', trim($piece), 2);
            if (count($pair) !== 2 || trim($pair[0]) === '') {
                throw new SnowflakeConfigException('切换证据字段必须是 key=value 形式');
            }
            $key = trim($pair[0]);
            if (array_key_exists($key, $parts)) {
                throw new SnowflakeConfigException('切换证据字段重复：' . $key);
            }
            $parts[$key] = trim($pair[1]);
        }

        return $parts;
    }

    private static function assertReference(string $value, string $field): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{7,159}$/', $value) !== 1) {
            throw new SnowflakeConfigException('切换证据 ' . $field . ' 引用格式不正确');
        }
    }

    /** @param list<string> $controlledTables */
    private static function assertTableSelection(mixed $value, array $controlledTables): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (is_string($value)) {
            $selected = [];
            foreach (explode(',', $value) as $piece) {
                $table = trim($piece);
                if ($table !== '') {
                    $selected[] = $table;
                }
            }
        } elseif (is_array($value)) {
            $selected = self::stringList($value, 'tables');
        } else {
            throw new SnowflakeConfigException('DB_LEGACY_SNOWFLAKE_TABLES 必须是逗号分隔表名');
        }
        if (in_array(self::TABLE_TASK_RUN, $selected, true)) {
            throw new SnowflakeConfigException('task_run 尚未完成安全发号交接，本期禁止激活统一雪花');
        }
        $expected = $controlledTables;
        sort($expected);
        sort($selected);
        if ($selected !== [] && $selected !== $expected) {
            throw new SnowflakeConfigException('编号切换表集合必须恰为受控表全集');
        }
    }

    private static function truthy(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === false) {
            return false;
        }
        if (is_string($value) && in_array(strtolower(trim($value)), ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return true;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
