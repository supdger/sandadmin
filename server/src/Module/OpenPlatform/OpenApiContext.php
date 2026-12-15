<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Infra\Runtime\ScopedContextStore;

/** 开放平台身份请求作用域：只在请求对象生命周期内存放，middleware finally 必清。 */
final class OpenApiContext
{
    private const KEY = 'open_api_identity';

    public function __construct(private readonly ContextStoreInterface $store = new ScopedContextStore())
    {
    }

    public function set(ApiIdentity $identity): void
    {
        $this->store->set(self::KEY, $identity);
    }

    public function get(): ?ApiIdentity
    {
        $value = $this->store->get(self::KEY);
        return $value instanceof ApiIdentity ? $value : null;
    }

    public function clear(): void
    {
        $this->store->remove(self::KEY);
    }
}
