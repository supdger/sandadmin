<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiExtension;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Plugin\ExtensionRules;

/**
 * 业务插件 AI 扩展清单。按 Webman 插件配置约定收集：
 *   config('plugin.<插件>.ai.extensions') 与 config('plugin.<vendor>.<插件>.ai.extensions')，
 * 每项是 AiExtension 实例或返回 AiExtension 的无参闭包；不接受类名字符串，避免按字符串动态
 * 实例化（TypePHP 不可静态确定）。进程内由容器单例持有，清单本身只读；每次装配 AI 模块都把
 * 扩展重新登记进当次的注册表，单个扩展登记失败只跳过它并记日志，不影响宿主与其他插件。
 */
final readonly class AiExtensionCatalog
{
    /** @var list<AiExtension> */
    public array $extensions;

    /** @param list<AiExtension> $extensions */
    public function __construct(array $extensions = [])
    {
        $seen = [];
        foreach ($extensions as $extension) {
            $code = self::canonicalCode($extension);
            if (isset($seen[$code])) {
                throw new \InvalidArgumentException('duplicate AI extension plugin code: ' . $code);
            }
            $seen[$code] = true;
        }
        $this->extensions = $extensions;
    }

    public static function fromConfig(): self
    {
        $plugins = function_exists('config') ? config('plugin') : null;

        return self::fromPluginConfig(is_array($plugins) ? $plugins : []);
    }

    /** 从 Webman 容器取进程级单例；容器缺席（命令行、单测）时退回直接读配置。 */
    public static function fromContainer(): self
    {
        if (class_exists(\support\Container::class)) {
            $candidate = \support\Container::get(self::class);
            if ($candidate instanceof self) {
                return $candidate;
            }
        }

        return self::fromConfig();
    }

    /** @param array<array-key, mixed> $plugins config('plugin') 整棵树 */
    public static function fromPluginConfig(array $plugins): self
    {
        $declared = [];
        foreach ($plugins as $first) {
            if (!is_array($first)) {
                continue;
            }
            array_push($declared, ...self::declared($first));
            foreach ($first as $second) {
                if (is_array($second)) {
                    array_push($declared, ...self::declared($second));
                }
            }
        }
        $extensions = [];
        $codes = [];
        foreach ($declared as $entry) {
            $extension = self::resolve($entry);
            if ($extension === null) {
                error_log('SandAI 扩展声明无效，已跳过：' . get_debug_type($entry));
                continue;
            }
            $code = self::canonicalCode($extension);
            if (isset($codes[$code])) {
                error_log('SandAI 扩展插件标识重复，已跳过：' . $code);
                continue;
            }
            $codes[$code] = true;
            $extensions[] = $extension;
        }

        return new self($extensions);
    }

    /**
     * 逐个插件整批登记；返回成功登记的插件标识，失败的插件只记日志。
     *
     * @return list<string>
     */
    public function apply(AiToolRegistry $tools, AiAgentRegistry $agents, AiKnowledgeRegistry $knowledge): array
    {
        $applied = [];
        foreach ($this->extensions as $extension) {
            try {
                $registrar = new AiExtensionRegistrar($extension->pluginCode());
                $extension->register($registrar);
                $registrar->commit($tools, $agents, $knowledge);
                $applied[] = $registrar->pluginCode;
            } catch (\Throwable $error) {
                error_log('SandAI 扩展登记失败，已跳过 ' . $extension::class . '：' . $error->getMessage());
            }
        }

        return $applied;
    }

    /**
     * @param array<array-key, mixed> $pluginConfig
     *
     * @return list<mixed>
     */
    private static function declared(array $pluginConfig): array
    {
        $ai = $pluginConfig['ai'] ?? null;
        $list = is_array($ai) ? ($ai['extensions'] ?? null) : null;

        return is_array($list) ? array_values($list) : [];
    }

    private static function canonicalCode(AiExtension $extension): string
    {
        return ExtensionRules::canonicalPluginCode($extension->pluginCode());
    }

    private static function resolve(mixed $entry): ?AiExtension
    {
        if ($entry instanceof AiExtension) {
            return $entry;
        }
        if (!$entry instanceof \Closure) {
            return null;
        }
        try {
            $built = $entry->__invoke();
        } catch (\Throwable $error) {
            error_log('SandAI 扩展工厂执行失败：' . $error->getMessage());

            return null;
        }

        return $built instanceof AiExtension ? $built : null;
    }
}
