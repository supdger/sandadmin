<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

/** 防重放占位口。实现必须原子；键里只放摘要，不放密钥、账号或组织原文。 */
interface ReplayCache
{
    /** 首次出现返回 true；已存在或存储故障返回 false/抛错，绝不静默放行。 */
    public function reserve(string $digest, int $ttlSeconds, \DateTimeImmutable $now): bool;
}
