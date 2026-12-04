<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\SensitiveString;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Log\LogRedactor;

final class LogRedactorTest extends TestCase
{
    public function testConfiguredLogChannelsInstallRedactor(): void
    {
        $config = require dirname(__DIR__, 4) . '/config/log.php';
        if (!is_array($config)) {
            self::fail('日志配置不是数组');
        }

        foreach (['default', 'security'] as $channel) {
            $channelConfig = $config[$channel] ?? null;
            if (!is_array($channelConfig)) {
                self::fail('日志通道配置不是数组');
            }
            $processors = $channelConfig['processors'] ?? [];
            if (!is_array($processors)) {
                self::fail('日志处理器配置不是数组');
            }
            $classes = [];
            foreach ($processors as $processor) {
                if (!is_array($processor)) {
                    continue;
                }
                $class = $processor['class'] ?? '';
                $classes[] = is_string($class) ? $class : '';
            }
            self::assertContains(LogRedactor::class, $classes);
        }
    }

    public function testWrittenLogDoesNotContainPlaintextFromMessageContextOrException(): void
    {
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            self::fail('无法打开内存日志流');
        }
        $handler = new StreamHandler($stream, Logger::INFO);
        $handler->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', true));
        $logger = new Logger('redaction-test', [$handler], [new LogRedactor()]);
        $secret = 'super-secret-token-9182';
        $sensitive = SensitiveString::protect($secret, self::cipher());

        $logger->info('auth token=' . $secret, [
            'sensitive' => $sensitive,
            'password' => 'password-plain-9182',
            'access_token' => $secret,
            'phone' => '13812345678',
            'id_card' => '11010119900307777X',
            'exception' => new \RuntimeException('token=' . $secret),
        ]);

        rewind($stream);
        $output = stream_get_contents($stream);
        fclose($stream);
        self::assertIsString($output);
        self::assertStringNotContainsString($secret, $output);
        self::assertStringNotContainsString('password-plain-9182', $output);
        self::assertStringNotContainsString('13812345678', $output);
        self::assertStringNotContainsString('11010119900307777X', $output);
        self::assertStringContainsString('[REDACTED]', $output);
        self::assertStringContainsString('138****5678', $output);
        self::assertStringContainsString('1101**********777X', $output);
    }

    public function testMonologEntryRedactsExtraAndNestedContext(): void
    {
        $record = (new LogRedactor())([
            'message' => 'token=message-secret-22',
            'context' => ['nested' => ['client_secret' => 'context-secret-22']],
            'extra' => ['refresh_token' => 'extra-secret-22'],
        ]);

        self::assertSame('token=[REDACTED]', $record['message']);
        $context = $record['context'];
        self::assertIsArray($context);
        $nested = $context['nested'];
        self::assertIsArray($nested);
        self::assertSame('[REDACTED]', $nested['client_secret']);
        $extra = $record['extra'];
        self::assertIsArray($extra);
        self::assertSame('[REDACTED]', $extra['refresh_token']);
    }

    private static function cipher(): Crypto
    {
        $entry = 'v1=' . base64_encode(str_repeat('k', 32));

        return new Crypto(EnvKeyProvider::fromSpec($entry, ''));
    }
}
