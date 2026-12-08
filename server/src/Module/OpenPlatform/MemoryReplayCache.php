<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

/** 单进程测试/开发用重放缓存：按过期时间淘汰，容量封顶；生产应换共享存储实现。 */
final class MemoryReplayCache implements ReplayCache
{
    /** @var array<string, int> digest => expire unixtime */
    private array $items = [];

    public function __construct(private readonly int $maxItems = 4096)
    {
    }

    public function reserve(string $digest, int $ttlSeconds, \DateTimeImmutable $now): bool
    {
        $time = $now->getTimestamp();
        foreach ($this->items as $key => $expire) {
            if ($expire <= $time) {
                unset($this->items[$key]);
            }
        }
        if (isset($this->items[$digest])) {
            return false;
        }
        if (count($this->items) >= $this->maxItems) {
            asort($this->items, SORT_NUMERIC);
            array_shift($this->items);
        }
        $this->items[$digest] = $time + max(1, $ttlSeconds);
        return true;
    }

    /** @return array<string, int> 仅供测试断言；键已经是摘要。 */
    public function snapshot(): array
    {
        return $this->items;
    }
}
