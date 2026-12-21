<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * PostgreSQL 与 MySQL 8.4 迁移失败边界与人工结案契约（P0-02）：
 * 明确区分各类中断场景的自动行为、最终推荐状态与 reconcile 结案许可条件，
 * 禁止伪造 PG 前序回滚，禁止 MySQL 隐式提交后自动重放。
 */
final class MigrationFailureContract
{
    public const SCENARIO_NOT_STARTED = 'not_started';
    public const SCENARIO_PG_ROLLED_BACK_CLEAN = 'pg_rolled_back_clean';
    public const SCENARIO_PG_PRIOR_COMMITTED = 'pg_prior_committed';
    public const SCENARIO_MYSQL_STEP_N_FAILED = 'mysql_step_n_failed';
    public const SCENARIO_MYSQL_DDL_RECEIPT_MISSING = 'mysql_ddl_receipt_missing';
    public const SCENARIO_CONNECTION_LOST_UNKNOWN = 'connection_lost_unknown';
    public const SCENARIO_POST_MIGRATION_ASSEMBLY_FAILED = 'post_migration_assembly_failed';
    public const SCENARIO_POST_UPGRADE_CLEANUP_FAILED = 'post_upgrade_cleanup_failed';

    public const FINAL_STATE_ORIGINAL_STABLE = 'original_stable';
    public const FINAL_STATE_BROKEN = 'broken';
    public const FINAL_STATE_DISABLED_OR_BROKEN = 'disabled_or_broken';
    public const FINAL_STATE_SUCCEEDED_WITH_CLEANUP = 'succeeded_with_cleanup_todo';

    /**
     * 基于开放意图、方言、批次前序提交状态与结构边界探测结果，返回确定性的失败分类与可结案动作。
     *
     * @return array{
     *     scenario: string,
     *     recommended_state: string,
     *     auto_replay_allowed: bool,
     *     can_abort: bool,
     *     can_finalize: bool,
     *     available_actions: list<string>,
     *     summary: string
     * }
     */
    public static function classifyOpenAttempt(
        MigrationAttempt $attempt,
        MigrationDialect $dialect,
        bool $hasPriorCommittedInBatch,
        bool $originalBoundaryMatches,
        bool $terminalBoundaryMatches,
    ): array {
        $isBaseline = $attempt->operation === 'adopt_baseline'
            || ($attempt->namespace === 'host' && $attempt->version === '0001' && $attempt->direction === 'up');

        if ($attempt->state === MigrationAttempt::STATE_PREPARED) {
            return [
                'scenario' => self::SCENARIO_NOT_STARTED,
                'recommended_state' => self::FINAL_STATE_ORIGINAL_STABLE,
                'auto_replay_allowed' => false,
                'can_abort' => $originalBoundaryMatches,
                'can_finalize' => false,
                'available_actions' => $originalBoundaryMatches ? ['abort'] : [],
                'summary' => '迁移尚未发送业务 SQL；原边界完整时可直接 reconcile --resolve=abort 结案。',
            ];
        }

        if ($dialect === MigrationDialect::Postgres) {
            $canFinalize = $isBaseline && $terminalBoundaryMatches;
            $actions = [];
            if ($canFinalize) {
                $actions[] = 'finalize';
            }
            if ($originalBoundaryMatches) {
                $actions[] = 'abort';
            }

            if ($hasPriorCommittedInBatch) {
                return [
                    'scenario' => self::SCENARIO_PG_PRIOR_COMMITTED,
                    'recommended_state' => self::FINAL_STATE_BROKEN,
                    'auto_replay_allowed' => false,
                    'can_abort' => $originalBoundaryMatches,
                    'can_finalize' => $canFinalize,
                    'available_actions' => $actions,
                    'summary' => 'PostgreSQL 批次前序迁移已提交，当前迁移事务失败或提交未知；保留前序已提交账本，禁止伪造前序回滚，普通意图禁止绕过事务证据强行 finalize。',
                ];
            }

            if ($originalBoundaryMatches) {
                return [
                    'scenario' => self::SCENARIO_PG_ROLLED_BACK_CLEAN,
                    'recommended_state' => self::FINAL_STATE_ORIGINAL_STABLE,
                    'auto_replay_allowed' => false,
                    'can_abort' => true,
                    'can_finalize' => $canFinalize,
                    'available_actions' => $actions,
                    'summary' => 'PostgreSQL 当前迁移事务确认回滚且无前序已提交变更；核对原始结构与账本后可 abort 结案。',
                ];
            }

            return [
                'scenario' => self::SCENARIO_CONNECTION_LOST_UNKNOWN,
                'recommended_state' => self::FINAL_STATE_BROKEN,
                'auto_replay_allowed' => false,
                'can_abort' => false,
                'can_finalize' => $canFinalize,
                'available_actions' => $actions,
                'summary' => 'PostgreSQL 开放意图提交结果未知且原边界不再完整；保留现场并按恢复证据人工处置，普通意图不得直接 finalize。',
            ];
        }

        // MySQL 8.4：DDL 逐语句隐式提交，严禁自动重放
        $isHost0007MissingDmlReceipt = $attempt->namespace === 'host'
            && $attempt->version === '0007'
            && $attempt->completedSteps < $attempt->stepCount;
        $canFinalize = $terminalBoundaryMatches && !$isHost0007MissingDmlReceipt;
        $canAbort = $originalBoundaryMatches;
        $actions = [];
        if ($canFinalize) {
            $actions[] = 'finalize';
        }
        if ($canAbort) {
            $actions[] = 'abort';
        }

        if ($terminalBoundaryMatches && $attempt->completedSteps < $attempt->stepCount) {
            return [
                'scenario' => self::SCENARIO_MYSQL_DDL_RECEIPT_MISSING,
                'recommended_state' => self::FINAL_STATE_BROKEN,
                'auto_replay_allowed' => false,
                'can_abort' => $canAbort,
                'can_finalize' => $canFinalize,
                'available_actions' => $actions,
                'summary' => sprintf(
                    'MySQL DDL 已落盘但回执未写入（已确认 %d/%d 步）；禁止自动重放，核验目标终态与数据证据后按 reconcile 人工结案。',
                    $attempt->completedSteps,
                    $attempt->stepCount,
                ),
            ];
        }

        if ($attempt->errorCode === 'CONNECTION_LOST_UNKNOWN') {
            return [
                'scenario' => self::SCENARIO_CONNECTION_LOST_UNKNOWN,
                'recommended_state' => self::FINAL_STATE_BROKEN,
                'auto_replay_allowed' => false,
                'can_abort' => $canAbort,
                'can_finalize' => $canFinalize,
                'available_actions' => $actions,
                'summary' => 'MySQL 物理会话中断且提交结果未知；禁止自动重连续跑，保留开放意图并先重新探测结构边界。',
            ];
        }

        return [
            'scenario' => self::SCENARIO_MYSQL_STEP_N_FAILED,
            'recommended_state' => self::FINAL_STATE_BROKEN,
            'auto_replay_allowed' => false,
            'can_abort' => $canAbort,
            'can_finalize' => $canFinalize,
            'available_actions' => $actions,
            'summary' => sprintf(
                'MySQL 第 %d 步执行失败（前 %d/%d 步已隐式提交）；保留前序实际成果及开放意图，须恢复至可识别边界后人工结案。',
                min($attempt->completedSteps + 1, max(1, $attempt->stepCount)),
                $attempt->completedSteps,
                $attempt->stepCount,
            ),
        ];
    }
}
