<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 静态契约注册表：注册入口强制确定性预检，不做目录扫描或反射发现。 */
final class ContractRegistry implements ContractRegistryInterface
{
    /** @var array<string, ModuleBlueprint> */
    private array $contracts = [];

    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    private readonly BlueprintValidator $validator;

    /** @param list<ModuleBlueprint|array<string, mixed>> $contracts */
    public function __construct(array $contracts = [], ?BlueprintValidator $validator = null)
    {
        $this->validator = $validator ?? new BlueprintValidator();
        foreach ($contracts as $contract) {
            $this->register($contract);
        }
    }

    /**
     * 兼容旧名称：即使调用方声称已校验，这里仍会重新强制预检。
     *
     * @param list<array<string, mixed>> $documents
     */
    public static function fromValidatedDocuments(array $documents): self
    {
        return self::fromDocuments($documents);
    }

    /** @param list<array<string, mixed>> $documents */
    public static function fromDocuments(array $documents): self
    {
        $registry = new self();
        foreach ($documents as $document) {
            $registry->register($document);
        }

        return $registry;
    }

    /**
     * 注册契约；同模块新版必须以已注册或显式传入的已发布基线为参照通过跨版本演进校验。
     *
     * @param ModuleBlueprint|array<string, mixed> $contract
     * @param ModuleBlueprint|array<string, mixed>|null $publishedBaseline
     */
    public function register(ModuleBlueprint|array $contract, ModuleBlueprint|array|null $publishedBaseline = null): void
    {
        $document = self::documentOf($contract);
        $errors = $this->validator->validate($document);
        if ($errors !== []) {
            throw self::validationException('契约预检失败', $errors);
        }

        $blueprint = $contract instanceof ModuleBlueprint ? $contract : ModuleBlueprint::fromArray($document);
        $moduleId = $blueprint->moduleId;
        $baselineDocument = null;
        if ($publishedBaseline !== null) {
            $baselineDocument = self::documentOf($publishedBaseline);
        } elseif (isset($this->documents[$moduleId])) {
            $baselineDocument = $this->documents[$moduleId];
        }

        if ($baselineDocument !== null) {
            $baselineErrors = $this->validator->validate($baselineDocument);
            if ($baselineErrors !== []) {
                throw self::validationException('已发布基线契约预检失败', $baselineErrors);
            }
            $evolutionErrors = $this->validator->validateEvolution($baselineDocument, $document);
            if ($evolutionErrors !== []) {
                throw self::validationException('契约跨版本演进校验失败', $evolutionErrors);
            }
            $baselineVersion = self::stringValue($baselineDocument, 'schema_version');
            if ($baselineVersion !== null && version_compare($blueprint->schemaVersion, $baselineVersion, '<=')) {
                throw new InvalidArgumentException('新版契约 schema_version 必须大于已发布基线版本：' . $moduleId);
            }
        }

        $this->contracts[$moduleId] = $blueprint;
        $this->documents[$moduleId] = $document;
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

    /**
     * @param ModuleBlueprint|array<string, mixed> $contract
     * @return array<string, mixed>
     */
    private static function documentOf(ModuleBlueprint|array $contract): array
    {
        if ($contract instanceof ModuleBlueprint) {
            return $contract->toArray();
        }

        $document = [];
        foreach ($contract as $key => $value) {
            $document[(string) $key] = $value;
        }

        return $document;
    }

    /**
     * @param list<ValidationError> $errors
     */
    private static function validationException(string $prefix, array $errors): InvalidArgumentException
    {
        $details = [];
        foreach (array_slice($errors, 0, 5) as $error) {
            $details[] = $error->code . '@' . $error->jsonPath . '：' . $error->reason;
        }

        return new InvalidArgumentException($prefix . '：' . implode('；', $details));
    }

    /** @param array<string, mixed> $data */
    private static function stringValue(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
