<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/** 把用户导出表写成 purpose=export 的文件，供任务下载。不记录文件内容。 */
final class UserExportFile
{
    public static function root(): string
    {
        if (function_exists('config')) {
            $configured = config('plugin.sandadmin.file.root');
            if (is_string($configured) && $configured !== '') {
                return $configured;
            }
        }
        $fromEnv = getenv('SAND_FILE_ROOT');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sandadmin-files';
    }

    public static function write(Connection $connection, string $csv, ?int $uploaderId): int
    {
        return self::writeDetailed($connection, $csv, $uploaderId)['file_id'];
    }

    /**
     * 写物理文件并登记文件元数据。调用方负责把元数据、任务和审计放进同一事务，
     * 并在事务失败时用 storage_key 补偿删除物理文件。
     *
     * @return array{file_id: int, storage_key: string}
     */
    public static function writeDetailed(Connection $connection, string $csv, ?int $uploaderId): array
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('无法准备导出文件');
        }
        $written = fwrite($stream, $csv);
        if ($written === false) {
            fclose($stream);
            throw new \RuntimeException('无法准备导出文件');
        }
        $storage = LocalFileStorage::open(self::root());
        $key = $storage->writeStream($stream);
        fclose($stream);
        $sha = hash('sha256', $csv);

        $dialect = SqlDialect::fromConnection($connection);
        $params = [
            'original_name' => '用户列表.csv',
            'kind' => 'sheet',
            'media_type' => 'text/csv',
            'extension' => 'csv',
            'size_bytes' => strlen($csv),
            'sha256' => $sha,
            'storage_key' => $key,
            'visibility' => 'private',
            'purpose' => 'export',
            'uploader_id' => $uploaderId,
        ];
        $policy = LegacyIdPolicy::current();
        $idColumn = '';
        $idValue = '';
        if ($policy->useExplicitId(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Module\\Org\\UserExportFile::write', $dialect->isMysql())) {
            $params['id'] = $policy->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Module\\Org\\UserExportFile::write', $dialect->isMysql());
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        // usage_tracked 恒为 false 内联字面量，两库都是合法布尔写法
        try {
            $inserted = $dialect->insertAndReturn(
                $connection,
                'INSERT INTO sand_system_file ('
                . ' ' . $idColumn . 'original_name, kind, media_type, extension, size_bytes, sha256,'
                . ' storage_key, visibility, purpose, usage_tracked, uploader_id'
                . ' ) VALUES ('
                . ' ' . $idValue . ':original_name, :kind, :media_type, :extension, :size_bytes, :sha256,'
                . ' :storage_key, :visibility, :purpose, false, :uploader_id'
                . ' )',
                $params,
                'sand_system_file',
                ['id'],
            );
        } catch (\Throwable $error) {
            try {
                $storage->delete($key);
            } catch (\Throwable $cleanupError) {
                error_log('导出文件元数据失败补偿清理失败 ' . $cleanupError::class . ': ' . $cleanupError->getMessage());
            }
            throw $error;
        }

        return [
            'file_id' => OrgSql::int($inserted['id'] ?? null),
            'storage_key' => $key,
        ];
    }
}
