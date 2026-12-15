<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/** 分片上传完成后的业务联动端口；实现必须不写请求态。 */
interface UploadCompletionListener
{
    public function notifyCompleted(UploadSession $session): void;
}
