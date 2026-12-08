<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Domain\Audit\AuditEventFactory;
use Sandadmin\Domain\Audit\AuditEventKind;
use Sandadmin\Domain\Audit\AuditRecorder;
use Sandadmin\Domain\Audit\AuditRedactionPipeline;
use Sandadmin\Domain\Audit\SensitiveKeyRedactor;
use Sandadmin\Tests\Support\AuditFixture;
use Sandadmin\Tests\Support\FixedAuditClock;
use Sandadmin\Tests\Support\FixedAuditIds;
use Sandadmin\Tests\Support\RecordingAuditSink;

final class AuditRecorderTest extends TestCase
{
    public function testRecordRedactsSecretsBeforeEnqueueAndFlush(): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 1);
        $privateKey = "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----";
        $draft = AuditFixture::draft(AuditEventKind::ConfigurationChange, [
            'password' => ['before' => 'old-secret', 'after' => 'new-secret'],
            'private_key' => ['before' => $privateKey, 'after' => null],
            'nested' => ['before' => ['totp_secret' => 'TOTPABC123'], 'after' => ['totp_secret' => 'TOTPXYZ789']],
        ]);

        $event = $recorder->record($draft);

        self::assertCount(1, $sink->batches);
        $stored = $sink->batches[0][0];
        self::assertSame($event, $stored);
        $password = $stored->changes['password'] ?? null;
        self::assertIsArray($password);
        self::assertSame(SensitiveKeyRedactor::PLACEHOLDER, $password['before'] ?? null);
        $private = $stored->changes['private_key'] ?? null;
        self::assertIsArray($private);
        self::assertSame(SensitiveKeyRedactor::PLACEHOLDER, $private['before'] ?? null);
        $nested = $stored->changes['nested'] ?? null;
        self::assertIsArray($nested);
        $nestedBefore = $nested['before'] ?? null;
        self::assertIsArray($nestedBefore);
        self::assertSame(SensitiveKeyRedactor::PLACEHOLDER, $nestedBefore['totp_secret'] ?? null);
        unset($privateKey);
    }

    public function testFreeformSecretValuesAndCookieTextAreRedacted(): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 1);
        $draft = AuditFixture::draft(AuditEventKind::SensitiveExport, [
            'note' => [
                'before' => "token=abc123456 password=hello world\nCookie: a=1; sessionid=xyz\nsecond",
                'after' => 'Bearer abcdefgh12345678',
            ],
            'pem_text' => [
                'before' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----",
                'after' => null,
            ],
        ]);

        $event = $recorder->record($draft);
        $json = json_encode($event->changes, JSON_UNESCAPED_UNICODE);
        self::assertIsString($json);
        self::assertStringNotContainsString('abc123456', $json);
        self::assertStringNotContainsString('sessionid=xyz', $json);
        self::assertStringNotContainsString('hello world', $json);
        self::assertStringNotContainsString('world', $json);
        self::assertStringNotContainsString('a=1', $json);
        self::assertStringNotContainsString('abcdefgh12345678', $json);
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', $json);
        self::assertStringNotContainsString("\n", $json);
    }

    public function testMultilineCredentialHeaderRedactionIsIdempotent(): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 1);
        $draft = AuditFixture::draft(AuditEventKind::SensitiveExport, [
            'note_one' => ['before' => "Cookie: a=1; sessionid=xyz\nsecond", 'after' => null],
            'note_two' => ['before' => "Authorization: Bearer abcdefgh12345678\nsecond", 'after' => null],
        ]);

        $event = $recorder->record($draft);

        $cookie = $event->changes['note_one'] ?? null;
        self::assertIsArray($cookie);
        self::assertSame('Cookie: [已脱敏]\\nsecond', $cookie['before'] ?? null);
        $authorization = $event->changes['note_two'] ?? null;
        self::assertIsArray($authorization);
        self::assertSame('Authorization: [已脱敏]\\nsecond', $authorization['before'] ?? null);
    }

    /** @return list<array{0: AuditEventKind}> */
    public static function kinds(): array
    {
        return array_map(static fn (AuditEventKind $kind): array => [$kind], AuditEventKind::cases());
    }

    #[DataProvider('kinds')]
    public function testUnifiedModelAcceptsEveryRequiredKind(AuditEventKind $kind): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 1);
        $changes = in_array($kind, [AuditEventKind::PermissionChange, AuditEventKind::ConfigurationChange], true)
            ? ['enabled' => ['before' => false, 'after' => true]]
            : [];

        $event = $recorder->record(AuditFixture::draft($kind, $changes));

        self::assertSame($kind, $event->kind);
        self::assertSame(1, $event->orgId);
        self::assertSame('trace-fixture-1', $event->traceId);
        self::assertSame('127.0.0.1', $event->ip);
        self::assertSame('security', $event->resource->id);
    }

    public function testRecordWritesSynchronouslyBelowBatchSize(): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 10);

        $recorder->record(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        self::assertSame(1, $sink->count());
        self::assertCount(1, $sink->batches);
    }

    public function testRecordAsyncBuffersBelowBatchSizeUntilFlush(): void
    {
        $sink = new RecordingAuditSink();
        $recorder = self::recorder($sink, 10);

        $recorder->recordAsync(AuditFixture::draft(AuditEventKind::HighRiskOperation));

        self::assertSame(0, $sink->count());
    }

    private static function recorder(RecordingAuditSink $sink, int $batchSize): AuditRecorder
    {
        $buffer = new AuditEventBuffer($sink, $batchSize, 10);
        $factory = new AuditEventFactory(AuditRedactionPipeline::strict(), new FixedAuditIds(), new FixedAuditClock());

        return new AuditRecorder($factory, $buffer, $sink);
    }
}
