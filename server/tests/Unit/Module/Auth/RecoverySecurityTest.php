<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Auth;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Auth\DatabaseSessionAuthenticator;
use Sandadmin\Module\Auth\EmailResetDelivery;
use Sandadmin\Module\Auth\PasswordRecoveryService;
use Sandadmin\Module\Auth\RecoveryDeliveryWorker;
use Sandadmin\Module\Auth\RecoveryQueueCipher;
use Sandadmin\Module\Org\PasswordPolicyService;

/** 安全回归：敏感值不落日志，认证/策略服务不留跨请求静态状态。 */
final class RecoverySecurityTest extends TestCase
{
    public function testSensitiveValuesNeverReachLogCalls(): void
    {
        $root = dirname(__DIR__, 4);
        $files = array_merge(
            glob($root . '/src/Module/Auth/*.php') ?: [],
            [$root . '/src/Http/AuthRecoveryController.php', $root . '/src/Infra/Auth/DatabaseSessionAuthenticator.php'],
        );
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            foreach (preg_split('/\r?\n/', $source) ?: [] as $line) {
                if (!str_contains($line, 'error_log') && !str_contains($line, 'Log::')) {
                    continue;
                }
                self::assertDoesNotMatchRegularExpression(
                    '/token|password|plainText|newPassword|smtp|secret|proof|smsCode/i',
                    $line,
                    $file . ' 的日志行不得带敏感值变量',
                );
            }
        }
    }

    public function testSensitiveBodiesBypassVendorPostCache(): void
    {
        $root = dirname(__DIR__, 4);
        foreach ([
            '/src/Http/AuthRecoveryController.php',
            '/src/Http/MeController.php',
            '/src/Http/OrgController.php',
            '/src/Http/Middleware/RateLimitMiddleware.php',
        ] as $path) {
            $source = file_get_contents($root . $path);
            self::assertIsString($source);
            self::assertDoesNotMatchRegularExpression(
                '/\$request->post\s*\(/',
                $source,
                $path . ' 不得用 Workerman post() 缓存含口令或令牌的正文',
            );
        }
    }

    public function testServicesHaveNoMutableStaticState(): void
    {
        foreach ([PasswordRecoveryService::class, PasswordPolicyService::class, DatabaseSessionAuthenticator::class, RecoveryDeliveryWorker::class, RecoveryQueueCipher::class] as $class) {
            $reflection = new \ReflectionClass($class);
            self::assertSame([], $reflection->getProperties(\ReflectionProperty::IS_STATIC), $class . ' 不得用静态属性保存请求状态');
        }
    }

    public function testNetworkDeliveryLeavesHttpWorkerLoop(): void
    {
        $root = dirname(__DIR__, 4);
        $service = file_get_contents($root . '/src/Module/Auth/PasswordRecoveryService.php');
        $worker = file_get_contents($root . '/src/Module/Auth/RecoveryDeliveryWorker.php');
        self::assertIsString($service);
        self::assertIsString($worker);
        self::assertStringNotContainsString('Timer::add', $service);
        self::assertStringNotContainsString('Client::enqueue', $service);
        self::assertStringContainsString('sand_system_recovery_outbox', $service);
        self::assertStringContainsString('payload_envelope', $service);
        self::assertStringContainsString('queueProofRequest', $service);
        $requestStart = strpos($service, 'private function requestProof');
        $requestEnd = strpos($service, 'private function queueProofRequest');
        self::assertIsInt($requestStart);
        self::assertIsInt($requestEnd);
        self::assertStringNotContainsString('findUser($account);', substr($service, $requestStart, $requestEnd - $requestStart));
        self::assertStringContainsString('sand_system_recovery_outbox', $worker);
        self::assertStringContainsString('ticket_id IS NULL', $worker);
        self::assertStringContainsString('Timer::add', $worker);
        self::assertStringContainsString('recoverStaleSending', $worker);
        self::assertStringNotContainsString('Client::watch', $worker);
        $process = file_get_contents($root . '/config/process.php');
        self::assertIsString($process);
        self::assertStringContainsString('RecoveryDeliveryWorker::class', $process);
        $channel = file_get_contents($root . '/config/plugin/webman/channel/process.php');
        self::assertIsString($channel);
        self::assertStringContainsString('frame://127.0.0.1:', $channel);
        self::assertStringNotContainsString('frame://0.0.0.0:', $channel);
    }

    public function testDeliveryRequiresSafeConfiguredOrigin(): void
    {
        $config = [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => '',
            'password' => '',
            'from_address' => 'noreply@example.com',
            'from_name' => 'SandAdmin',
        ];

        self::assertFalse((new EmailResetDelivery($config, 'http://admin.example.com'))->available());
        self::assertTrue((new EmailResetDelivery($config, 'https://admin.example.com'))->available());
        self::assertFalse((new EmailResetDelivery($config, ''))->available());
    }

    public function testUnknownSmtpEncryptionFailsClosed(): void
    {
        $config = [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'plain',
            'username' => '',
            'password' => '',
            'from_address' => 'noreply@example.com',
            'from_name' => 'SandAdmin',
        ];
        $delivery = new EmailResetDelivery($config, 'https://admin.example.com');

        self::assertFalse($delivery->available());
        $this->expectException(\Sandadmin\Module\Auth\PasswordResetDeliveryException::class);
        $delivery->sendResetProof('user@example.com', str_repeat('a', 64));
    }
}
