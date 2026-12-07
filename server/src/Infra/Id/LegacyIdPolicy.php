<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 存量自增表切换到应用发号的过渡策略。
 * compat 保持数据库默认取号；leased 只对 id-strategy.json 登记的受控表发号。
 * 切换证据不是密钥，但必须能指回目标库、恢复凭据与签核记录：
 * target=<目标摘要>;recovery=<恢复凭据引用>;approval=<签核引用>。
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

    private const MODE_COMPAT = 'compat';
    private const MODE_LEASED = 'leased';

    private const EXPECTED_CONTROLLED_TABLES = [
        self::TABLE_FILE,
        self::TABLE_SESSION,
        self::TABLE_LIFECYCLE_REQUEST,
        self::TABLE_AUDIT_LOG,
        self::TABLE_IDEMPOTENCY_KEY,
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

    public static function fromEnvironment(): self
    {
        return self::fromArray([
            'mode' => self::env('DB_LEGACY_SNOWFLAKE_MODE'),
            'floor' => self::env('DB_LEGACY_SNOWFLAKE_FLOOR'),
            'evidence' => self::env('DB_LEGACY_SNOWFLAKE_EVIDENCE'),
            'tables' => self::env('DB_LEGACY_SNOWFLAKE_TABLES'),
            'task_run_activation' => self::env('DB_LEGACY_SNOWFLAKE_TASK_RUN'),
        ]);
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
        }

        return new self($mode, $floor, $evidence, $controlledTables, $writers);
    }

    /**
     * 判断 writer 本期是否应显式绑定 id。task_run 只保留 UserService 既有
     * MySQL 雪花兼容分支；其余任务 writer 在激活门禁开放前仍走数据库默认取号。
     */
    public function useExplicitId(string $table, string $writer, bool $isMysql = false): bool
    {
        if (in_array($table, $this->controlledTables, true)) {
            $this->assertWriter($table, $writer);

            return $this->mode === self::MODE_LEASED;
        }
        if ($table === self::TABLE_TASK_RUN) {
            $this->assertWriter($table, $writer);

            return $writer === self::WRITER_USER_EXPORT_TASK && $isMysql;
        }

        return false;
    }

    /**
     * 取过渡写入号。内部唯一发号来源是 SnowflakeRuntime::next()；
     * 新号没有越过签核下界时按发号失败处理，绝不循环取号等待越界。
     */
    public function nextFor(string $table): int
    {
        $isControlled = in_array($table, $this->controlledTables, true);
        if (!$isControlled && $table !== self::TABLE_TASK_RUN) {
            throw new \RuntimeException('表未登记为存量编号切换受控表');
        }
        if ($isControlled && $this->mode !== self::MODE_LEASED) {
            throw new \RuntimeException('compat 模式不得为受控表显式发号');
        }

        $id = SnowflakeRuntime::next();
        if ($isControlled && $this->floor !== null && $id <= $this->floor) {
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

    private function assertWriter(string $table, string $writer): void
    {
        $known = $this->writers[$table] ?? [];
        if (!in_array($writer, $known, true)) {
            throw new \RuntimeException('发现未登记的存量编号 writer，冻结切换写入');
        }
    }

    /** @return array{0: list<string>, 1: array<string, list<string>>} */
    private static function manifestControlledTables(): array
    {
        $path = dirname(__DIR__, 3) . '/database/id-strategy.json';
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new SnowflakeConfigException('缺少 server/database/id-strategy.json 编号策略清单');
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
        foreach (array_merge($controlled, [self::TABLE_TASK_RUN]) as $table) {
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
        if ($evidence === '' || strlen($evidence) > 512 || preg_match('/[\x00-\x1F\x7F]/', $evidence) === 1) {
            throw new SnowflakeConfigException('切换证据引用格式不正确');
        }
        $parts = [];
        foreach (explode(';', $evidence) as $piece) {
            $pair = explode('=', trim($piece), 2);
            if (count($pair) !== 2) {
                continue;
            }
            $parts[trim($pair[0])] = trim($pair[1]);
        }
        foreach (['target', 'recovery', 'approval'] as $required) {
            if (($parts[$required] ?? '') === '') {
                throw new SnowflakeConfigException('切换证据必须包含 target、recovery 与 approval 引用');
            }
        }

        return $evidence;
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
