<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 按引用读取供应商密钥；实现从密钥体系取数，调用方不持有明文配置数组。 */
interface AiCredentials
{
    /** @throws AiException 密钥引用不存在或当前进程无权读取 */
    public function secret(string $reference): string;
}
