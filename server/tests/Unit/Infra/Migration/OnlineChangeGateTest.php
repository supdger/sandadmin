<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5) . '/tools/check-db-change.php';

/** 大表在线变更预检的纯离线计划回归；不连接数据库、不执行 DDL。 */
final class OnlineChangeGateTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/online_change_gate_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string,mixed> $plan
     * @return list<string>
     */
    private function reasons(array $plan): array
    {
        $path = $this->dir . '/plan.json';
        file_put_contents($path, json_encode($plan, JSON_UNESCAPED_SLASHES));

        return array_values(array_unique(array_map(
            static function (array $issue): string {
                $reason = $issue['reason'] ?? '';
                return is_string($reason) ? $reason : '';
            },
            ocCheckPlan($path),
        )));
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function plan(string $sql = 'ALTER TABLE sand_tool_probe ADD COLUMN note varchar(128) NULL;', array $override = [], string $path = '0008_add_probe_note.sql'): array
    {
        $change = [
            'table' => 'sand_tool_probe',
            'operation' => 'add_column',
            'row_estimate' => 1000,
            'table_bytes' => 1000000,
            'index_bytes' => 100000,
            'statistics_source' => 'catalog',
            'partitioned' => false,
            'privileges_verified' => true,
            'target_verified' => true,
            'object_matches_baseline' => true,
        ];
        $changeOverride = $override['change'] ?? [];
        if (!is_array($changeOverride)) {
            $changeOverride = [];
        }
        foreach ($changeOverride as $key => $value) {
            $change[$key] = $value;
        }
        unset($override['change']);
        $base = [
            'plan_version' => 1,
            'environment' => 'test',
            'database' => [
                'dialect' => 'pgsql',
                'identity' => 'db-host:5432/sand_test',
                'structure_sha256' => str_repeat('a', 64),
                'baseline_structure_sha256' => str_repeat('a', 64),
            ],
            'target' => ['identity' => 'db-host:5432/sand_test'],
            'recovery_point' => ['id' => 'snapshot-2026-12-07', 'captured_at' => '2026-12-07T12:00:00+08:00'],
            'candidate' => ['path' => $path, 'sha256' => hash('sha256', $sql), 'sql' => $sql],
            'changes' => [$change],
        ];
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = array_merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    public function testSmallVerifiedPlanPassesOffline(): void
    {
        self::assertSame([], $this->reasons($this->plan()));
    }

    public function testRejectsLargeUnknownAndMixedChanges(): void
    {
        $justBelowRows = $this->plan(override: ['change' => ['row_estimate' => 999999]]);
        self::assertSame([], $this->reasons($justBelowRows));
        $equalRows = $this->plan(override: ['change' => ['row_estimate' => 1000000]]);
        self::assertSame([], $this->reasons($equalRows));
        $rowPlan = $this->plan(override: ['change' => ['row_estimate' => 1000001]]);
        self::assertContains('ROW_LIMIT_EXCEEDED', $this->reasons($rowPlan));

        $justBelowBytes = $this->plan(override: ['change' => ['table_bytes' => 9999900000, 'index_bytes' => 99999]]);
        self::assertSame([], $this->reasons($justBelowBytes));
        $equalBytes = $this->plan(override: ['change' => ['table_bytes' => 9999900000, 'index_bytes' => 100000]]);
        self::assertSame([], $this->reasons($equalBytes));
        $bytePlan = $this->plan(override: ['change' => ['table_bytes' => 10000000001]]);
        self::assertContains('BYTE_LIMIT_EXCEEDED', $this->reasons($bytePlan));

        $unknownPlan = $this->plan(override: ['change' => ['row_estimate' => null, 'statistics_source' => 'missing']]);
        self::assertContains('SIZE_UNKNOWN', $this->reasons($unknownPlan));

        // 目标核验自陈字段不再参与离线判定；真实 TARGET_UNVERIFIED 只能由 --probe 产生
        $targetPlan = $this->plan(override: ['change' => [
            'privileges_verified' => false,
            'target_verified' => false,
            'object_matches_baseline' => false,
        ]]);
        self::assertSame([], $this->reasons($targetPlan));

        $mixedPlan = $this->plan("ALTER TABLE sand_tool_probe ADD COLUMN note varchar(128) NULL;\nUPDATE sand_tool_probe SET note='x';");
        self::assertContains('BACKFILL_IN_ONLINE_DDL', $this->reasons($mixedPlan));

        $frozen = $this->plan(path: '0007_align_metric_sample_columns.sql');
        self::assertContains('FROZEN_MIGRATION_REPLAY', $this->reasons($frozen));

        $bareConcurrent = $this->plan('CREATE INDEX CONCURRENTLY ix_sand_tool_probe_note ON sand_tool_probe (note);');
        self::assertContains('CONCURRENT_INDEX_UNGUARDED', $this->reasons($bareConcurrent));
    }


    public function testCandidateTablesMustMatchVerifiedChanges(): void
    {
        $sql = 'ALTER TABLE sand_tool_other ADD COLUMN note varchar(128) NULL;';
        self::assertContains('AFFECTED_TABLE_UNVERIFIED', $this->reasons($this->plan($sql)));

        $sql = 'ALTER TABLE sand_tool_probe ADD COLUMN note varchar(128) NULL;';
        $plan = $this->plan($sql);
        if (!is_array($plan['changes'])) { self::fail('fixture changes missing'); }
        $extra = $plan['changes'][0];
        if (!is_array($extra)) { self::fail('fixture change missing'); }
        $extra['table'] = 'sand_tool_unused';
        $plan['changes'][] = $extra;
        self::assertContains('PLAN_TABLE_NOT_IN_CANDIDATE', $this->reasons($plan));
    }

    public function testBindingMismatchIsRejected(): void
    {
        $plan = $this->plan(override: [
            'target' => ['identity' => 'other-host:5432/sand_test'],
            'database' => ['baseline_structure_sha256' => str_repeat('b', 64)],
        ]);
        $reasons = $this->reasons($plan);
        self::assertContains('TARGET_IDENTITY_MISMATCH', $reasons);
        self::assertContains('OBJECT_DIFFERS_FROM_BASELINE', $reasons);
    }

    public function testCandidateDigestIsBound(): void
    {
        $sql = 'ALTER TABLE sand_tool_probe ADD COLUMN note varchar(128) NULL;';
        $plan = $this->plan($sql);
        if (!is_array($plan['candidate'])) {
            self::fail('fixture candidate missing');
        }
        $plan['candidate']['sha256'] = str_repeat('0', 64);
        self::assertContains('CANDIDATE_DIGEST_MISMATCH', $this->reasons($plan));
    }

    public function testGuardedConcurrentIndexStillReportsExecutionBlocked(): void
    {
        $sql = "SET lock_timeout='1s'; CREATE INDEX CONCURRENTLY ix_sand_tool_probe_note ON sand_tool_probe (note);";
        $reasons = $this->reasons($this->plan($sql));
        self::assertContains('SESSION_OR_TRANSACTION_SQL', $reasons);
        self::assertContains('ONLINE_EXECUTION_BLOCKED', $reasons);
        self::assertNotContains('CONCURRENT_INDEX_UNGUARDED', $reasons);
    }
    public function testCreateTableRequiresCompletePrestateConfirmation(): void
    {
        $sql = 'CREATE TABLE sand_tool_probe (id bigint NOT NULL);';
        $plan = $this->plan($sql, ['change' => [
            'operation' => 'create_table',
            'row_estimate' => 0,
            'table_bytes' => 0,
            'index_bytes' => 0,
            'prestate_confirmed' => false,
        ]]);
        self::assertContains('PRESTATE_UNCONFIRMED', $this->reasons($plan));

        $plan = $this->plan($sql, ['change' => [
            'operation' => 'create_table',
            'row_estimate' => 0,
            'table_bytes' => 0,
            'index_bytes' => 0,
            'prestate_confirmed' => true,
        ]]);
        self::assertSame([], $this->reasons($plan));
    }

    public function testCommittedFixturesRepresentPassAndRejectCases(): void
    {
        $fixture = __DIR__ . '/fixtures/online-change/';
        self::assertSame([], ocCheckPlan($fixture . 'valid-small-plan.json'));
        self::assertContains('ROW_LIMIT_EXCEEDED', array_column(ocCheckPlan($fixture . 'row-limit-plan.json'), 'reason'));
        self::assertContains('BYTE_LIMIT_EXCEEDED', array_column(ocCheckPlan($fixture . 'byte-limit-plan.json'), 'reason'));
        self::assertContains('SIZE_UNKNOWN', array_column(ocCheckPlan($fixture . 'unknown-size-plan.json'), 'reason'));
        self::assertContains('CONCURRENT_INDEX_UNGUARDED', array_column(ocCheckPlan($fixture . 'bare-concurrent-index-plan.json'), 'reason'));
        self::assertContains('FROZEN_MIGRATION_REPLAY', array_column(ocCheckPlan($fixture . 'frozen-0007-plan.json'), 'reason'));
    }

    public function testInvalidPlanWithProbeNeverReportsTargetVerifiedTrue(): void
    {
        $badPlan = sys_get_temp_dir() . '/sand-bad-online-plan-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($badPlan, '{"broken":true}');
        try {
            $issues = ocCheckPlan($badPlan, true);
            ob_start();
            ocPrint($issues, 'json', true);
            $out = (string) ob_get_clean();
            $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertFalse($decoded['ok']);
            self::assertFalse($decoded['offline_ok']);
            self::assertFalse($decoded['target_verified'], '坏计划提前退出时绝不得输出 target_verified=true');
        } finally {
            @unlink($badPlan);
        }
    }
}
