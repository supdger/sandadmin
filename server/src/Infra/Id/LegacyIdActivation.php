<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Infra\Db\SqlDialect;

/**
 * 存量编号首次激活的耐久登记。登记落在目标库 sand_system_setting，
 * 业务库回滚会一并撤销；键存在但证据不一致时启动必须失败而不是覆盖。
 */
final class LegacyIdActivation
{
    public const SETTING_KEY = 'id.legacy_cutover';

    /** @return array<string, mixed>|null */
    public static function readPdo(\PDO $pdo): ?array
    {
        $dialect = SqlDialect::fromPdo($pdo);
        $statement = $dialect->isMysql()
            ? $pdo->prepare('SELECT `value` FROM sand_system_setting WHERE `key` = :key')
            : $pdo->prepare('SELECT "value" FROM sand_system_setting WHERE "key" = :key');
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法读取存量编号激活登记');
        }
        $statement->execute(['key' => self::SETTING_KEY]);
        $raw = $statement->fetchColumn();
        if ($raw === false || $raw === null) {
            return null;
        }
        if (!is_string($raw)) {
            throw new SnowflakeConfigException('存量编号激活登记不是 JSON 文本');
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new SnowflakeConfigException('存量编号激活登记不是合法 JSON', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new SnowflakeConfigException('存量编号激活登记结构不正确');
        }
        $result = [];
        foreach ($decoded as $field => $item) {
            if (!is_string($field)) {
                throw new SnowflakeConfigException('存量编号激活登记字段名不正确');
            }
            $result[$field] = $item;
        }

        return $result;
    }

    /** @param array<string, mixed> $binding 不含密钥材料的一次性签核绑定 */
    public static function ensurePdo(\PDO $pdo, array $binding): void
    {
        $dialect = SqlDialect::fromPdo($pdo);
        $encoded = json_encode($binding, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new SnowflakeConfigException('无法序列化存量编号激活登记');
        }
        $statement = $dialect->isMysql()
            ? $pdo->prepare('INSERT IGNORE INTO sand_system_setting (`key`, `value`, group_code) VALUES (:key, CAST(:value AS JSON), :group_code)')
            : $pdo->prepare('INSERT INTO sand_system_setting ("key", "value", group_code) VALUES (:key, CAST(:value AS jsonb), :group_code) ON CONFLICT ("key") DO NOTHING');
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法写入存量编号激活登记');
        }
        $statement->execute([
            'key' => self::SETTING_KEY,
            'value' => $encoded,
            'group_code' => 'system',
        ]);
    }
}
