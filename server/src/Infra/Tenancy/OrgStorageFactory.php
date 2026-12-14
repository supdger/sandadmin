<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\TemporaryUrlSigner;

/**
 * 组织文件存储工厂：运行时装配只经这里打开租户存储，
 * 不能在请求里退回裸根目录写全量文件。工厂本身不保存组织快照。
 */
final readonly class OrgStorageFactory
{
    public function __construct(
        private string $root,
        private ?OrgContextStore $orgContexts = null,
        private ?TemporaryUrlSigner $signer = null,
    ) {
    }

    public function openForCurrentRequest(): LocalFileStorage
    {
        $contexts = $this->orgContexts ?? new OrgContextStore();
        $org = $contexts->requireCurrent()->org();

        return LocalFileStorage::openScoped($this->root, $org, $contexts, $this->signer);
    }
}
