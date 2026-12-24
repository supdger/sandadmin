<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Mcp\Biz;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Idempotency\IdempotencyConflict;
use Sandadmin\Domain\Mcp\BizReply;
use Sandadmin\Domain\Mcp\CallContext;
use Sandadmin\Http\BizKernel;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgInput;

/**
 * 业务操作键 → v1 业务服务调用的显式映射表（U-3：每个执行类工具
 * 对应一个现有 v1 接口，不开第二条路）。参数管道与各 v1 控制器
 * 一致：路径参数走 OrgInput::pathId、写操作透传幂等键进同一套
 * 幂等存储、审计上下文（request_id/ip/device）来自 CallContext。
 */
final class BizDispatch
{
    /** 服务审计的 device 字段：MCP 通道统一记 'mcp'。 */
    private const DEVICE = 'mcp';

    /** 业务服务本身尚未接幂等存储、由派发层统一补上的写操作。 */
    private const OUTER_IDEMPOTENT = [
        'users_update',
        'users_delete',
        'users_status',
        'depts_update',
        'depts_delete',
        'roles_update',
        'roles_delete',
        'posts_update',
        'posts_delete',
        'dicts_update',
        'dicts_delete',
        'dicts_item_update',
        'dicts_item_delete',
        'dicts_item_status',
        'dicts_items_sort',
        'menus_update',
        'menus_delete',
        'menus_move',
        'menus_visible',
        'menus_reset',
    ];

    /** @param array<string, mixed> $arguments */
    public static function call(BizKernel $kernel, OrgActor $actor, string $operation, array $arguments, CallContext $context): BizReply
    {
        $data = self::execute($kernel, $actor, $operation, $arguments, $context);

        return BizReply::ok($data);
    }

    /** @return array<string, string> 操作键 → 需要的权限码（契约测试与登记表共用） */
    public static function permissions(): array
    {
        return [
            'menus_tree' => 'system:menu:index',
            'depts_tree' => 'system:dept:index',
            'depts_delete_check' => 'system:dept:delete',
            'roles_index' => 'system:role:index',
            'roles_show' => 'system:role:index',
            'roles_permissions' => 'system:role:index',
            'permission_tree' => 'system:role:index',
            'users_index' => 'system:user:index',
            'users_show' => 'system:user:index',
            'posts_index' => 'system:post:index',
            'dicts_index' => 'system:dict:index',
            'dicts_show' => 'system:dict:index',
            'users_create' => 'system:user:create',
            'users_update' => 'system:user:update',
            'users_delete' => 'system:user:delete',
            'users_status' => 'system:user:update',
            'depts_create' => 'system:dept:create',
            'depts_update' => 'system:dept:update',
            'depts_delete' => 'system:dept:delete',
            'roles_create' => 'system:role:create',
            'roles_update' => 'system:role:update',
            'roles_delete' => 'system:role:delete',
            'roles_copy' => 'system:role:create',
            'posts_create' => 'system:post:create',
            'posts_update' => 'system:post:update',
            'posts_delete' => 'system:post:delete',
            'dicts_create' => 'system:dict:create',
            'dicts_update' => 'system:dict:update',
            'dicts_delete' => 'system:dict:delete',
            'dicts_item_create' => 'system:dict:create',
            'dicts_item_update' => 'system:dict:update',
            'dicts_item_delete' => 'system:dict:delete',
            'dicts_item_status' => 'system:dict:update',
            'dicts_items_sort' => 'system:dict:update',
            'menus_create_group' => 'system:menu:create',
            'menus_create_link' => 'system:menu:create',
            'menus_update' => 'system:menu:update',
            'menus_delete' => 'system:menu:delete',
            'menus_move' => 'system:menu:update',
            'menus_visible' => 'system:menu:update',
            'menus_reset' => 'system:menu:reset',
        ];
    }

    /**
     * 任一权限码满足即可的操作。users_disable_check 在契约里是 any_of，
     * 其余操作保持单码；本表同时供网关与契约测试使用。
     *
     * @return array<string, list<string>>
     */
    public static function permissionOptions(): array
    {
        $map = [];
        foreach (self::permissions() as $operation => $permission) {
            $map[$operation] = [$permission];
        }
        $map['users_disable_check'] = ['system:user:update', 'system:user:delete'];

        return $map;
    }

    /** @param array<string, mixed> $arguments */
    private static function execute(BizKernel $kernel, OrgActor $actor, string $operation, array $arguments, CallContext $context): mixed
    {
        $body = self::body($arguments);
        $idempotencyKey = self::idempotencyKey($arguments);
        if (self::outerIdempotent($operation)) {
            return self::writeOnce($kernel, $actor, $idempotencyKey, $operation, $body, $context);
        }

        return self::executeMapped($kernel, $actor, $operation, $body, $idempotencyKey, $context);
    }

    /** @param array<string, mixed> $body */
    private static function executeMapped(BizKernel $kernel, OrgActor $actor, string $operation, array $body, ?string $idempotencyKey, CallContext $context): mixed
    {
        $requestId = $context->requestId;
        $ip = $context->ip;
        $device = self::DEVICE;

        return match ($operation) {
            'menus_tree' => $kernel->menus->loadTree(self::text($body, 'keyword'), self::text($body, 'source')),
            'depts_tree' => $kernel->depts->tree(self::text($body, 'keyword'), self::deptStatus($body)),
            'depts_delete_check' => $kernel->depts->deleteCheck(self::pathId($body, 'dept_id')),
            'roles_index' => $kernel->roles->search($body),
            'roles_show' => $kernel->roles->show(self::pathId($body, 'role_id')),
            'roles_permissions' => $kernel->roles->permissions(self::pathId($body, 'role_id')),
            'permission_tree' => $kernel->roles->permissionTree(),
            'users_index' => $kernel->users->search($body, $actor),
            'users_show' => $kernel->users->show(self::pathId($body, 'user_id'), $actor),
            'users_disable_check' => $kernel->users->disableCheck(self::pathId($body, 'user_id'), $actor),
            'posts_index' => $kernel->posts->search($body),
            'dicts_index' => $kernel->dicts->listTypes(self::text($body, 'keyword')),
            'dicts_show' => $kernel->dicts->showType(self::pathId($body, 'type_id')),
            'users_create' => $kernel->users->create($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'users_update' => $kernel->users->update(self::pathId($body, 'user_id'), $body, $actor, $requestId, $ip, $device),
            'users_delete' => self::removedUser($kernel, $actor, $body, $requestId, $ip, $device),
            'users_status' => self::changedUserStatus($kernel, $actor, $body, $requestId, $ip, $device),
            'depts_create' => $kernel->depts->create($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'depts_update' => $kernel->depts->update(self::pathId($body, 'dept_id'), $body, $actor, $requestId, $ip, $device),
            'depts_delete' => self::removedDept($kernel, $actor, $body, $requestId, $ip, $device),
            'roles_create' => $kernel->roles->create($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'roles_update' => self::updatedRole($kernel, $actor, $body, $requestId, $ip, $device),
            'roles_delete' => self::removedRole($kernel, $actor, $body, $requestId, $ip, $device),
            'roles_copy' => $kernel->roles->copy(self::pathId($body, 'role_id'), $body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'posts_create' => $kernel->posts->create($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'posts_update' => $kernel->posts->update(self::pathId($body, 'post_id'), $body, $actor, $requestId, $ip, $device),
            'posts_delete' => self::removedPost($kernel, $actor, $body, $requestId, $ip, $device),
            'dicts_create' => $kernel->dicts->createType($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'dicts_update' => $kernel->dicts->updateType(self::pathId($body, 'type_id'), $body, $actor, $requestId, $ip, $device),
            'dicts_delete' => self::removedDictType($kernel, $actor, $body, $requestId, $ip, $device),
            'dicts_item_create' => $kernel->dicts->createItem(self::pathId($body, 'type_id'), $body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'dicts_item_update' => $kernel->dicts->updateItem(self::pathId($body, 'item_id'), $body, $actor, $requestId, $ip, $device),
            'dicts_item_delete' => self::removedDictItem($kernel, $actor, $body, $requestId, $ip, $device),
            'dicts_item_status' => self::changedDictItemStatus($kernel, $actor, $body, $requestId, $ip, $device),
            'dicts_items_sort' => self::sortedDictItems($kernel, $actor, $body, $requestId, $ip, $device),
            'menus_create_group' => $kernel->menus->createGroup($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'menus_create_link' => $kernel->menus->createLink($body, $actor, $requestId, $ip, $device, $idempotencyKey),
            'menus_update' => $kernel->menus->updateNode(self::menuKey($body), $body, $actor, $requestId, $ip, $device),
            'menus_delete' => self::removedMenu($kernel, $actor, $body, $requestId, $ip, $device),
            'menus_move' => self::movedNode($kernel, $actor, $body, $requestId, $ip, $device),
            'menus_visible' => self::toggledVisible($kernel, $actor, $body, $requestId, $ip, $device),
            'menus_reset' => $kernel->menus->resetTree($actor, $requestId, $ip, $device),
            default => throw OrgException::invalid(['operation' => ['未登记的业务操作']]),
        };
    }

    private static function outerIdempotent(string $operation): bool
    {
        return in_array($operation, self::OUTER_IDEMPOTENT, true);
    }

    /**
     * 创建类服务已经各自接通幂等；其余写操作在这里统一包同事务：
     * 业务写入与首次结果快照一起提交，同键同体重放，同键不同体 409。
     *
     * @param array<string, mixed> $body
     */
    private static function writeOnce(BizKernel $kernel, OrgActor $actor, ?string $idempotencyKey, string $operation, array $body, CallContext $context): mixed
    {
        $key = $idempotencyKey === null ? '' : trim($idempotencyKey);
        if (preg_match('/^[A-Za-z0-9._~-]{1,128}$/', $key) !== 1) {
            throw OrgException::invalid(['idempotency_key' => [ErrorText::detail('idempotency_key_invalid')]]);
        }
        if ($actor->userId <= 0) {
            throw OrgException::unauthenticated();
        }
        $store = new ConnectionIdempotencyStore($kernel->connection);
        $hash = self::requestHash($operation, $body);
        $found = $store->findActive($actor->userId, $key);
        if ($found !== null) {
            if ($found['request_hash'] !== $hash) {
                throw OrgException::idempotency();
            }

            return self::normalizeReplay($found['response']);
        }
        try {
            return $kernel->connection->transactional(static function () use ($kernel, $actor, $operation, $body, $idempotencyKey, $context, $store, $key, $hash): mixed {
                $result = self::executeMapped($kernel, $actor, $operation, $body, $idempotencyKey, $context);
                $store->record($actor->userId, $key, $hash, $result);

                return $result;
            });
        } catch (IdempotencyConflict) {
            $found = $store->findActive($actor->userId, $key);
            if ($found !== null && $found['request_hash'] === $hash) {
                return self::normalizeReplay($found['response']);
            }
            throw OrgException::idempotency();
        }
    }

    /** @param array<string, mixed> $body */
    private static function requestHash(string $operation, array $body): string
    {
        try {
            $encoded = json_encode(self::canonicalize($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new \RuntimeException('idempotent request cannot be encoded', 0, $error);
        }

        return hash('sha256', $operation . '|' . $encoded);
    }

    /** JSON 对象键序不是语义；关联数组按键名排序，列表顺序仍保留。 */
    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = self::canonicalize($item);
            }

            return $out;
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonicalize($item);
        }

        return $out;
    }

    private static function normalizeReplay(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            if ($fields === []) {
                return $value;
            }
            $out = [];
            foreach ($fields as $key => $item) {
                $out[$key] = self::normalizeReplay($item);
            }

            return $out;
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::normalizeReplay($item);
        }

        return $out;
    }

    /**
     * 工具入参 = v1 请求体 + 路径参数 + 控制键；剥掉控制键后整包透传，
     * 字段校验由业务服务按 v1 同一套规则判定。
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function body(array $arguments): array
    {
        unset($arguments['idempotency_key'], $arguments['dry_run']);

        return $arguments;
    }

    /** @param array<string, mixed> $body */
    private static function text(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $body */
    private static function deptStatus(array $body): ?int
    {
        return match ($body['status'] ?? null) {
            'enabled' => 1,
            'disabled' => 2,
            null, '' => null,
            default => throw OrgException::invalid(['status' => ['状态不正确']]),
        };
    }

    /** @param array<string, mixed> $body */
    private static function requiredStatus(array $body): int
    {
        if (!array_key_exists('status', $body) || $body['status'] === null || $body['status'] === '') {
            throw OrgException::invalid(['status' => [ErrorText::detail('field_required')]]);
        }

        return OrgInput::status($body);
    }

    /** @param array<string, mixed> $body */
    private static function assertNoReplacement(array $body): void
    {
        if (array_key_exists('replacement_role_id', $body)) {
            throw OrgException::invalid(['replacement_role_id' => [ErrorText::detail('field_invalid')]]);
        }
    }

    /** @param array<string, mixed> $body */
    private static function pathId(array $body, string $key): int
    {
        $value = $body[$key] ?? null;

        return OrgInput::pathId(is_scalar($value) ? (string) $value : '', $key);
    }

    /** @param array<string, mixed> $body */
    private static function menuKey(array $body): string
    {
        $value = $body['menu_key'] ?? null;
        if (!is_string($value) || $value === '') {
            throw OrgException::invalid(['menu_key' => ['请填写菜单标识']]);
        }

        return $value;
    }

    /** @param array<string, mixed> $arguments */
    private static function idempotencyKey(array $arguments): ?string
    {
        $key = $arguments['idempotency_key'] ?? null;
        if (!is_string($key)) {
            return null;
        }
        $key = trim($key);

        return $key === '' ? null : $key;
    }

    /**
     * MCP 没有 If-Match 头，version 字段承担同一并发校验语义。
     *
     * @param array<string, mixed> $body
     */
    private static function expectedVersion(array $body): ?int
    {
        $raw = $body['version'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,18}$/', $raw) !== 1) {
            throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_format_invalid')]]);
        }
        if (strlen($raw) === 19 && strcmp($raw, '9223372036854775807') > 0) {
            throw OrgException::invalid(['version' => [ErrorText::detail('dept_version_range_invalid')]]);
        }

        return (int) $raw;
    }

    /** @param array<string, mixed> $body */
    private static function removedUser(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->users->remove(self::pathId($body, 'user_id'), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function changedUserStatus(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->users->setStatus(self::pathId($body, 'user_id'), self::requiredStatus($body), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function removedDept(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->depts->remove(self::pathId($body, 'dept_id'), $actor, $requestId, $ip, $device, self::expectedVersion($body));

        return new \stdClass();
    }

    /**
     * 机器调用只能改角色名称与说明；启停统一走高危待确认工具，不能借通用更新绕开。
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function updatedRole(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): array
    {
        if (array_key_exists('status', $body)) {
            throw OrgException::invalid(['status' => [ErrorText::detail('role_status_requires_confirmation')]]);
        }

        return $kernel->roles->update(self::pathId($body, 'role_id'), $body, $actor, $requestId, $ip, $device);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function removedRole(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): array
    {
        self::assertNoReplacement($body);

        return $kernel->roles->remove(self::pathId($body, 'role_id'), null, $actor, $requestId, $ip, $device);
    }

    /** @param array<string, mixed> $body */
    private static function removedPost(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->posts->remove(self::pathId($body, 'post_id'), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function removedDictType(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->dicts->removeType(self::pathId($body, 'type_id'), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function removedDictItem(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->dicts->removeItem(self::pathId($body, 'item_id'), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function changedDictItemStatus(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->dicts->setItemStatus(self::pathId($body, 'item_id'), self::requiredStatus($body), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function sortedDictItems(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->dicts->sortItems(
            OrgInput::requiredId($body, 'type_id'),
            OrgInput::idList($body, 'item_ids', true),
            $actor,
            $requestId,
            $ip,
            $device,
        );

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    private static function removedMenu(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->menus->removeNode(self::menuKey($body), $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /**
     * v1 移动接口返回空对象，工具回包保持一致。
     *
     * @param array<string, mixed> $body
     */
    private static function movedNode(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->menus->moveNode(self::menuKey($body), $body, $actor, $requestId, $ip, $device);

        return new \stdClass();
    }

    /**
     * v1 显隐接口返回空对象，工具回包保持一致。
     *
     * @param array<string, mixed> $body
     */
    private static function toggledVisible(BizKernel $kernel, OrgActor $actor, array $body, string $requestId, ?string $ip, string $device): \stdClass
    {
        $kernel->menus->setVisible(self::menuKey($body), $body, $actor, $requestId, $ip, $device);

        return new \stdClass();
    }
}
