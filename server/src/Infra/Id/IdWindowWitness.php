<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 独立窗口见证端端口。所有方法返回前都必须完成类型、目标、代次与上下界校验；
 * 网络错误、超时或不可解码一律视为结果不明，不提供撤销 pending 的旁路。
 */
interface IdWindowWitness
{
    /** @throws SnowflakeUnavailableException 结果不明、冲突或冻结 */
    public function readDomain(): WitnessDomain;

    /** @throws SnowflakeUnavailableException 结果不明、冲突或冻结 */
    public function readNode(int $nodeId): WitnessNode;

    /** @throws SnowflakeUnavailableException 条件冲突、冻结或结果不明 */
    public function reserve(WitnessReserve $operation): void;

    /** @throws SnowflakeUnavailableException 条件冲突、冻结或结果不明 */
    public function seal(WitnessSeal $operation): void;

    /** 先验证登记授权，返回一次性授权令牌；此时不得开放号段。 */
    public function authorizeRegistration(WitnessRegistration $registration): string;

    /** 生产启用前由见证端核验独立部署、旧写主隔离与清白号段证据。 */
    public function attestProduction(string $evidence, WitnessRegistration $registration): void;

    /**
     * 恢复修复主库前先由见证端核验隔离证据、冻结代次与水位集合，返回一次性授权令牌。
     *
     * @param array<int, int> $untilByNode 已证明的每节点排他上界，取 max(confirmed,reserved)
     * @param IdNodeTarget $target 恢复证据绑定的新权威写主；冻结域可在见证授权下从旧主迁移到该目标
     */
    public function authorizeRecovery(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target): string;

    /** @throws SnowflakeUnavailableException 权限不足、证据不符或结果不明 */
    public function register(WitnessRegistration $registration): void;

    /** @throws SnowflakeUnavailableException 权限不足、证据不符或结果不明 */
    public function freeze(string $evidence, int $expectedGeneration): void;

    /**
     * @param array<int, int> $untilByNode 已证明的每节点排他上界，取 max(confirmed,reserved)
     *
     * @throws SnowflakeUnavailableException 权限不足、证据不符或结果不明
     */
    public function recover(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target, string $authorizationToken = ''): void;
}
