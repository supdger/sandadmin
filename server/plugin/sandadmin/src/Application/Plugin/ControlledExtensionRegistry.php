<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\EffectiveExtension;
use Sandadmin\Domain\Plugin\ExtensionCatalog;
use Sandadmin\Domain\Plugin\ExtensionKind;
use Sandadmin\Domain\Plugin\ExtensionOverride;
use Sandadmin\Domain\Plugin\ExtensionResolver;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;

/**
 * 受控扩展点注册门面：按权威运行态实时过滤扩展位，停用或未启用插件的扩展位立即剔除，
 * 避免停用插件仍出现在菜单、工作台卡片或设置分组中。
 */
final readonly class ControlledExtensionRegistry
{
    public function __construct(
        private ExtensionCatalog $catalog,
        private PluginRuntimeStatusInterface $runtimeStatus,
    ) {
    }

    /**
     * 解析指定扩展类型的当前有效扩展列表（仅包含当前具备执行资格的插件）。
     *
     * @param list<ExtensionOverride> $overrides
     * @return list<EffectiveExtension>
     */
    public function effective(ExtensionKind $kind, array $overrides = []): array
    {
        $enabledPlugins = [];
        foreach ($this->catalog->plugins() as $plugin) {
            if ($this->runtimeStatus->isExecutable($plugin->pluginCode)) {
                $enabledPlugins[] = $plugin;
            }
        }

        return ExtensionResolver::resolve($kind, $enabledPlugins, $overrides);
    }

    public function isPluginExecutable(string $pluginCode): bool
    {
        return $this->runtimeStatus->isExecutable($pluginCode);
    }
}
