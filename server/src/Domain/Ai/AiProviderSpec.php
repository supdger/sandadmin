<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 供应商适配契约的静态描述。endpoint 是供应商基础 URL，具体路径由适配器按类型补齐；
 * credentialRef 只是密钥引用，永远不是明文密钥；inputCostMicros/outputCostMicros
 * 均为每百万 Token 的 currency 百万分之一。
 */
final readonly class AiProviderSpec
{
    /** @var list<AiOperation> */
    public array $operations;

    /**
     * @param list<AiOperation> $operations
     */
    public function __construct(
        public string $name,
        public AiProviderKind $kind,
        public string $model,
        public string $endpoint,
        public int $inputCostMicros,
        public int $outputCostMicros,
        public string $currency = 'USD',
        public ?string $credentialRef = null,
        array $operations = [AiOperation::Chat, AiOperation::Completion, AiOperation::Structured],
    ) {
        if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('供应商名必须是小写蛇形或连字符标识');
        }
        if ($model === '' || mb_strlen($model) > 128) {
            throw new \InvalidArgumentException('模型名不能为空且不能超过 128 字符');
        }
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('供应商端点必须是合法 URL');
        }
        $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
        if ($kind !== AiProviderKind::Local && $scheme !== 'https') {
            throw new \InvalidArgumentException('远端供应商端点必须使用 HTTPS');
        }
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('供应商端点只支持 HTTP 或 HTTPS');
        }
        if (parse_url($endpoint, PHP_URL_USER) !== null || parse_url($endpoint, PHP_URL_PASS) !== null || parse_url($endpoint, PHP_URL_FRAGMENT) !== null) {
            throw new \InvalidArgumentException('供应商端点不得携带用户名、口令或片段');
        }
        if ($inputCostMicros < 0 || $outputCostMicros < 0) {
            throw new \InvalidArgumentException('模型成本费率不能为负数');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('成本币种必须是三位大写代码');
        }
        if ($credentialRef !== null && !preg_match('/^[a-z][a-z0-9_.-]{0,127}$/', $credentialRef)) {
            throw new \InvalidArgumentException('密钥引用格式非法');
        }
        $seen = [];
        foreach ($operations as $operation) {
            $seen[$operation->value] = true;
        }
        if ($seen === []) {
            throw new \InvalidArgumentException('供应商至少要支持一种 AI 操作');
        }
        $this->operations = array_values(array_unique($operations, SORT_REGULAR));
    }

    public function supports(AiOperation $operation): bool
    {
        return in_array($operation, $this->operations, true);
    }
}
