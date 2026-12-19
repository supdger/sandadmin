<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/**
 * 命名连接登记项：只保存身份、用途、配置引用、无凭据物理目标摘要与连接预算。
 * migrationTargetKey 用于识别迁移账本和锁落点，不保存用户名、密码或令牌。
 */
final readonly class ConnectionDefinition
{
    public function __construct(
        public string $name,
        public ConnectionOwnerType $ownerType,
        public ?string $ownerPlugin,
        public ConnectionDriver $driver,
        public ?string $runtimeConfigKey,
        public ?string $migrationConfigKey,
        public ConnectionUsage $usage,
        public string $migrationTargetKey,
        public int $connectionsPerProcess,
        public ?string $serverId = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $this->name) !== 1) {
            throw new \InvalidArgumentException("连接名 {$this->name} 不是小写蛇形");
        }
        if ($this->ownerType === ConnectionOwnerType::Host && $this->ownerPlugin !== null) {
            throw new \InvalidArgumentException("宿主连接 {$this->name} 不得声明插件归属");
        }
        if ($this->ownerType === ConnectionOwnerType::Plugin) {
            if (!is_string($this->ownerPlugin) || preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $this->ownerPlugin) !== 1) {
                throw new \InvalidArgumentException("插件连接 {$this->name} 的插件标识非法");
            }
            if (in_array($this->name, ['default', 'pgsql', 'mysql'], true)) {
                throw new \InvalidArgumentException("插件连接 {$this->name} 占用宿主保留名");
            }
        }
        if ($this->usage === ConnectionUsage::Migration) {
            self::requireKey($this->migrationConfigKey, '迁移配置引用', $this->name);
        } else {
            self::requireKey($this->runtimeConfigKey, '运行配置引用', $this->name);
        }
        self::requireKey($this->migrationTargetKey, '迁移目标摘要', $this->name);
        foreach (['运行配置引用' => $this->runtimeConfigKey, '迁移配置引用' => $this->migrationConfigKey] as $label => $key) {
            if ($key === '') {
                throw new \InvalidArgumentException("连接 {$this->name} 的{$label}不能为空串");
            }
        }
        if (self::containsSecretText($this->migrationTargetKey)) {
            throw new \InvalidArgumentException("连接 {$this->name} 的迁移目标摘要不得包含凭据");
        }
        if ($this->connectionsPerProcess < 1) {
            throw new \InvalidArgumentException("连接 {$this->name} 的每进程连接预算必须是正整数");
        }
    }

    public function ownerKey(): string
    {
        return $this->ownerType === ConnectionOwnerType::Host
            ? 'host'
            : 'plugin:' . (string) $this->ownerPlugin;
    }

    public function registryKey(): string
    {
        return $this->ownerKey() . ':' . $this->name . ':' . $this->usage->value;
    }

    private static function requireKey(?string $value, string $label, string $name): void
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("连接 {$name} 缺少{$label}");
        }
    }

    private static function containsSecretText(string $targetKey): bool
    {
        return str_contains($targetKey, 'password=')
            || str_contains($targetKey, 'passwd=')
            || preg_match('~^[a-z][a-z0-9+.-]*://[^/\s:@]+:[^/\s@]+@~i', $targetKey) === 1;
    }
}
