<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

interface DictionaryStore
{
    public function find(string $code): ?DictType;

    public function save(DictType $type): void;

    public function remove(string $code): void;

    /** @return list<DictType> */
    public function all(): array;
}
