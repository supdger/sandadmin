<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/** 显式静态注册表接口：实现方只能注入固定清单，禁止运行时反射扫描。 */
interface ContractRegistryInterface
{
    /**
     * 注册契约；实现方必须在内部完成单份预检，并强制以权威最新发布基线完成跨版本演进校验。
     *
     * @param ModuleBlueprint|array<string, mixed> $contract
     * @param ModuleBlueprint|array<string, mixed>|null $publishedBaseline 仅作调用方一致性断言；权威基线只能来自实现方注入的可信发布历史
     */
    public function register(ModuleBlueprint|array $contract, ModuleBlueprint|array|null $publishedBaseline = null): void;

    /** @return array<string, ModuleBlueprint> 全部开发期契约元数据，键为 module_id */
    public function developmentContracts(): array;

    /** @return array<string, ModuleBlueprint> 生产期允许加载的运行时契约子集，键为 module_id */
    public function productionContracts(): array;

    public function productionContract(string $moduleId): ?ModuleBlueprint;
}
