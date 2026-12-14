<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

return [
    'endpoint' => env('SAND_AI_ENDPOINT') ?: '',
    'model' => env('SAND_AI_MODEL') ?: '',
    'credential_ref' => env('SAND_AI_CREDENTIAL_REF') ?: 'sand_ai_api_key',
    'timeout_ms' => min(120000, max(1000, (int) env('SAND_AI_TIMEOUT_MS', 30000))),
    'max_output_tokens' => max(256, (int) env('SAND_AI_MAX_OUTPUT_TOKENS', 2048)),
    'input_cost_micros' => max(0, (int) env('SAND_AI_INPUT_COST_MICROS', 0)),
    'output_cost_micros' => max(0, (int) env('SAND_AI_OUTPUT_COST_MICROS', 0)),
    'currency' => strtoupper((string) env('SAND_AI_CURRENCY', 'USD')),
];
