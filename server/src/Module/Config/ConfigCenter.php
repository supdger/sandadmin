<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

use Sandadmin\Application\Error\ErrorText;

/**
 * 动态配置中心。解析顺序固定为组织覆盖、平台配置、登记默认值；
 * 敏感值只在内部读取时解密，展示读取恒返回脱敏占位。
 *
 * @phpstan-import-type ConfigValue from ConfigRule
 */
final class ConfigCenter
{
    /** @var array<string, ConfigRule> */
    private array $rules = [];

    /**
     * @param list<ConfigRule> $rules
     */
    public function __construct(
        array $rules,
        private readonly ConfigStore $store,
        private readonly ConfigCipher $cipher,
    ) {
        foreach ($rules as $rule) {
            if (isset($this->rules[$rule->key])) {
                throw ConfigException::invalidKey($rule->key);
            }
            $this->rules[$rule->key] = $rule;
        }
    }

    /** @param ConfigValue $value */
    public function put(string $key, mixed $value, ?string $orgKey = null): void
    {
        $rule = $this->findRule($key);
        $scope = $this->scope($orgKey);
        if (!$scope->isPlatform() && !$rule->canOverride) {
            throw ConfigException::overrideDenied($key);
        }
        if ($value === null) {
            $this->store->remove($scope, $key);
            return;
        }

        $encoded = $rule->encode($value);
        if ($rule->type === ConfigType::Secret) {
            $encoded = $this->cipher->encrypt($encoded);
        }
        $this->store->write($scope, $key, $encoded);
    }

    /** @return ConfigValue */
    public function get(string $key, ?string $orgKey = null): mixed
    {
        $rule = $this->findRule($key);
        $platform = ConfigScope::platform();
        $encoded = null;
        if ($orgKey !== null) {
            $encoded = $this->store->read(ConfigScope::org($orgKey), $key);
        }
        $encoded ??= $this->store->read($platform, $key);
        if ($encoded === null) {
            if ($rule->fallback === null && $rule->isRequired) {
                throw ConfigException::missingValue($key);
            }

            return $rule->fallback;
        }
        if ($rule->type === ConfigType::Secret) {
            $encoded = $this->cipher->decrypt($encoded);
        }

        return $rule->decode($encoded);
    }

    /** @return ConfigValue */
    public function display(string $key, ?string $orgKey = null): mixed
    {
        $rule = $this->findRule($key);
        if ($rule->type === ConfigType::Secret) {
            return ErrorText::detail('redacted_placeholder');
        }

        return $this->get($key, $orgKey);
    }

    public function remove(string $key, ?string $orgKey = null): void
    {
        $rule = $this->findRule($key);
        $scope = $this->scope($orgKey);
        if (!$scope->isPlatform() && !$rule->canOverride) {
            throw ConfigException::overrideDenied($key);
        }
        $this->store->remove($scope, $key);
    }

    public function isHot(string $key): bool
    {
        return $this->findRule($key)->isHot;
    }

    public function versionStamp(?string $orgKey = null): string
    {
        $platform = ConfigScope::platform();
        $stamp = 'p' . $this->store->revision($platform);
        if ($orgKey !== null) {
            $stamp .= '/o' . $this->store->revision(ConfigScope::org($orgKey));
        }

        return $stamp;
    }

    private function scope(?string $orgKey): ConfigScope
    {
        return $orgKey === null ? ConfigScope::platform() : ConfigScope::org($orgKey);
    }

    private function findRule(string $key): ConfigRule
    {
        return $this->rules[$key] ?? throw ConfigException::unknownKey($key);
    }
}
