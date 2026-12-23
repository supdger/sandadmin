<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 静态契约注册表：调用方显式传入契约数组，不做目录扫描或反射发现。 */
final class ContractRegistry implements ContractRegistryInterface
{
    /** @var array<string, ModuleBlueprint> */
    private array $contracts = [];

    /** @param list<ModuleBlueprint> $contracts */
    public function __construct(array $contracts)
    {
        foreach ($contracts as $contract) {
            if (isset($this->contracts[$contract->moduleId])) {
                throw new InvalidArgumentException('重复注册模块契约：' . $contract->moduleId);
            }
            $this->contracts[$contract->moduleId] = $contract;
        }
    }

    /**
     * @param list<array<string, mixed>> $documents 已按 BlueprintValidator 全量通过的契约文档
     */
    public static function fromValidatedDocuments(array $documents): self
    {
        $contracts = [];
        foreach ($documents as $document) {
            $contracts[] = ModuleBlueprint::fromArray($document);
        }

        return new self($contracts);
    }

    /** @return array<string, ModuleBlueprint> */
    public function developmentContracts(): array
    {
        return $this->contracts;
    }

    /** @return array<string, ModuleBlueprint> */
    public function productionContracts(): array
    {
        $production = [];
        foreach ($this->contracts as $moduleId => $contract) {
            if ($contract->productionEnabled) {
                $production[$moduleId] = $contract;
            }
        }

        return $production;
    }

    public function productionContract(string $moduleId): ?ModuleBlueprint
    {
        $contract = $this->contracts[$moduleId] ?? null;
        if (!$contract instanceof ModuleBlueprint || !$contract->productionEnabled) {
            return null;
        }

        return $contract;
    }
}
