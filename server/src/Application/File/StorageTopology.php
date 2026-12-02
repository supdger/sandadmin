<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use InvalidArgumentException;
use RuntimeException;

/**
 * file.instances（env SANDADMIN_INSTANCES）的解析与启动策略。
 *
 * 实例指同时接流量的部署副本，不是 worker/CPU/PID 数。当前驱动只有本地盘，
 * 多副本各写各的盘会互相读不到文件，所以生产声明 >1 必须拒启。
 * null 表示未声明（旧版单机兼容）；其余任何值都按显式声明严格解析，
 * 不做宽松强转，错误信息不回显原始输入。
 */
final readonly class StorageTopology
{
    public const ENV_KEY = 'SANDADMIN_INSTANCES';

    public const CONFIG_KEY = 'file.instances';

    private function __construct(public ?int $instances)
    {
    }

    /** @throws InvalidArgumentException 已提供但不是正整数 */
    public static function parse(mixed $value): self
    {
        if ($value === null) {
            return new self(null);
        }
        if (is_int($value)) {
            if ($value < 1) {
                throw self::invalid();
            }

            return new self($value);
        }
        // 只认规范十进制：无前导零、无空白、无符号，回转字符串一致才算无损（溢出转成 float/上限时不等）
        if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            throw self::invalid();
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($number) || (string) $number !== $value) {
            throw self::invalid();
        }

        return new self($number);
    }

    public function isDeclared(): bool
    {
        return $this->instances !== null;
    }

    /**
     * 返回需要输出的告警文本，无告警返回 null。
     *
     * @throws RuntimeException 生产环境声明多副本
     */
    public function checkStartup(bool $isProduction): ?string
    {
        if ($this->instances === null) {
            return $isProduction
                ? sprintf('生产环境未声明 %s（env %s），按单机本地盘兼容启动；单副本部署请显式填写 1', self::CONFIG_KEY, self::ENV_KEY)
                : null;
        }
        if ($this->instances === 1) {
            return null;
        }
        if ($isProduction) {
            throw new RuntimeException(sprintf('生产环境 %s（env %s）声明了多个部署副本，与当前本地盘文件存储不兼容，请改为 1 或接入共享存储后再启动', self::CONFIG_KEY, self::ENV_KEY));
        }

        return sprintf('非生产环境 %s（env %s）声明了多个部署副本，当前本地盘不跨副本共享文件，仅按开发模拟放行', self::CONFIG_KEY, self::ENV_KEY);
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('%s（env %s）必须是正整数部署副本数（单机填 1），当前值非法，请修正后再启动', self::CONFIG_KEY, self::ENV_KEY));
    }
}
