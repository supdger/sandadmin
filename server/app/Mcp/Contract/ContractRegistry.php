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

    private readonly PublishedContractHistoryInterface $publishedHistory;

    /** @param list<ModuleBlueprint|array<string, mixed>> $contracts */
    public function __construct(
        array $contracts,
        PublishedContractHistoryInterface $publishedHistory,
        ?BlueprintValidator $validator = null,
    ) {
        $this->validator = $validator ?? new BlueprintValidator();
        $this->publishedHistory = $publishedHistory;
        foreach ($contracts as $contract) {
            $this->register($contract);
        }
    }

    /**
     * 兼容旧名称：即使调用方声称已校验，这里仍会重新强制预检。
     *
     * @param list<array<string, mixed>> $documents
     */
    public static function fromValidatedDocuments(
        array $documents,
        PublishedContractHistoryInterface $publishedHistory,
    ): self {
        return self::fromDocuments($documents, $publishedHistory);
    }

    /** @param list<array<string, mixed>> $documents */
    public static function fromDocuments(array $documents, PublishedContractHistoryInterface $publishedHistory): self
    {
        $registry = new self([], $publishedHistory);
        foreach ($documents as $document) {
            $registry->register($document);
        }

        return $registry;
    }

    /**
     * 注册契约；同模块新版必须以注册表内的权威最新发布基线为参照通过跨版本演进校验。
     * 冷启动实例只从经独立最新检查点及全量演进校验的可信发布历史读取基线；
     * 每次登记均重新确认历史仍有效。调用方传入基线仅允许作为一致性断言，
     * 绝不作为权威来源。可信历史没有该模块时只接受 1.0.0 首次全新发布。
     *
     * @param ModuleBlueprint|array<string, mixed> $contract
     * @param ModuleBlueprint|array<string, mixed>|null $publishedBaseline 调用方一致性断言；任何不一致都拒绝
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
        $authoritativeBaselineDocument = $this->documents[$moduleId] ?? null;
        $suppliedBaselineDocument = $publishedBaseline !== null ? self::documentOf($publishedBaseline) : null;
        if ($suppliedBaselineDocument !== null) {
            $suppliedBaselineErrors = $this->validator->validate($suppliedBaselineDocument);
            if ($suppliedBaselineErrors !== []) {
                throw self::validationException('已发布基线契约预检失败', $suppliedBaselineErrors);
            }
        }

        $baselineDocument = null;
        $trustedBaselineDocument = $this->publishedHistory->latestPublished($moduleId);
        if ($authoritativeBaselineDocument !== null) {
            if (
                $suppliedBaselineDocument !== null
                && !self::sameDocument($suppliedBaselineDocument, $authoritativeBaselineDocument)
            ) {
                throw new InvalidArgumentException('传入基线不是权威最新发布基线，禁止覆盖已登记历史：' . $moduleId);
            }
            $baselineDocument = $authoritativeBaselineDocument;
        } else {
            if ($trustedBaselineDocument !== null) {
                $trustedBaselineErrors = $this->validator->validate($trustedBaselineDocument);
                if ($trustedBaselineErrors !== []) {
                    throw self::validationException('可信发布历史基线契约预检失败', $trustedBaselineErrors);
                }
                if (self::stringValue($trustedBaselineDocument, 'module_id') !== $moduleId) {
                    throw new InvalidArgumentException('可信发布历史基线模块不一致，拒绝登记：' . $moduleId);
                }
                if (
                    $suppliedBaselineDocument !== null
                    && !self::sameDocument($suppliedBaselineDocument, $trustedBaselineDocument)
                ) {
                    throw new InvalidArgumentException('传入基线与可信发布历史最新基线不一致，拒绝登记：' . $moduleId);
                }
                $baselineDocument = $trustedBaselineDocument;
            } else {
                if ($suppliedBaselineDocument !== null) {
                    throw new InvalidArgumentException('调用方传入基线不是可信发布历史来源，禁止采用：' . $moduleId);
                }
                if ($blueprint->schemaVersion !== '1.0.0') {
                    throw new InvalidArgumentException('冷启动缺少权威已发布基线，拒绝登记非首个契约版本：' . $moduleId);
                }
            }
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
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private static function sameDocument(array $left, array $right): bool
    {
        $leftCanonical = ModuleBlueprint::fromArray($left)->toArray();
        $rightCanonical = ModuleBlueprint::fromArray($right)->toArray();

        return json_encode(self::normalizeForComparison($leftCanonical)) === json_encode(self::normalizeForComparison($rightCanonical));
    }

    private static function normalizeForComparison(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalizeForComparison(...), $value);
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[(string) $key] = self::normalizeForComparison($item);
        }
        ksort($normalized);

        return $normalized;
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
