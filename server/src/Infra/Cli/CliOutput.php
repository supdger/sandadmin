<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cli;

use Sandadmin\Domain\Security\Redactor;

/** CLI 输出收口：所有经过本类的文本与 JSON 先走统一脱敏器。 */
final class CliOutput
{
    private readonly Redactor $redactor;

    public function __construct(?Redactor $redactor = null)
    {
        $this->redactor = $redactor ?? Redactor::standard();
    }

    public function error(string $message): void
    {
        fwrite(STDERR, $this->redactor->redactText($message) . "\n");
    }

    public function line(string $message): void
    {
        echo $this->redactor->redactText($message) . "\n";
    }

    /** @param array<array-key, mixed> $payload */
    public function json(array $payload): void
    {
        $json = json_encode(
            $this->redactor->redactContext($payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($json === false) {
            throw new \RuntimeException('CLI_JSON_ENCODE_FAILED');
        }
        echo $json . "\n";
    }
}
