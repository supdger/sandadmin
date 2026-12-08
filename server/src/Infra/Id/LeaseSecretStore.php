<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 发号许可敏感材料的非静态保管处。材料写入 php://memory 流：var_dump/print_r
 * 只暴露 opaque resource，不展开 token、会话或直连目标；保管处随许可对象生命周期销毁。
 *
 * @phpstan-type LeaseSecret array{token:string,sessionId:string,target:IdNodeTarget}
 */
final class LeaseSecretStore
{
    /** @var resource 内存流是故意不透明载体；不能把敏感材料改回数组或字符串属性。 */
    private readonly mixed $values;

    public function __construct(string $token, string $sessionId, IdNodeTarget $target)
    {
        $stream = fopen('php://memory', 'rb+');
        if (!is_resource($stream)) {
            throw new \RuntimeException('发号许可敏感材料保管处创建失败');
        }
        fwrite($stream, json_encode([
            'token' => base64_encode($token),
            'sessionId' => base64_encode($sessionId),
            'target' => $target->toArray(),
        ], JSON_THROW_ON_ERROR));
        $this->values = $stream;
    }

    public function token(): string
    {
        return $this->value()['token'];
    }

    public function sessionId(): string
    {
        return $this->value()['sessionId'];
    }

    public function target(): IdNodeTarget
    {
        return $this->value()['target'];
    }

    /** @return array{token:string,sessionId:string,target:IdNodeTarget} */
    private function value(): array
    {
        if (!is_resource($this->values)) {
            throw new \LogicException('发号许可敏感材料保管处已失效');
        }
        rewind($this->values);
        $raw = stream_get_contents($this->values);
        if (!is_string($raw) || $raw === '') {
            throw new \LogicException('发号许可敏感材料保管处为空');
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \LogicException('发号许可敏感材料保管处形状非法');
        }
        $token = $decoded['token'] ?? null;
        $sessionId = $decoded['sessionId'] ?? null;
        $target = $decoded['target'] ?? null;
        if (!is_string($token) || !is_string($sessionId) || !is_array($target)) {
            throw new \LogicException('发号许可敏感材料保管处形状非法');
        }

        $rawToken = base64_decode($token, true);
        $rawSessionId = base64_decode($sessionId, true);
        if (!is_string($rawToken) || !is_string($rawSessionId)) {
            throw new \LogicException('发号许可敏感材料保管处编码非法');
        }

        return ['token' => $rawToken, 'sessionId' => $rawSessionId, 'target' => IdNodeTarget::fromArray($target)];
    }
}
