<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests;

use Doctrine\DBAL\Connection;
use support\Request;

/** 插件测试共用小工具：内存 SQLite 表形与 HTTP 请求体。 */
final class LvxuTestKit
{
    private function __construct()
    {
    }

    public static function createCaseSchema(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE sand_lvxu_case (
            id INTEGER PRIMARY KEY,
            org_id INTEGER NOT NULL,
            docket_no TEXT NOT NULL,
            title TEXT NOT NULL,
            party_name TEXT NOT NULL,
            cause TEXT NOT NULL,
            stage TEXT NOT NULL,
            evidence_due_date TEXT NULL,
            hearing_date TEXT NULL,
            appeal_due_date TEXT NULL,
            owner_name TEXT NOT NULL,
            state TEXT NOT NULL,
            note TEXT NOT NULL,
            version INTEGER NOT NULL,
            created_by INTEGER NULL,
            updated_by INTEGER NULL,
            create_time TEXT NOT NULL,
            update_time TEXT NOT NULL,
            delete_time TEXT NULL
        )');
        $connection->executeStatement('CREATE UNIQUE INDEX uk_sand_lvxu_case_org_docket_no ON sand_lvxu_case (org_id, docket_no)');
    }

    public static function createPermissionSchema(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER NOT NULL, status INTEGER NOT NULL, delete_time TEXT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role (id INTEGER PRIMARY KEY, status INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_user_role (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE sand_system_role_permission (role_id INTEGER NOT NULL, permission_code TEXT NOT NULL)');
    }

    /** @param list<string> $permissions */
    public static function seedActor(Connection $connection, array $permissions, int $actorId = 7): void
    {
        $connection->insert('sand_system_user', ['id' => $actorId, 'is_super' => 0, 'status' => 1, 'delete_time' => null]);
        $connection->insert('sand_system_role', ['id' => 3, 'status' => 1]);
        $connection->insert('sand_system_user_role', ['user_id' => $actorId, 'role_id' => 3]);
        foreach ($permissions as $permission) {
            $connection->insert('sand_system_role_permission', ['role_id' => 3, 'permission_code' => $permission]);
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function arrayValue(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new \RuntimeException('测试响应字段不是数组：' . $key);
        }
        $clean = [];
        foreach ($value as $itemKey => $item) {
            if (is_string($itemKey)) {
                $clean[$itemKey] = $item;
            }
        }

        return $clean;
    }

    /**
     * @param array<string,mixed> $data
     * @return list<array<string,mixed>>
     */
    public static function arrayListValue(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new \RuntimeException('测试响应字段不是数组列表：' . $key);
        }
        $list = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('测试响应列表项不是数组：' . $key);
            }
            $clean = [];
            foreach ($row as $itemKey => $item) {
                if (is_string($itemKey)) {
                    $clean[$itemKey] = $item;
                }
            }
            $list[] = $clean;
        }

        return $list;
    }

    /** @param array<string,mixed> $data */
    public static function stringValue(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new \RuntimeException('测试响应字段不是字符串：' . $key);
        }

        return $value;
    }

    /** @param array<string,mixed> $data */
    public static function intValue(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (!is_numeric($value)) {
            throw new \RuntimeException('测试响应字段不是数字：' . $key);
        }

        return (int) $value;
    }

    /** @param array<string,mixed> $body */
    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     */
    public static function jsonRequest(string $method, string $path, array $body = [], array $headers = []): Request
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $headerText = '';
        foreach ($headers as $name => $value) {
            $headerText .= $name . ': ' . $value . "\r\n";
        }
        return new Request($method . ' ' . $path . " HTTP/1.1\r\nHost: example.test\r\nContent-Type: application/json\r\n" . $headerText . "Content-Length: " . strlen($json) . "\r\n\r\n" . $json);
    }
}
