<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/** 给外部 Agent 消费的结构化契约校验错误。 */
final readonly class ValidationError
{
    public function __construct(
        public string $code,
        public string $jsonPath,
        public string $reason,
        public string $suggestedFix,
    ) {
    }

    /** @return array{code:string,json_path:string,reason:string,suggested_fix:string} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'json_path' => $this->jsonPath,
            'reason' => $this->reason,
            'suggested_fix' => $this->suggestedFix,
        ];
    }
}
