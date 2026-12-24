<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/**
 * 装配外部签名接口。构建进程只把规范化待签载荷交给部署方登记的签名程序，
 * 不读取生产私钥本体；签名程序以 argv 形式收到 <载荷文件> <kid>，stdout 只许
 * 返回严格 JSON 信封。argv 直接交给 proc_open，不经过 shell。
 */
final class AssemblyExternalSigner
{
    private const TIMEOUT_SECONDS = 30.0;

    /**
     * @param array<string, mixed> $payload
     * @return array{alg: string, kid: string, sig: string}
     */
    public static function signPayload(array $payload, string $command, string $kid): array
    {
        $command = trim($command);
        if ($command === '') {
            throw new \RuntimeException('装配外部签名命令为空');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $kid) !== 1) {
            throw new \RuntimeException('装配签名 key id 格式非法');
        }
        unset($payload['signature']);

        $payloadFile = tempnam(sys_get_temp_dir(), 'sand-assembly-sign-');
        if (!is_string($payloadFile)) {
            throw new \RuntimeException('无法创建装配待签载荷临时文件');
        }
        try {
            if (file_put_contents($payloadFile, AssemblySignature::canonicalJson($payload), LOCK_EX) === false) {
                throw new \RuntimeException('无法写入装配待签载荷');
            }
            @chmod($payloadFile, 0o600);
            $stdout = self::runSigner([$command, $payloadFile, $kid]);
        } finally {
            @unlink($payloadFile);
        }

        $decoded = json_decode($stdout, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('装配外部签名接口未返回 JSON 签名信封');
        }
        $keys = array_keys($decoded);
        sort($keys);
        if ($keys !== ['alg', 'kid', 'sig']) {
            throw new \RuntimeException('装配外部签名信封字段必须严格为 alg/kid/sig');
        }
        $alg = $decoded['alg'] ?? null;
        $observedKid = $decoded['kid'] ?? null;
        $sig = $decoded['sig'] ?? null;
        if ($alg !== 'Ed25519' || $observedKid !== $kid || !is_string($sig)) {
            throw new \RuntimeException('装配外部签名信封内容与请求不符');
        }
        $rawSignature = base64_decode($sig, true);
        if (!is_string($rawSignature) || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new \RuntimeException('装配外部签名长度非法');
        }

        return ['alg' => 'Ed25519', 'kid' => $kid, 'sig' => base64_encode($rawSignature)];
    }

    /**
     * @param list<string> $argv
     */
    private static function runSigner(array $argv): string
    {
        $process = proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('装配外部签名命令拉起失败');
        }
        /** @var array<int, resource> $pipes */
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $timedOut = false;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                usleep(200000);
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                break;
            }
            usleep(50000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($timedOut) {
            throw new \RuntimeException('装配外部签名命令超时');
        }
        if ($exitCode !== 0) {
            // stderr 由部署方签名程序控制，可能含密钥材料路径或敏感细节，不回显。
            throw new \RuntimeException('装配外部签名命令执行失败');
        }
        if ($stderr !== '') {
            throw new \RuntimeException('装配外部签名接口不得向 stderr 输出');
        }

        return trim($stdout);
    }
}
