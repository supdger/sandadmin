<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiConfirmationIssuer;
use Sandadmin\Domain\Ai\AiDigest;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiSchemaValidator;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolOutcome;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\FixedClock;
use Sandadmin\Tests\Support\Ai\MemoryConfirmationStore;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;

final class ToolSandboxTest extends TestCase
{
    public function testUnregisteredToolIsRejected(): void
    {
        [$sandbox, , , $audit] = $this->sandbox();

        $outcome = $sandbox->invoke($this->context(), 'missing', ['name' => 'x']);

        self::assertSame(AiToolOutcome::REJECTED, $outcome->state);
        self::assertSame('AI_TOOL_UNKNOWN', $outcome->errorCode);
        self::assertCount(1, $audit->events());
    }

    public function testActorOutsideOrgIsRejected(): void
    {
        [$sandbox, $probe, $handler] = $this->sandbox();
        $probe->grant(1, 9, 'ai:tool:run');

        $outcome = $sandbox->invoke(new AiToolContext(1, 9, 'req-tool'), 'lookup', ['name' => 'x']);

        self::assertSame('AI_ORG_FORBIDDEN', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testMissingPermissionIsRejected(): void
    {
        [$sandbox, $probe, $handler] = $this->sandbox();
        $probe->addMember(1, 7);

        $outcome = $sandbox->invoke($this->context(), 'lookup', ['name' => 'x']);

        self::assertSame('AI_TOOL_FORBIDDEN', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testSchemaViolationIsRejected(): void
    {
        [$sandbox, , $handler] = $this->sandbox(true);

        $outcome = $sandbox->invoke($this->context(), 'lookup', ['name' => 'x', 'extra' => true]);

        self::assertSame('AI_TOOL_SCHEMA', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testSchemaRejectsWrongTypeAndMissingRequired(): void
    {
        [$sandbox, , $handler] = $this->sandbox(true);

        $wrong = $sandbox->invoke($this->context(), 'lookup', ['name' => 1]);
        $missing = $sandbox->invoke($this->context(), 'lookup', []);

        self::assertSame('AI_TOOL_SCHEMA', $wrong->errorCode);
        self::assertSame('AI_TOOL_SCHEMA', $missing->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testSchemaAcceptsJsonIntegerAndNumericEnumEquivalence(): void
    {
        self::assertSame([], AiSchemaValidator::validate(['type' => 'integer'], 1.0));
        self::assertSame([], AiSchemaValidator::validate(['type' => 'integer', 'enum' => [1]], 1.0));
        self::assertNotSame([], AiSchemaValidator::validate(['type' => 'integer'], 1.5));
        self::assertNotSame([], AiSchemaValidator::validate(
            ['type' => 'integer', 'enum' => [9007199254740993]],
            9007199254740992,
        ));
    }

    public function testInvalidOutputFailsClosed(): void
    {
        $outputSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['count'],
            'properties' => ['count' => ['type' => 'integer']],
        ];
        [$sandbox, , $handler] = $this->sandbox(true, null, $outputSchema);

        $outcome = $sandbox->invoke($this->context(), 'lookup', ['name' => 'x']);

        self::assertSame('AI_TOOL_OUTPUT', $outcome->errorCode);
        self::assertSame(AiToolOutcome::FAILED, $outcome->state);
        self::assertCount(1, $handler->calls());
    }

    public function testValidCallRunsAndRedactsInputOutput(): void
    {
        [$sandbox, , $handler] = $this->sandbox(true);

        $outcome = $sandbox->invoke($this->context(), 'lookup', [
            'name' => '报表',
            'password' => 'plain-secret',
            'meta' => ['token' => 'abc'],
        ]);

        self::assertTrue($outcome->succeeded());
        self::assertSame('plain-secret', $handler->calls()[0]['password'] ?? null);
        self::assertSame(AiRedactor::PLACEHOLDER, $outcome->input['password'] ?? null);
        self::assertSame(AiRedactor::PLACEHOLDER, $outcome->output['password'] ?? null);
        $meta = $outcome->output['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertSame(AiRedactor::PLACEHOLDER, $meta['token'] ?? null);
    }

    public function testForgedAndExpiredTokensAreRejected(): void
    {
        [$sandbox, , $handler] = $this->sandbox(true);
        $arguments = ['name' => 'x'];

        $forged = $sandbox->invoke($this->context(), 'danger', $arguments, 'v1.forged.signature');
        self::assertSame('AI_CONFIRMATION_INVALID', $forged->errorCode);

        $clock = new FixedClock();
        $expiring = new AiConfirmationIssuer(str_repeat('s', 32), new MemoryConfirmationStore(), $clock);
        $token = $expiring->issue($this->context(), 'danger', $arguments);
        $clock->advance(301);

        self::assertFalse($expiring->consume($this->context(), 'danger', $arguments, $token));
        self::assertSame([], $handler->calls());
    }

    public function testOrgWhitelistIsEnforced(): void
    {
        [$sandbox, $probe, $handler] = $this->sandbox(true, [2]);
        $probe->addMember(1, 7);
        $probe->grant(1, 7, 'ai:tool:run');

        $outcome = $sandbox->invoke($this->context(), 'lookup', ['name' => 'x']);

        self::assertSame('AI_ORG_FORBIDDEN', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testHighRiskToolRequiresConfirmation(): void
    {
        [$sandbox, , $handler] = $this->sandbox(true);

        $outcome = $sandbox->invoke($this->context(), 'danger', ['name' => 'x']);

        self::assertSame('AI_CONFIRMATION_REQUIRED', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testHighRiskTokenRunsOnceAndBindsArguments(): void
    {
        [$sandbox, , $handler, , $issuer] = $this->sandbox(true);
        $arguments = ['name' => 'x'];
        $token = $issuer->issue($this->context(), 'danger', $arguments);

        $wrong = $sandbox->invoke($this->context(), 'danger', ['name' => 'other'], $token);
        self::assertSame('AI_CONFIRMATION_INVALID', $wrong->errorCode);

        $first = $sandbox->invoke($this->context(), 'danger', $arguments, $token);
        $second = $sandbox->invoke($this->context(), 'danger', $arguments, $token);

        self::assertTrue($first->succeeded());
        self::assertSame('AI_CONFIRMATION_INVALID', $second->errorCode);
        self::assertCount(1, $handler->calls());
    }

    public function testAuditEventsUseDigestsNotSecrets(): void
    {
        [$sandbox, , , $audit] = $this->sandbox(true);
        $sandbox->invoke($this->context(), 'lookup', ['name' => 'x', 'password' => 'plain-secret']);

        $event = $audit->events()[0];
        self::assertSame(64, strlen($event->inputDigest));
        self::assertSame(64, strlen($event->outputDigest));
        self::assertSame(AiDigest::ofArguments(['name' => 'x', 'password' => AiRedactor::PLACEHOLDER]), $event->inputDigest);
    }

    public function testRedactorMasksSecretKeysAndTokenText(): void
    {
        $redacted = (new AiRedactor())->redactArray([
            'plain' => 'hello',
            'apiKey' => 'secret',
            'nested' => ['authorization' => 'Bearer abcdefghi123456'],
            'text' => 'token sk_abcdefghijkl end',
            'openSecret' => 'sks_abcdefghijklmnop',
            'phone' => '13800138000',
            'email' => 'ops@example.com',
            'idCard' => '11010119900307777X',
        ]);

        self::assertSame('hello', $redacted['plain']);
        self::assertSame(AiRedactor::PLACEHOLDER, $redacted['apiKey']);
        $nested = $redacted['nested'] ?? null;
        self::assertIsArray($nested);
        self::assertSame(AiRedactor::PLACEHOLDER, $nested['authorization'] ?? null);
        self::assertSame('token ' . AiRedactor::PLACEHOLDER . ' end', $redacted['text']);
        self::assertSame(AiRedactor::PLACEHOLDER, $redacted['openSecret']);
        self::assertSame(AiRedactor::PLACEHOLDER, $redacted['phone']);
        self::assertSame(AiRedactor::PLACEHOLDER, $redacted['email']);
        self::assertSame(AiRedactor::PLACEHOLDER, $redacted['idCard']);
    }

    private function context(): AiToolContext
    {
        return new AiToolContext(1, 7, 'req-tool');
    }

    /**
     * @param list<int>|null $orgIds
     * @param array<string, mixed>|null $outputSchema
     *
     * @return array{AiToolSandbox, FakePermissionProbe, EchoToolHandler, MemoryToolAudit, AiConfirmationIssuer}
     */
    private function sandbox(bool $granted = false, ?array $orgIds = null, ?array $outputSchema = null): array
    {
        $probe = new FakePermissionProbe();
        if ($granted) {
            $probe->addMember(1, 7);
            $probe->grant(1, 7, 'ai:tool:run');
        }
        $handler = new EchoToolHandler();
        $registry = new AiToolRegistry();
        $registry->register(new AiToolSpec('lookup', '查询', AiToolTier::Read, 'ai:tool:run', $this->schema(), $outputSchema, $handler, $orgIds));
        $registry->register(new AiToolSpec('danger', '高危写入', AiToolTier::HighRisk, 'ai:tool:run', $this->schema(), null, $handler, $orgIds));
        $audit = new MemoryToolAudit();
        $issuer = new AiConfirmationIssuer(str_repeat('s', 32), new MemoryConfirmationStore(), new FixedClock());

        return [new AiToolSandbox($registry, $probe, new AiRedactor(), $issuer, $audit), $probe, $handler, $audit, $issuer];
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['name'],
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1],
                'password' => ['type' => 'string'],
                'meta' => [
                    'type' => 'object',
                    'properties' => [
                        'token' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }
}
