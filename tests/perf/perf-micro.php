#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** 进程内组件微基准：只用于归因，不能当作 HTTP QPS。 */

require dirname(__DIR__, 2) . '/server/vendor/autoload.php';

use Sandadmin\Module\Org\OrgInput;
use Sandadmin\Tests\Perf\BenchAuthenticator;

$iterations = max(10, (int) ($_SERVER['argv'][1] ?? 10000));
$payload = [
    'name' => '沙盒压测',
    'path' => '/api/dev/bench/json',
    'enabled' => true,
    'score' => 12.5,
    'empty' => null,
    'items' => [['id' => 1, 'label' => 'alpha'], ['id' => 2, 'label' => 'beta']],
];
$body = ['name' => '压测组织', 'user_id' => 42, 'ids' => [1, 2, 3], 'status' => 'enabled', 'sort' => 7];
$authenticator = new BenchAuthenticator();

$results = [
    'json_encode_contract_payload' => measure(static function () use ($payload): void {
        json_encode(['code' => 'OK', 'message' => '操作成功', 'data' => $payload, 'request_id' => 'bench-request'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }, $iterations),
    'org_input_valid' => measure(static function () use ($body): void {
        OrgInput::requiredText($body, 'name');
        OrgInput::requiredId($body, 'user_id');
        OrgInput::idList($body, 'ids', true);
        OrgInput::status($body);
        OrgInput::sort($body);
    }, $iterations),
    'bench_authenticator_hit' => measure(static function () use ($authenticator): void {
        $authenticator->authenticate(BenchAuthenticator::TOKEN);
    }, $iterations),
];

echo json_encode(['iterations' => $iterations, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

/** @return array{median_ns:float,p99_ns:float,min_ns:float,max_ns:float} */
function measure(callable $operation, int $iterations): array
{
    for ($index = 0; $index < 200; $index++) {
        $operation();
    }
    $samples = [];
    $rounds = 30;
    $batch = max(1, intdiv($iterations, $rounds));
    for ($round = 0; $round < $rounds; $round++) {
        $start = hrtime(true);
        for ($index = 0; $index < $batch; $index++) {
            $operation();
        }
        $samples[] = (hrtime(true) - $start) / $batch;
    }
    sort($samples);
    $count = count($samples);

    return [
        'median_ns' => round($samples[intdiv($count - 1, 2)], 2),
        'p99_ns' => round($samples[min($count - 1, (int) ceil($count * 0.99) - 1)], 2),
        'min_ns' => round($samples[0], 2),
        'max_ns' => round($samples[$count - 1], 2),
    ];
}
