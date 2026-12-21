<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\UserService;

/** 本人界面偏好：无行读默认值，首次保存补行，局部更新不清掉其他开关。 */
final class UserPreferenceTest extends OrgCase
{
    public function testMissingRowReadsDefaults(): void
    {
        $userId = $this->addUser($this->addDept('偏好部门'), '13800017081', '偏好用户');

        self::assertSame([
            'theme' => 'system',
            'density' => 'standard',
            'tabs_enabled' => false,
            'sider_open' => true,
            'locale' => 'zh-CN',
            'email_notify' => false,
        ], $this->service()->preferences($userId));
    }

    public function testPartialUpdateCreatesRowAndKeepsOtherValues(): void
    {
        $userId = $this->addUser($this->addDept('偏好部门'), '13800017082', '偏好用户');
        $service = $this->service();

        $first = $service->updatePreferences($userId, ['email_notify' => true, 'density' => 'compact']);
        self::assertTrue($first['email_notify']);
        self::assertSame('compact', $first['density']);
        self::assertSame('system', $first['theme']);

        $second = $service->updatePreferences($userId, ['theme' => 'dark']);
        self::assertSame('dark', $second['theme']);
        self::assertSame('compact', $second['density']);
        self::assertTrue($second['email_notify']);
        self::assertSame($second, $service->preferences($userId));
    }

    public function testInvalidEnumStaysOnTheField(): void
    {
        $userId = $this->addUser($this->addDept('偏好部门'), '13800017083', '偏好用户');

        try {
            $this->service()->updatePreferences($userId, ['theme' => 'blue']);
            self::fail('非法主题必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey('theme', $error->fields);
        }
    }

    private function service(): UserService
    {
        return new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }
}
