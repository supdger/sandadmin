<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\Db\DatabaseConfig;

/**
 * 文件模块的临时连接入口：从数据库配置数组构造 PDO。
 *
 * TODO(统一连接入口): §3.16.5 落地后本类应删除，webman 进程与 CLI 共用
 * 同一连接工厂；当前仅为过渡接缝，不引入第二套连接管理。
 */
final class FileConnection
{
    /**
     * @param array<array-key, mixed> $databaseConfig config('database.connections.pgsql') 形状
     */
    public static function pdo(array $databaseConfig): \PDO
    {
        try {
            $normalized = DatabaseConfig::normalize($databaseConfig);
        } catch (\InvalidArgumentException $exception) {
            throw FileException::internal($exception->getMessage(), $exception);
        }
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ];
        if ($normalized['driver'] === 'pdo_mysql') {
            $options[\PDO::ATTR_EMULATE_PREPARES] = false;
        }

        return new \PDO(
            DatabaseConfig::buildPdoDsn($normalized),
            $normalized['user'],
            $normalized['password'],
            $options,
        );
    }
}
