<?php

declare(strict_types=1);

namespace PlcAcceptance;

/**
 * N00 冻结契约的内存参照实现。它不是被测系统，只用于自检：
 * 让九个黑盒场景在没有真实服务时也能完整跑一遍断言逻辑。
 */
final class OracleWorld implements WorldInterface
{
    /** @var array<string, array{state:?string,version:?string,recovery_required:bool}> */
    private array $plugins = [];

    /** @var array<string, array<string, string>> */
    private array $tables = [];

    /** @var array<string, int> */
    private array $ownership = [];

    /** @var array<string, int> */
    private array $migrationCounts = [];

    /** @var array<string, array{hash:string,response:array<string,mixed>}> */
    private array $idempotency = [];

    /** @var array<string, array<string, mixed>> */
    private array $requests = [];

    private int $nextRequest = 1;

    private int $stateVersion = 0;

    private bool $artifactMissing = false;

    private bool $assemblyTampered = false;

    private bool $leaseLossArmed = false;

    public function __construct(
        private readonly string $driverName,
        private readonly FixtureBuilder $fixtures,
    ) {
        $this->resetFixtures();
    }

    public function driver(): string
    {
        return $this->driverName;
    }

    public function dialect(): string
    {
        return str_starts_with($this->driverName, 'pgsql') ? 'pgsql' : 'mysql';
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return ['core_write', 'core_cli', 'db_probe', 'runtime_probe', 'filesystem_probe', 'fault_injection', 'offline_purge', 'reset'];
    }

    public function resetFixtures(): void
    {
        $this->plugins = [];
        $this->tables = [];
        $this->ownership = [];
        $this->migrationCounts = [];
        $this->idempotency = [];
        $this->requests = [];
        $this->artifactMissing = false;
        $this->assemblyTampered = false;
        $this->leaseLossArmed = false;
        foreach (['main', 'base', 'dependent'] as $key) {
            $app = $this->fixtures->app($key);
            $this->plugins[$app] = ['state' => null, 'version' => null, 'recovery_required' => false];
        }
    }

    public function submit(string $action, string $app, ?string $version, string $channel, string $idempotencyKey, array $body = []): array
    {
        $hash = hash('sha256', json_encode([$action, $app, $version, $body], JSON_UNESCAPED_SLASHES) ?: '');
        if (isset($this->idempotency[$idempotencyKey])) {
            $seen = $this->idempotency[$idempotencyKey];
            if ($seen['hash'] !== $hash) {
                return $this->rejection(409, 'IDEMPOTENCY_KEY_REUSED', $channel, $action, $app, $version, $hash);
            }
            $response = $seen['response'];
            $response['replayed'] = true;

            return $response;
        }

        $response = match ($action) {
            'install' => $this->install($app, $version, $channel, $hash),
            'enable' => $this->enable($app, $channel, $hash),
            'disable' => $this->disable($app, $channel, $hash),
            'upgrade' => $this->upgrade($app, $version, $channel, $hash),
            'uninstall' => $this->uninstall($app, $channel, $hash, ($body['purge_data'] ?? false) === true),
            'recover' => $this->recover($app, $channel, $hash),
            default => $this->rejection(422, 'VALIDATION_FAILED', $channel, $action, $app, $version, $hash),
        };
        if (($response['accepted'] ?? false) === true) {
            $this->idempotency[$idempotencyKey] = ['hash' => $hash, 'response' => $response];
        }

        return $response;
    }

    public function submitConcurrent(array $first, array $second): array
    {
        $one = $this->submit($first['action'], $first['app'], $first['version'], $first['channel'], $first['idempotency_key'], $first['body']);
        $two = $this->rejection(409, 'PLUGIN_BUSY', $second['channel'], $second['action'], $second['app'], $second['version'], hash('sha256', json_encode($second) ?: ''));

        return [$one, $two];
    }

    public function request(string $requestId, string $channel = 'web'): array
    {
        if (!isset($this->requests[$requestId])) {
            return ['code' => 'LIFECYCLE_REQUEST_NOT_FOUND', 'status' => 404];
        }

        return $this->requests[$requestId];
    }

    public function pluginState(string $app): array
    {
        $item = $this->plugins[$app] ?? ['state' => null, 'version' => null, 'recovery_required' => false];

        return [
            'app' => $app,
            'state' => $item['state'],
            'version' => $item['version'],
            'state_version' => $this->stateVersion,
            'derived_state' => $this->artifactMissing ? 'files_missing' : ($item['recovery_required'] ? 'recovery_required' : 'ready'),
            'recovery_required' => $item['recovery_required'],
        ];
    }

    public function runtime(): array
    {
        $plugins = [];
        foreach ($this->plugins as $app => $item) {
            if ($item['state'] !== 'enabled') {
                continue;
            }
            $plugins[] = [
                'app' => $app,
                'version' => $item['version'],
                'state' => 'enabled',
                'derived_state' => 'ready',
                'state_version' => $this->stateVersion,
                'route_prefix' => '/api/admin/v1/plugin/' . $app . '/',
                'frontend_route_prefix' => '/plugin/' . $app . '/',
                'frontend_entry' => 'plugin-web/' . $app,
                'menu_keys' => [],
                'extension_slots' => [],
                'active_release_id' => 'oracle-release',
            ];
        }

        return [
            'assembly_release_id' => 'oracle-release',
            'assembly_sha256' => hash('sha256', 'oracle'),
            'state_version' => $this->stateVersion,
            'authz_version' => 1,
            'generated_time' => gmdate('c'),
            'plugins' => $plugins,
        ];
    }

    public function migrationCount(string $app): int
    {
        return $this->migrationCounts[$app] ?? 0;
    }

    public function ownershipCount(string $tablePrefix): int
    {
        return $this->ownership[$tablePrefix] ?? 0;
    }

    public function tableExists(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    public function rowCount(string $table): int
    {
        return isset($this->tables[$table]) ? count($this->tables[$table]) : 0;
    }

    public function insertBusinessRow(string $table, string $payload): string
    {
        if (!isset($this->tables[$table])) {
            throw new \RuntimeException('业务表不存在：' . $table);
        }
        $id = 'row-' . (count($this->tables[$table]) + 1);
        $this->tables[$table][$id] = $payload;

        return $id;
    }

    public function businessValues(string $table): array
    {
        return isset($this->tables[$table]) ? array_values($this->tables[$table]) : [];
    }

    public function hostTableCount(): int
    {
        return 42;
    }

    public function removePluginArtifact(string $app): void
    {
        $this->artifactMissing = true;
    }

    public function restoreArtifacts(): void
    {
        $this->artifactMissing = false;
    }

    public function tamperAssembly(): void
    {
        $this->assemblyTampered = true;
    }

    public function restoreAssembly(): void
    {
        $this->assemblyTampered = false;
    }

    public function forceLeaseLoss(): void
    {
        $this->leaseLossArmed = true;
    }

    public function purgeOffline(string $app, bool $approved, bool $recoveryPoint): array
    {
        if (!$approved || !$recoveryPoint) {
            return ['affected_objects' => 0, 'host_tables_intact' => true, 'error_code' => 'PLUGIN_PURGE_PRECONDITION_FAILED'];
        }
        $affected = 0;
        foreach (array_keys($this->tables) as $table) {
            if (str_starts_with($table, $this->prefixForApp($app))) {
                unset($this->tables[$table]);
                $affected++;
            }
        }
        unset($this->ownership[$this->prefixForApp($app)]);
        $this->migrationCounts[$app] = 0;

        return ['affected_objects' => $affected, 'host_tables_intact' => true, 'error_code' => null];
    }

    /** @return array<string, mixed> */
    private function install(string $app, ?string $version, string $channel, string $hash): array
    {
        if ($version === null) {
            return $this->rejection(422, 'VALIDATION_FAILED', $channel, 'install', $app, $version, $hash);
        }
        $state = $this->plugins[$app]['state'];
        if ($state !== null && $state !== 'uninstalled') {
            return $this->rejection(409, 'PLUGIN_ALREADY_INSTALLED', $channel, 'install', $app, $version, $hash);
        }
        if (!$this->dependenciesInstalled($app)) {
            return $this->rejection(409, 'PLUGIN_DEPENDENCY_MISSING', $channel, 'install', $app, $version, $hash);
        }
        $this->plugins[$app]['state'] = 'disabled';
        $this->plugins[$app]['version'] = $version;
        $this->plugins[$app]['recovery_required'] = false;
        $this->applyObjects($app, $version, false);
        $this->stateVersion++;

        return $this->accepted('install', $app, $version, $channel, $hash, 'succeeded');
    }

    /** @return array<string, mixed> */
    private function enable(string $app, string $channel, string $hash): array
    {
        if (($this->plugins[$app]['state'] ?? null) === 'enabled') {
            return $this->rejection(409, 'PLUGIN_ALREADY_ENABLED', $channel, 'enable', $app, null, $hash);
        }
        if (($this->plugins[$app]['state'] ?? null) !== 'disabled') {
            return $this->rejection(409, 'PLUGIN_STATE_TRANSITION_INVALID', $channel, 'enable', $app, null, $hash);
        }
        if ($this->artifactMissing) {
            return $this->rejection(503, 'PLUGIN_FILES_MISSING', $channel, 'enable', $app, null, $hash);
        }
        if ($this->assemblyTampered) {
            return $this->rejection(503, 'ASSEMBLY_INTEGRITY_FAILED', $channel, 'enable', $app, null, $hash);
        }
        if (!$this->dependenciesEnabled($app)) {
            return $this->rejection(409, 'PLUGIN_DEPENDENCY_MISSING', $channel, 'enable', $app, null, $hash);
        }
        $this->plugins[$app]['state'] = 'enabled';
        $this->stateVersion++;

        return $this->accepted('enable', $app, null, $channel, $hash, 'succeeded');
    }

    /** @return array<string, mixed> */
    private function disable(string $app, string $channel, string $hash): array
    {
        if (($this->plugins[$app]['state'] ?? null) === 'disabled') {
            return $this->rejection(409, 'PLUGIN_ALREADY_DISABLED', $channel, 'disable', $app, null, $hash);
        }
        if (($this->plugins[$app]['state'] ?? null) !== 'enabled') {
            return $this->rejection(409, 'PLUGIN_STATE_TRANSITION_INVALID', $channel, 'disable', $app, null, $hash);
        }
        if ($this->hasEnabledReverseDependency($app)) {
            return $this->rejection(409, 'PLUGIN_DEPENDENCY_BLOCKED', $channel, 'disable', $app, null, $hash);
        }
        $this->plugins[$app]['state'] = 'disabled';
        $this->stateVersion++;

        return $this->accepted('disable', $app, null, $channel, $hash, 'succeeded');
    }

    /** @return array<string, mixed> */
    private function upgrade(string $app, ?string $version, string $channel, string $hash): array
    {
        $before = $this->plugins[$app]['state'] ?? null;
        if (!in_array($before, ['enabled', 'disabled'], true) || $version === null) {
            return $this->rejection(409, 'PLUGIN_STATE_TRANSITION_INVALID', $channel, 'upgrade', $app, $version, $hash);
        }
        if ($this->leaseLossArmed) {
            $this->leaseLossArmed = false;
            $this->plugins[$app]['state'] = 'broken';
            $this->plugins[$app]['recovery_required'] = true;
            $accepted = $this->accepted('upgrade', $app, $version, $channel, $hash, 'failed');
            $accepted['request']['last_error_code'] = 'LIFECYCLE_LEASE_LOST';
            $accepted['request']['recovery_required'] = true;
            $this->requests[$accepted['request_id']] = $accepted['request'];

            return $accepted;
        }
        if ($version === '1.2.0') {
            if ($this->dialect() === 'mysql') {
                $residue = $this->fixtures->tablePrefix('main') . 'failure_residue';
                $this->tables[$residue] ??= [];
                $this->ownership[$this->fixtures->tablePrefix('main')] = ($this->ownership[$this->fixtures->tablePrefix('main')] ?? 0) + 1;
                $this->plugins[$app]['state'] = 'broken';
                $this->plugins[$app]['recovery_required'] = true;
                $accepted = $this->accepted('upgrade', $app, $version, $channel, $hash, 'failed');
                $accepted['request']['last_error_code'] = 'WRITE_OUTCOME_UNKNOWN';
                $accepted['request']['recovery_required'] = true;
                $this->requests[$accepted['request_id']] = $accepted['request'];

                return $accepted;
            }
            $accepted = $this->accepted('upgrade', $app, $version, $channel, $hash, 'failed');
            $accepted['request']['last_error_code'] = 'WRITE_OUTCOME_UNKNOWN';
            $this->requests[$accepted['request_id']] = $accepted['request'];

            return $accepted;
        }
        $this->plugins[$app]['version'] = $version;
        $this->plugins[$app]['state'] = $before;
        $this->applyObjects($app, $version, true);
        $this->stateVersion++;

        return $this->accepted('upgrade', $app, $version, $channel, $hash, 'succeeded');
    }

    /** @return array<string, mixed> */
    private function uninstall(string $app, string $channel, string $hash, bool $purgeRequested): array
    {
        if ($purgeRequested) {
            return $this->rejection(422, 'PLUGIN_PURGE_FORBIDDEN', $channel, 'uninstall', $app, null, $hash);
        }
        if ($this->hasEnabledReverseDependency($app)) {
            return $this->rejection(409, 'PLUGIN_DEPENDENCY_BLOCKED', $channel, 'uninstall', $app, null, $hash);
        }
        if (($this->plugins[$app]['state'] ?? null) !== 'disabled') {
            return $this->rejection(409, 'PLUGIN_STATE_TRANSITION_INVALID', $channel, 'uninstall', $app, null, $hash);
        }
        $this->plugins[$app]['state'] = 'uninstalled';
        $this->stateVersion++;

        return $this->accepted('uninstall', $app, null, $channel, $hash, 'succeeded');
    }

    /** @return array<string, mixed> */
    private function recover(string $app, string $channel, string $hash): array
    {
        if (($this->plugins[$app]['state'] ?? null) !== 'broken') {
            return $this->rejection(409, 'PLUGIN_STATE_TRANSITION_INVALID', $channel, 'recover', $app, null, $hash);
        }
        $this->plugins[$app]['state'] = 'disabled';
        $this->plugins[$app]['recovery_required'] = false;
        $this->stateVersion++;

        return $this->accepted('recover', $app, null, $channel, $hash, 'succeeded');
    }

    private function dependenciesInstalled(string $app): bool
    {
        foreach ($this->requiresForApp($app) as $required => $_constraint) {
            $state = $this->plugins[$required]['state'] ?? null;
            if (!in_array($state, ['disabled', 'enabled'], true)) {
                return false;
            }
        }

        return true;
    }

    private function dependenciesEnabled(string $app): bool
    {
        foreach ($this->requiresForApp($app) as $required => $_constraint) {
            if (($this->plugins[$required]['state'] ?? null) !== 'enabled') {
                return false;
            }
        }

        return true;
    }

    private function hasEnabledReverseDependency(string $app): bool
    {
        foreach ($this->plugins as $candidate => $item) {
            if ($candidate === $app || $item['state'] !== 'enabled') {
                continue;
            }
            if (array_key_exists($app, $this->requiresForApp($candidate))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function requiresForApp(string $app): array
    {
        foreach (['main', 'base', 'dependent'] as $key) {
            if ($this->fixtures->app($key) === $app) {
                return $this->fixtures->requires($key);
            }
        }

        return [];
    }

    private function prefixForApp(string $app): string
    {
        foreach (['main', 'base', 'dependent'] as $key) {
            if ($this->fixtures->app($key) === $app) {
                return $this->fixtures->tablePrefix($key);
            }
        }

        return $app . '_';
    }

    private function applyObjects(string $app, string $version, bool $upgrade): void
    {
        $key = $this->keyForApp($app);
        $prefix = $this->fixtures->tablePrefix($key);
        $created = 0;
        $business = $this->fixtures->businessTable($key);
        if (!isset($this->tables[$business])) {
            $this->tables[$business] = [];
            $created++;
        }
        if ($version === '1.1.0' || $version === '1.2.0') {
            $marker = $this->fixtures->markerTable($key);
            if (!isset($this->tables[$marker])) {
                $this->tables[$marker] = [];
                $created++;
            }
        }
        $targetCount = $version === '1.0.0' ? 1 : 2;
        $this->migrationCounts[$app] = max($this->migrationCounts[$app] ?? 0, $targetCount);
        $this->ownership[$prefix] = max($this->ownership[$prefix] ?? 0, $created === 0 ? ($this->ownership[$prefix] ?? 0) : ($this->ownership[$prefix] ?? 0) + $created);
    }

    private function keyForApp(string $app): string
    {
        foreach (['main', 'base', 'dependent'] as $key) {
            if ($this->fixtures->app($key) === $app) {
                return $key;
            }
        }

        return 'main';
    }

    /** @return array<string, mixed> */
    private function accepted(string $action, string $app, ?string $version, string $channel, string $hash, string $terminal): array
    {
        $id = 'oracle-' . str_pad((string) $this->nextRequest++, 6, '0', STR_PAD_LEFT);
        $now = gmdate('c');
        $request = [
            'request_id' => $id,
            'request_hash' => $hash,
            'plugin_code' => $app,
            'target_version' => $version,
            'kind' => $action,
            'status' => $terminal,
            'stage_key' => $terminal === 'succeeded' ? 'done' : 'failed',
            'actor_type' => $channel === 'cli' ? 'cli' : 'user',
            'actor_ref' => $channel === 'cli' ? 'oracle-cli' : 'oracle-web-user',
            'fence_token' => $this->nextRequest,
            'attempt_no' => 1,
            'release_id' => 'oracle-release',
            'previous_release_id' => null,
            'migration_batch_id' => null,
            'recovery_ref' => null,
            'approval_id' => null,
            'recovery_required' => false,
            'last_error_code' => null,
            'create_time' => $now,
            'update_time' => $now,
        ];
        $this->requests[$id] = $request;

        return [
            'accepted' => true,
            'status' => 200,
            'code' => 'OK',
            'request_id' => $id,
            'request_hash' => $hash,
            'request' => $request,
            'channel' => $channel,
        ];
    }

    /** @return array<string, mixed> */
    private function rejection(int $status, string $code, string $channel, string $action, string $app, ?string $version, string $hash): array
    {
        return [
            'accepted' => false,
            'status' => $status,
            'code' => $code,
            'request_id' => null,
            'request_hash' => $hash,
            'channel' => $channel,
            'action' => $action,
            'plugin_code' => $app,
            'target_version' => $version,
        ];
    }
}
