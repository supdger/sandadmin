<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;

/** 开放平台集成测试临时表：按候选契约建真实表，只服务 integration，不替代正式迁移。 */
final class OpenPlatformTestSchema
{
    public static function recreate(Connection $connection): void
    {
        self::drop($connection);
        foreach (self::createStatements(SqlDialect::fromConnection($connection)->isMysql()) as $sql) {
            $connection->executeStatement($sql);
        }
    }

    public static function drop(Connection $connection): void
    {
        foreach (['sand_open_webhook_delivery', 'sand_open_webhook_subscription', 'sand_open_api_key'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /** @return list<string> */
    private static function createStatements(bool $mysql): array
    {
        if ($mysql) {
            return [
                'CREATE TABLE sand_open_api_key (
                    id bigint NOT NULL PRIMARY KEY,
                    org_key varchar(64) NOT NULL,
                    prefix varchar(24) NOT NULL,
                    secret_hash char(64) NOT NULL,
                    secret_box text NOT NULL,
                    previous_secret_hash char(64) NULL,
                    previous_secret_box text NULL,
                    scopes_json json NOT NULL,
                    status tinyint NOT NULL DEFAULT 1,
                    expire_time datetime(6) NULL,
                    revoke_time datetime(6) NULL,
                    create_time datetime(6) NOT NULL,
                    update_time datetime(6) NULL,
                    delete_time datetime(6) NULL,
                    CONSTRAINT ck_sand_open_api_key_status CHECK (status IN (1, 2)),
                    KEY ix_sand_open_api_key_org_key (org_key),
                    KEY ix_sand_open_api_key_prefix (prefix)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
                'CREATE TABLE sand_open_webhook_subscription (
                    id bigint NOT NULL PRIMARY KEY,
                    org_key varchar(64) NOT NULL,
                    target_url varchar(1024) NOT NULL,
                    topics_json json NOT NULL,
                    secret_box text NOT NULL,
                    status tinyint NOT NULL DEFAULT 1,
                    failure_count int NOT NULL DEFAULT 0,
                    create_time datetime(6) NOT NULL,
                    update_time datetime(6) NULL,
                    delete_time datetime(6) NULL,
                    CONSTRAINT ck_sand_open_webhook_subscription_status CHECK (status IN (1, 2)),
                    KEY ix_sand_open_webhook_subscription_org_key (org_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
                'CREATE TABLE sand_open_webhook_delivery (
                    id bigint NOT NULL PRIMARY KEY,
                    subscription_id bigint NOT NULL,
                    org_key varchar(64) NOT NULL,
                    event_id varchar(128) NOT NULL,
                    topic varchar(128) NOT NULL,
                    payload text NOT NULL,
                    state varchar(16) NOT NULL,
                    attempt_count int NOT NULL DEFAULT 0,
                    next_time datetime(6) NOT NULL,
                    response_status int NULL,
                    error varchar(255) NULL,
                    create_time datetime(6) NOT NULL,
                    update_time datetime(6) NULL,
                    CONSTRAINT uk_sand_open_webhook_delivery_event UNIQUE (subscription_id, event_id),
                    CONSTRAINT ck_sand_open_webhook_delivery_state CHECK (state IN (\'pending\', \'succeeded\', \'failed\', \'cancelled\')),
                    KEY ix_sand_open_webhook_delivery_next_time (state, next_time),
                    KEY ix_sand_open_webhook_delivery_org_key (org_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            ];
        }

        return [
            'CREATE TABLE sand_open_api_key (
                id bigint NOT NULL PRIMARY KEY,
                org_key varchar(64) NOT NULL,
                prefix varchar(24) NOT NULL,
                secret_hash char(64) NOT NULL,
                secret_box text NOT NULL,
                previous_secret_hash char(64),
                previous_secret_box text,
                scopes_json jsonb NOT NULL,
                status smallint NOT NULL DEFAULT 1,
                expire_time timestamptz,
                revoke_time timestamptz,
                create_time timestamptz NOT NULL,
                update_time timestamptz,
                delete_time timestamptz,
                CONSTRAINT ck_sand_open_api_key_status CHECK (status IN (1, 2))
            )',
            'CREATE INDEX ix_sand_open_api_key_org_key ON sand_open_api_key (org_key)',
            'CREATE INDEX ix_sand_open_api_key_prefix ON sand_open_api_key (prefix)',
            'CREATE TABLE sand_open_webhook_subscription (
                id bigint NOT NULL PRIMARY KEY,
                org_key varchar(64) NOT NULL,
                target_url varchar(1024) NOT NULL,
                topics_json jsonb NOT NULL,
                secret_box text NOT NULL,
                status smallint NOT NULL DEFAULT 1,
                failure_count int NOT NULL DEFAULT 0,
                create_time timestamptz NOT NULL,
                update_time timestamptz,
                delete_time timestamptz,
                CONSTRAINT ck_sand_open_webhook_subscription_status CHECK (status IN (1, 2))
            )',
            'CREATE INDEX ix_sand_open_webhook_subscription_org_key ON sand_open_webhook_subscription (org_key)',
            'CREATE TABLE sand_open_webhook_delivery (
                id bigint NOT NULL PRIMARY KEY,
                subscription_id bigint NOT NULL,
                org_key varchar(64) NOT NULL,
                event_id varchar(128) NOT NULL,
                topic varchar(128) NOT NULL,
                payload text NOT NULL,
                state varchar(16) NOT NULL,
                attempt_count int NOT NULL DEFAULT 0,
                next_time timestamptz NOT NULL,
                response_status int,
                error varchar(255),
                create_time timestamptz NOT NULL,
                update_time timestamptz,
                CONSTRAINT uk_sand_open_webhook_delivery_event UNIQUE (subscription_id, event_id),
                CONSTRAINT ck_sand_open_webhook_delivery_state CHECK (state IN (\'pending\', \'succeeded\', \'failed\', \'cancelled\'))
            )',
            'CREATE INDEX ix_sand_open_webhook_delivery_next_time ON sand_open_webhook_delivery (state, next_time)',
            'CREATE INDEX ix_sand_open_webhook_delivery_org_key ON sand_open_webhook_delivery (org_key)',
        ];
    }
}
