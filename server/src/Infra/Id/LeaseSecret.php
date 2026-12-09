<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 单份发号许可的敏感材料。内容只写入本对象持有的 php://temp 内存流：
 * var_dump/print_r/var_export 只会看到流对象元信息，看不到令牌、物理会话或直连目标；
 * SplFileObject 自身禁止序列化，许可因此不能把令牌带出本进程。
 */
final class LeaseSecret
{
    private readonly \SplFileObject $storage;

    public function __construct(string $token, string $sessionId, IdNodeTarget $target)
    {
        $targetJson = json_encode($target->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = bin2hex($token) . "\n" . bin2hex($sessionId) . "\n" . bin2hex($targetJson) . "\n";
        $this->storage = new \SplFileObject('php://temp', 'r+');
        $this->storage->fwrite($payload);
    }

    public function token(): string
    {
        return self::decodeHex($this->line(0), 'token');
    }

    public function sessionId(): string
    {
        return self::decodeHex($this->line(1), 'sessionId');
    }

    public function target(): IdNodeTarget
    {
        $json = self::decodeHex($this->line(2), 'target');
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \LogicException('发号许可目标材料不可解码', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new \LogicException('发号许可目标材料形状不正确');
        }

        return IdNodeTarget::fromArray($decoded);
    }

    private function line(int $index): string
    {
        $this->storage->fseek(0);
        $line = '';
        for ($current = 0; $current <= $index; $current++) {
            $line = $this->storage->fgets();
            if ($line === '') {
                throw new \LogicException('发号许可敏感材料不在本进程内存');
            }
        }

        return rtrim($line, "\r\n");
    }

    private static function decodeHex(string $value, string $field): string
    {
        if ($value === '' || strlen($value) % 2 !== 0 || preg_match('/^[0-9a-f]+$/', $value) !== 1) {
            throw new \LogicException('发号许可敏感材料 ' . $field . ' 编码不正确');
        }
        $decoded = hex2bin($value);
        if (!is_string($decoded)) {
            throw new \LogicException('发号许可敏感材料 ' . $field . ' 不可解码');
        }

        return $decoded;
    }
}
