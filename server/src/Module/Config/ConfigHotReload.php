<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

use Sandadmin\Application\Error\ErrorText;

final class ConfigHotReload implements ConfigRefresh
{
    /** @var array<string, array{key: string, org_key: ?string}> */
    private array $watches = [];

    public function __construct(
        private readonly ConfigCenter $center,
        private readonly MemoryConfigCache $cache,
        private readonly int $intervalSeconds = 5,
    ) {
        if ($intervalSeconds < 1) {
            throw new \InvalidArgumentException(ErrorText::detail('config_hot_reload_interval_positive_integer_required'));
        }
    }

    public function watch(string $key, ?string $orgKey = null): void
    {
        if (!$this->center->isHot($key)) {
            throw ConfigException::invalidValue($key, ErrorText::detail('only_hot_keys_can_watch'));
        }
        $scope = $orgKey === null ? 'platform' : 'org/' . $orgKey;
        $watchKey = $scope . "\x1F" . $key;
        $this->watches[$watchKey] = ['key' => $key, 'org_key' => $orgKey];
    }

    public function intervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    public function refresh(): bool
    {
        $changed = false;
        $watches = $this->watches;
        foreach ($this->cache->listKeys() as $watch) {
            $scope = $watch['org_key'] === null ? 'platform' : 'org/' . $watch['org_key'];
            $watchKey = $scope . "\x1F" . $watch['key'];
            $watches[$watchKey] = $watch;
        }
        foreach ($watches as $watch) {
            $changed = $this->cache->refresh($this->center, $watch['key'], $watch['org_key']) || $changed;
        }

        return $changed;
    }

    public function clearMemory(): void
    {
        $this->cache->clear();
    }
}
