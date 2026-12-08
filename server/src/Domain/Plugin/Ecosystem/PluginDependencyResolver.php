<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 插件依赖图解析器。输入是一组候选清单与已装版本表：依赖可以先由
 * 候选集合满足，也可以由已装插件满足；拓扑序只对候选集合计算，
 * 同一轮内依赖永远排在依赖方之前，顺序按标识字典序确定化。
 */
final class PluginDependencyResolver
{
    public function __construct(private readonly CompatibilityMatrix $compatibility)
    {
    }

    /**
     * @param list<SandPluginManifest> $manifests
     * @param array<string, string> $installedVersions
     */
    public function resolve(array $manifests, array $installedVersions = []): PluginDependencyResolution
    {
        $problems = [];
        $versions = [];
        foreach ($installedVersions as $app => $version) {
            if (!SandPluginManifestValidator::validApp($app)) {
                $problems[] = '已装插件版本表含非法插件标识：' . $app;
                continue;
            }
            if (!KernelApiVersion::isSemver($version)) {
                $problems[] = '已装插件 ' . $app . ' 的版本不是严格语义化版本';
                continue;
            }
            $versions[$app] = $version;
        }

        $byApp = [];
        foreach ($manifests as $manifest) {
            $app = $manifest->app;
            if (isset($byApp[$app])) {
                $problems[] = '插件标识不唯一：' . $app;
                continue;
            }
            $byApp[$app] = $manifest;
            $versions[$app] = $manifest->version;
            foreach ($this->compatibility->check($manifest) as $problem) {
                $problems[] = $problem;
            }
        }

        $requiresWithin = [];
        foreach ($byApp as $app => $manifest) {
            $dependencies = array_keys($manifest->requires);
            sort($dependencies);
            $requiresWithin[$app] = [];
            foreach ($dependencies as $dependency) {
                $constraintText = $manifest->requires[$dependency];
                $version = $versions[$dependency] ?? null;
                if ($version === null) {
                    $problems[] = '插件 ' . $app . ' 的依赖未安装或不在本轮候选：' . $dependency
                        . '（要求 ' . $constraintText . '）';
                } elseif (!SemverConstraint::parse($constraintText)->satisfies($version)) {
                    $problems[] = '插件 ' . $app . ' 要求 ' . $dependency . ' ' . $constraintText
                        . '，实际版本 ' . $version;
                }
                if (isset($byApp[$dependency])) {
                    $requiresWithin[$app][] = $dependency;
                }
            }
        }

        $order = $this->topologicalOrder($byApp, $requiresWithin);
        if (count($order) !== count($byApp)) {
            $cycle = $this->cyclePath($requiresWithin);
            $problems[] = $cycle === []
                ? '插件依赖图存在循环依赖'
                : '插件依赖图存在循环依赖：' . implode(' -> ', $cycle);
            $order = [];
        }

        return new PluginDependencyResolution($order, $problems);
    }

    /**
     * Kahn 拓扑排序；每一轮可选节点都按标识字典序取，保证同一输入永远同一输出。
     *
     * @param array<string, SandPluginManifest> $byApp
     * @param array<string, list<string>> $requiresWithin app => 本轮候选内的依赖列表
     *
     * @return list<string>
     */
    private function topologicalOrder(array $byApp, array $requiresWithin): array
    {
        $inDegree = [];
        $dependents = [];
        foreach (array_keys($byApp) as $app) {
            $inDegree[$app] = 0;
            $dependents[$app] = [];
        }
        foreach ($requiresWithin as $app => $dependencies) {
            foreach ($dependencies as $dependency) {
                if (!isset($inDegree[$app], $dependents[$dependency])) {
                    continue;
                }
                $inDegree[$app]++;
                $dependents[$dependency][] = $app;
            }
        }
        $ready = [];
        foreach ($inDegree as $app => $degree) {
            if ($degree === 0) {
                $ready[] = $app;
            }
        }
        sort($ready);
        $order = [];
        while ($ready !== []) {
            $app = array_shift($ready);
            $order[] = $app;
            $children = $dependents[$app] ?? [];
            sort($children);
            foreach ($children as $dependent) {
                $inDegree[$dependent]--;
                if ($inDegree[$dependent] === 0) {
                    $ready[] = $dependent;
                }
            }
            sort($ready);
        }

        return $order;
    }

    /**
     * 找一条确定的循环路径；找不到时返回空列表，由调用方给概括问题。
     *
     * @param array<string, list<string>> $requiresWithin
     *
     * @return list<string>
     */
    private function cyclePath(array $requiresWithin): array
    {
        $apps = array_keys($requiresWithin);
        sort($apps);
        $state = [];
        $stack = [];
        foreach ($apps as $app) {
            $found = $this->visitCycle($app, $requiresWithin, $state, $stack);
            if ($found !== []) {
                return $found;
            }
        }

        return [];
    }

    /**
     * @param array<string, list<string>> $requiresWithin
     * @param array<string, int> $state 0=未访问 1=在栈中 2=已完成
     * @param list<string> $stack
     *
     * @return list<string>
     */
    private function visitCycle(string $app, array $requiresWithin, array &$state, array &$stack): array
    {
        $mark = $state[$app] ?? 0;
        if ($mark === 2) {
            return [];
        }
        if ($mark === 1) {
            $start = array_search($app, $stack, true);
            if (!is_int($start)) {
                return [];
            }
            $cycle = array_slice($stack, $start);
            $cycle[] = $app;

            return $cycle;
        }
        $state[$app] = 1;
        $stack[] = $app;
        $dependencies = $requiresWithin[$app] ?? [];
        sort($dependencies);
        foreach ($dependencies as $dependency) {
            $found = $this->visitCycle($dependency, $requiresWithin, $state, $stack);
            if ($found !== []) {
                return $found;
            }
        }
        array_pop($stack);
        $state[$app] = 2;

        return [];
    }
}
