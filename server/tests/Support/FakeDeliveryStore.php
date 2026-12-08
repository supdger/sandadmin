<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Notification\NotificationDeliveryStore;

/** 内存投递账本。 */
final class FakeDeliveryStore implements NotificationDeliveryStore
{
    /** @var list<array{user_ids: list<int>, source_code: string, text: string, link: ?string}> */
    public array $batches = [];

    public function insertMany(array $userIds, string $sourceCode, string $text, ?string $link): int
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        $this->batches[] = ['user_ids' => $ids, 'source_code' => $sourceCode, 'text' => $text, 'link' => $link];

        return count($ids);
    }
}
