<?php

declare(strict_types=1);

namespace PlcAcceptance;

use RuntimeException;

final class CheckFailure extends RuntimeException
{
}

final class SkipScenario extends RuntimeException
{
}

final class Result
{
    /** @param list<string> $capabilities */
    public function __construct(
        public readonly string $scenario,
        public readonly string $title,
        public readonly string $status,
        public readonly int $durationMs,
        public readonly int $checks,
        public readonly string $message,
        public readonly array $capabilities = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'scenario' => $this->scenario,
            'title' => $this->title,
            'status' => $this->status,
            'duration_ms' => $this->durationMs,
            'checks' => $this->checks,
            'message' => $this->message,
            'capabilities' => $this->capabilities,
        ];
    }
}

interface WorldInterface
{
    public function driver(): string;

    public function dialect(): string;

    /** @return list<string> */
    public function capabilities(): array;

    public function resetFixtures(): void;

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function submit(string $action, string $app, ?string $version, string $channel, string $idempotencyKey, array $body = []): array;

    /**
     * @param array{action:string,app:string,version:?string,channel:string,idempotency_key:string,body:array<string,mixed>} $first
     * @param array{action:string,app:string,version:?string,channel:string,idempotency_key:string,body:array<string,mixed>} $second
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    public function submitConcurrent(array $first, array $second): array;

    /** @return array<string, mixed> */
    public function request(string $requestId, string $channel = 'web'): array;

    /** @return array<string, mixed> */
    public function pluginState(string $app): array;

    /** @return array<string, mixed> */
    public function runtime(): array;

    public function migrationCount(string $app): int;

    public function ownershipCount(string $tablePrefix): int;

    public function tableExists(string $table): bool;

    public function rowCount(string $table): int;

    public function insertBusinessRow(string $table, string $payload): string;

    /** @return list<string> */
    public function businessValues(string $table): array;

    public function hostTableCount(): int;

    public function removePluginArtifact(string $app): void;

    public function restoreArtifacts(): void;

    public function tamperAssembly(): void;

    public function restoreAssembly(): void;

    public function forceLeaseLoss(): void;

    /** @return array{affected_objects:int,host_tables_intact:bool,error_code:?string} */
    public function purgeOffline(string $app, bool $approved, bool $recoveryPoint): array;
}

final class ScenarioContext
{
    private int $checks = 0;

    public function __construct(
        public readonly WorldInterface $world,
        public readonly FixtureBuilder $fixtures,
    ) {
    }

    /** @param list<string> $required */
    public function requireCapabilities(array $required): void
    {
        $missing = array_values(array_diff($required, $this->world->capabilities()));
        if ($missing !== []) {
            throw new SkipScenario('缺少真实环境能力：' . implode(', ', $missing));
        }
    }

    public function check(bool $condition, string $message): void
    {
        $this->checks++;
        if (!$condition) {
            throw new CheckFailure($message);
        }
    }

    public function same(mixed $expected, mixed $actual, string $message): void
    {
        $this->checks++;
        if ($expected !== $actual) {
            throw new CheckFailure($message . '；期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true));
        }
    }

    public function contains(string $needle, array $haystack, string $message): void
    {
        $this->checks++;
        if (!in_array($needle, $haystack, true)) {
            throw new CheckFailure($message . '；缺少 ' . $needle);
        }
    }

    /** @return array<string, mixed> */
    public function accepted(array $response, string $message): array
    {
        $this->checks++;
        if (($response['accepted'] ?? false) !== true) {
            throw new CheckFailure($message . '；未受理，错误 ' . (string) ($response['code'] ?? 'unknown'));
        }

        return $response;
    }

    /** @return array<string, mixed> */
    public function rejected(array $response, string $code, string $message): array
    {
        $this->same($code, (string) ($response['code'] ?? ''), $message);
        $this->check(($response['accepted'] ?? true) === false, $message . '；请求不应被受理');

        return $response;
    }

    /** @param array<string, mixed> $request */
    public function terminalSuccess(array $request, string $message): void
    {
        $this->same('succeeded', (string) ($request['status'] ?? $request['state'] ?? ''), $message);
    }

    public function checks(): int
    {
        return $this->checks;
    }
}

interface ScenarioInterface
{
    public function id(): string;

    public function title(): string;

    /** @return list<string> */
    public function capabilities(): array;

    public function run(ScenarioContext $context): void;
}

final class Runner
{
    /** @param list<ScenarioInterface> $scenarios */
    public function __construct(private readonly array $scenarios)
    {
    }

    /**
     * @param list<string>|null $only
     *
     * @return list<Result>
     */
    public function run(WorldInterface $world, FixtureBuilder $fixtures, ?array $only = null): array
    {
        $results = [];
        foreach ($this->scenarios as $scenario) {
            if ($only !== null && !in_array($scenario->id(), $only, true)) {
                continue;
            }
            $started = hrtime(true);
            $context = new ScenarioContext($world, $fixtures);
            try {
                $context->requireCapabilities($scenario->capabilities());
                $scenario->run($context);
                $result = new Result($scenario->id(), $scenario->title(), 'PASS', self::elapsed($started), $context->checks(), 'ok', $world->capabilities());
            } catch (SkipScenario $skip) {
                $result = new Result($scenario->id(), $scenario->title(), 'SKIP', self::elapsed($started), $context->checks(), $skip->getMessage(), $world->capabilities());
            } catch (CheckFailure $failure) {
                $result = new Result($scenario->id(), $scenario->title(), 'FAIL', self::elapsed($started), $context->checks(), $failure->getMessage(), $world->capabilities());
            } catch (\Throwable $error) {
                $result = new Result($scenario->id(), $scenario->title(), 'FAIL', self::elapsed($started), $context->checks(), '测试自身异常：' . $error->getMessage(), $world->capabilities());
            } finally {
                try {
                    $world->restoreArtifacts();
                    $world->restoreAssembly();
                } catch (\Throwable) {
                    // 恢复失败会由后续探测如实暴露，不能覆盖原结果。
                }
            }
            $results[] = $result;
        }

        return $results;
    }

    private static function elapsed(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1000000);
    }
}
