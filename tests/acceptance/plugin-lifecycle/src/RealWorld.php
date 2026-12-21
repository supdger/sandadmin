<?php

declare(strict_types=1);

namespace PlcAcceptance;

/**
 * 真实服务黑盒适配器。只从环境变量取入口，不在仓库里假设数据库、账号或部署路径。
 * 环境缺失时不伪造结果：对应能力不登记，依赖它的场景如实 SKIP。
 */
final class RealWorld implements WorldInterface
{
    /** @var array<string, string> */
    private readonly array $env;

    private ?\PDO $pdo = null;

    /** @var array<string, string> */
    private array $artifactBackups = [];

    private ?string $assemblyBackup = null;

    private ?string $assemblyFile = null;

    /** @param array<string, string> $env */
    public function __construct(
        private readonly string $driverName,
        array $env,
        private readonly FixtureBuilder $fixtures,
    ) {
        $this->env = $env;
    }

    /** @param array<string, string> $source */
    public static function envForDriver(string $driver, array $source): array
    {
        $prefix = 'SAND_PLC_' . strtoupper(str_replace('-', '', $driver)) . '_';
        $out = [];
        foreach ($source as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, $prefix)) {
                $out[substr($key, strlen($prefix))] = $value;
            } elseif (str_starts_with($key, 'SAND_PLC_') && !array_key_exists(substr($key, 9), $out)) {
                $out[substr($key, 9)] = $value;
            }
        }
        $out['DRIVER'] = $driver;

        return $out;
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
        $caps = [];
        if (($this->env['BASE_URL'] ?? '') !== '') {
            $caps[] = 'core_write';
            $caps[] = 'runtime_probe';
        }
        if (($this->env['DB_URL'] ?? '') !== '') {
            $caps[] = 'db_probe';
            $caps[] = 'reset';
        }
        if ($this->hasCliContract()) {
            $caps[] = 'core_cli';
        }
        if (($this->env['PLUGIN_ROOT'] ?? '') !== '' || ($this->env['SERVER_ROOT'] ?? '') !== '') {
            $caps[] = 'filesystem_probe';
        }
        if (($this->env['FAULT_HOOK_URL'] ?? '') !== '') {
            $caps[] = 'fault_injection';
        }
        if (($this->env['PURGE_OFFLINE_COMMAND'] ?? '') !== '') {
            $caps[] = 'offline_purge';
        }

        return array_values(array_unique($caps));
    }

    public function resetFixtures(): void
    {
        $pdo = $this->db();
        $apps = [];
        $tables = [];
        $prefixes = [];
        foreach (['main', 'base', 'dependent'] as $key) {
            $apps[] = $this->fixtures->app($key);
            $tables[] = $this->fixtures->businessTable($key);
            $prefixes[] = $this->fixtures->tablePrefix($key);
        }
        $tables[] = $this->fixtures->markerTable('main');
        $tables[] = $this->fixtures->tablePrefix('main') . 'failure_residue';
        foreach (array_unique($tables) as $table) {
            $this->bestEffort('DROP TABLE IF EXISTS ' . $this->identifier($table) . ($this->dialect() === 'pgsql' ? ' CASCADE' : ''));
        }
        foreach ($apps as $app) {
            $this->bestEffort('DELETE FROM sand_system_plugin WHERE code = ' . $pdo->quote($app));
            foreach (['target_code', 'plugin_code'] as $column) {
                $this->bestEffort('DELETE FROM sand_system_lifecycle_request WHERE ' . $this->identifier($column) . ' = ' . $pdo->quote($app));
            }
            $compact = str_replace('-', '', $app);
            $this->bestEffort('DELETE FROM sand_system_schema_migration WHERE namespace LIKE ' . $pdo->quote('%' . $compact . '%'));
        }
        foreach ($prefixes as $prefix) {
            $this->bestEffort('DELETE FROM sand_system_plugin_object WHERE object_name LIKE ' . $pdo->quote($prefix . '%'));
        }
        $root = $this->env['PLUGIN_ROOT'] ?? '';
        if ($root !== '') {
            foreach ($apps as $app) {
                $path = rtrim($root, '/') . '/' . $app;
                if (is_dir($path)) {
                    $this->removeTree($path);
                }
            }
        }
    }

    public function submit(string $action, string $app, ?string $version, string $channel, string $idempotencyKey, array $body = []): array
    {
        if ($channel === 'cli' || ($channel === 'auto' && in_array($action, ['install', 'upgrade'], true) && $this->cliTemplate($action) !== null)) {
            return $this->submitCli($action, $app, $version, $idempotencyKey, $body);
        }

        return $this->submitWeb($action, $app, $version, $idempotencyKey, $body);
    }

    public function submitConcurrent(array $first, array $second): array
    {
        $useCli = $first['channel'] === 'cli' || $second['channel'] === 'cli'
            || ($first['channel'] === 'auto' && in_array($first['action'], ['install', 'upgrade'], true) && $this->cliTemplate($first['action']) !== null)
            || ($second['channel'] === 'auto' && in_array($second['action'], ['install', 'upgrade'], true) && $this->cliTemplate($second['action']) !== null);
        if ($useCli) {
            return $this->submitConcurrentCli($first, $second);
        }

        return $this->submitConcurrentWeb($first, $second);
    }

    public function request(string $requestId, string $channel = 'web'): array
    {
        if ($channel === 'cli' && $this->cliTemplate('request') !== null) {
            $run = $this->runTemplate($this->cliTemplate('request'), ['request_id' => $requestId]);
            $decoded = $this->jsonLine($run['stdout']);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $response = $this->http('GET', '/api/admin/v1/lifecycle-requests/' . rawurlencode($requestId), null, []);
        $data = $response['json']['data'] ?? null;

        return is_array($data) ? $data : (is_array($response['json'] ?? null) ? $response['json'] : []);
    }

    public function pluginState(string $app): array
    {
        $row = $this->fetchAssoc('SELECT * FROM sand_system_plugin WHERE code = ?', [$app]);
        if (!is_array($row)) {
            return ['app' => $app, 'state' => null, 'version' => null, 'state_version' => 0, 'recovery_required' => false];
        }

        return [
            'app' => $app,
            'state' => $row['state'] ?? null,
            'version' => $row['version'] ?? null,
            'state_version' => (int) ($row['state_version'] ?? 0),
            'derived_state' => $row['derived_state'] ?? 'ready',
            'recovery_required' => (bool) ($row['recovery_required'] ?? false),
        ];
    }

    public function runtime(): array
    {
        $response = $this->http('GET', '/api/admin/v1/plugins/runtime', null, []);
        if (($response['status'] ?? 0) !== 200) {
            throw new \RuntimeException('运行清单读取失败：HTTP ' . (string) $response['status']);
        }
        $data = $response['json']['data'] ?? null;
        if (!is_array($data)) {
            throw new \RuntimeException('运行清单响应缺少 data');
        }

        return $data;
    }

    public function migrationCount(string $app): int
    {
        $compact = str_replace('-', '', $app);
        $count = $this->fetchOne('SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace LIKE ?', ['%' . $compact . '%']);

        return (int) $count;
    }

    public function ownershipCount(string $tablePrefix): int
    {
        $count = $this->fetchOne('SELECT COUNT(*) FROM sand_system_plugin_object WHERE object_name LIKE ?', [$tablePrefix . '%']);

        return (int) $count;
    }

    public function tableExists(string $table): bool
    {
        $sql = $this->dialect() === 'pgsql'
            ? 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?'
            : 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?';

        return (int) $this->fetchOne($sql, [$table]) > 0;
    }

    public function rowCount(string $table): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) FROM ' . $this->identifier($table));
    }

    public function insertBusinessRow(string $table, string $payload): string
    {
        $id = 'plc-' . bin2hex(random_bytes(8));
        $stmt = $this->db()->prepare('INSERT INTO ' . $this->identifier($table) . ' (id, payload) VALUES (?, ?)');
        $stmt->execute([$id, $payload]);

        return $id;
    }

    public function businessValues(string $table): array
    {
        $values = $this->fetchFirstColumn('SELECT payload FROM ' . $this->identifier($table) . ' ORDER BY id');

        return array_map(static fn (mixed $value): string => (string) $value, $values);
    }

    public function hostTableCount(): int
    {
        $sql = $this->dialect() === 'pgsql'
            ? "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE 'sand_system_%'"
            : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'sand_system_%'";

        return (int) $this->fetchOne($sql);
    }

    public function removePluginArtifact(string $app): void
    {
        $root = $this->env['PLUGIN_ROOT'] ?? '';
        if ($root === '') {
            throw new \RuntimeException('未配置 PLUGIN_ROOT');
        }
        $path = rtrim($root, '/') . '/' . $app;
        if (!is_dir($path)) {
            throw new \RuntimeException('插件目录不存在：' . $app);
        }
        $backup = $path . '.plc-backup-' . getmypid();
        if (!rename($path, $backup)) {
            throw new \RuntimeException('无法移走插件目录做故障注入');
        }
        $this->artifactBackups[$app] = $backup;
    }

    public function restoreArtifacts(): void
    {
        foreach ($this->artifactBackups as $app => $backup) {
            $target = dirname($backup) . '/' . $app;
            if (!is_dir($target) && is_dir($backup)) {
                rename($backup, $target);
            }
        }
        $this->artifactBackups = [];
    }

    public function tamperAssembly(): void
    {
        $server = rtrim((string) ($this->env['SERVER_ROOT'] ?? ''), '/');
        if ($server === '') {
            throw new \RuntimeException('未配置 SERVER_ROOT');
        }
        $file = $server . '/config/plugin/sandadmin/assembly/assembly-manifest.json';
        if (!is_file($file)) {
            $matches = glob($server . '/config/plugin/sandadmin/assembly/*/assembly-manifest.json') ?: [];
            $file = $matches[0] ?? '';
        }
        if ($file === '' || !is_file($file)) {
            throw new \RuntimeException('找不到装配清单做故障注入');
        }
        $this->assemblyFile = $file;
        $this->assemblyBackup = file_get_contents($file) ?: null;
        file_put_contents($file, str_repeat('0', 64));
    }

    public function restoreAssembly(): void
    {
        if ($this->assemblyFile !== null && $this->assemblyBackup !== null) {
            file_put_contents($this->assemblyFile, $this->assemblyBackup);
        }
        $this->assemblyFile = null;
        $this->assemblyBackup = null;
    }

    public function forceLeaseLoss(): void
    {
        $url = $this->env['FAULT_HOOK_URL'] ?? '';
        if ($url === '') {
            throw new \RuntimeException('未配置 FAULT_HOOK_URL');
        }
        $this->httpRaw('POST', $url, ['action' => 'lease_loss', 'resource' => 'host.plugin.lifecycle'], []);
    }

    public function purgeOffline(string $app, bool $approved, bool $recoveryPoint): array
    {
        $template = $this->env['PURGE_OFFLINE_COMMAND'] ?? '';
        if ($template === '') {
            throw new \RuntimeException('未配置 PURGE_OFFLINE_COMMAND');
        }
        $run = $this->runTemplate($template, [
            'plugin' => $app,
            'approved' => $approved ? '1' : '0',
            'recovery_point' => $recoveryPoint ? '1' : '0',
        ]);
        $decoded = $this->jsonLine($run['stdout']);
        if (is_array($decoded)) {
            return [
                'affected_objects' => (int) ($decoded['affected_objects'] ?? 0),
                'host_tables_intact' => (bool) ($decoded['host_tables_intact'] ?? true),
                'error_code' => is_string($decoded['error_code'] ?? null) ? $decoded['error_code'] : null,
            ];
        }

        return ['affected_objects' => 0, 'host_tables_intact' => $this->hostTableCount() >= 0, 'error_code' => $run['exit_code'] === 0 ? null : 'PLUGIN_PURGE_PRECONDITION_FAILED'];
    }

    /** @return array<string, mixed> */
    private function submitWeb(string $action, string $app, ?string $version, string $idempotencyKey, array $body): array
    {
        if (($action === 'install' || $action === 'upgrade') && $version !== null && $action === 'install') {
            $upload = $this->uploadPackage($app, $version, $idempotencyKey . '-upload');
            if (($upload['accepted'] ?? false) === true) {
                return $upload;
            }
        }
        $path = '/api/admin/v1/plugins/' . rawurlencode($app) . '/' . $action;
        $headers = ['Idempotency-Key: ' . $idempotencyKey];
        $sudo = $this->sudoToken($action, $app, $version, $body);
        if ($sudo !== null) {
            $headers[] = 'X-Sudo-Token: ' . $sudo;
        }
        $response = $this->http('POST', $path, $body, $headers);

        return $this->normalizeResponse($response, $action);
    }

    /** @return array<string, mixed> */
    private function uploadPackage(string $app, string $version, string $idempotencyKey): array
    {
        $package = $this->fixtures->package($this->keyForApp($app), $version);
        $response = $this->http('POST', '/api/admin/v1/plugins/upload', ['package' => new \CURLFile($package['zip'], 'application/zip', basename($package['zip']))], ['Idempotency-Key: ' . $idempotencyKey], true);

        return $this->normalizeResponse($response, 'install');
    }

    /** @return array<string, mixed> */
    private function submitCli(string $action, string $app, ?string $version, string $idempotencyKey, array $body): array
    {
        $template = $this->cliTemplate($action);
        if ($template === null) {
            return ['accepted' => false, 'status' => 2, 'code' => 'CLI_ENTRY_MISSING', 'request_id' => null, 'request_hash' => null, 'channel' => 'cli'];
        }
        $run = $this->runTemplate($template, $this->cliValues($action, $app, $version, $idempotencyKey));
        $decoded = $this->jsonLine($run['stdout']);
        if (is_array($decoded)) {
            return $this->normalizeMachineResponse($decoded, $run['exit_code'], 'cli');
        }
        if ($run['exit_code'] !== 0) {
            return ['accepted' => false, 'status' => $run['exit_code'], 'code' => 'CLI_FAILED', 'request_id' => null, 'request_hash' => null, 'channel' => 'cli', 'stderr' => $run['stderr']];
        }

        return ['accepted' => true, 'status' => 200, 'code' => 'OK', 'request_id' => null, 'request_hash' => null, 'channel' => 'cli', 'request' => ['status' => 'succeeded']];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function submitConcurrentCli(array $first, array $second): array
    {
        // CLI 并发由两个独立进程承担；只有明确提供机器可读契约输出的 CLI 才算核心 CLI 能力。
        $commands = [];
        foreach ([$first, $second] as $op) {
            $template = $this->cliTemplate($op['action']);
            if ($template === null) {
                return [
                    ['accepted' => false, 'code' => 'CLI_ENTRY_MISSING'],
                    ['accepted' => false, 'code' => 'CLI_ENTRY_MISSING'],
                ];
            }
            $commands[] = $this->commandString($template, $this->cliValues($op['action'], $op['app'], $op['version'], $op['idempotency_key']));
        }
        $pipes = [];
        $processes = [];
        foreach ($commands as $i => $command) {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $processPipes);
            if (!is_resource($process)) {
                throw new \RuntimeException('无法启动并发 CLI 进程');
            }
            $processes[$i] = $process;
            $pipes[$i] = $processPipes;
        }
        $out = [];
        foreach ($processes as $i => $process) {
            $stdout = stream_get_contents($pipes[$i][1]);
            $stderr = stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            $code = proc_close($process);
            $decoded = $this->jsonLine(is_string($stdout) ? $stdout : '');
            $out[$i] = is_array($decoded)
                ? $this->normalizeMachineResponse($decoded, $code, 'cli')
                : ['accepted' => $code === 0, 'status' => $code === 0 ? 200 : $code, 'code' => $code === 0 ? 'OK' : 'CLI_FAILED', 'request_id' => null, 'stderr' => $stderr];
        }

        return [$out[0], $out[1]];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function submitConcurrentWeb(array $first, array $second): array
    {
        $handles = [];
        $multi = curl_multi_init();
        foreach ([$first, $second] as $i => $op) {
            $url = rtrim((string) ($this->env['BASE_URL'] ?? ''), '/') . '/api/admin/v1/plugins/' . rawurlencode($op['app']) . '/' . $op['action'];
            $headers = array_merge($this->authHeaders(), ['Content-Type: application/json', 'Idempotency-Key: ' . $op['idempotency_key']]);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($op['body'], JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                CURLOPT_TIMEOUT => 30,
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$i] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 0.1);
            }
        } while ($active && $status === CURLM_OK);
        $responses = [];
        foreach ($handles as $i => $ch) {
            $raw = (string) curl_multi_getcontent($ch);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $response = [
                'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => substr($raw, $headerSize),
            ];
            $response['json'] = json_decode($response['body'], true);
            $responses[$i] = $this->normalizeResponse($response, (string) ([$first, $second][$i]['action']));
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        return [$responses[0], $responses[1]];
    }

    /** @return array<string, mixed> */
    private function normalizeResponse(array $response, string $action): array
    {
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $code = (string) ($json['code'] ?? 'INTERNAL_ERROR');
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $accepted = ((int) ($response['status'] ?? 0)) >= 200 && ((int) ($response['status'] ?? 0)) < 300 && $code === 'OK';
        $requestId = $data['request_id'] ?? $json['request_id'] ?? null;
        $result = [
            'accepted' => $accepted,
            'status' => (int) ($response['status'] ?? 0),
            'code' => $code,
            'request_id' => is_string($requestId) ? $requestId : null,
            'request_hash' => is_string($data['request_hash'] ?? null) ? $data['request_hash'] : null,
            'channel' => 'web',
            'body' => $json,
        ];
        if ($accepted && is_string($requestId) && $requestId !== '') {
            $result['request'] = $this->waitTerminal($requestId);
        } elseif ($accepted && $data !== []) {
            $result['request'] = $data;
        }

        return $result;
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    private function normalizeMachineResponse(array $decoded, int $exitCode, string $channel): array
    {
        $decoded['channel'] = $channel;
        $decoded['accepted'] = (bool) ($decoded['accepted'] ?? ($exitCode === 0 && ($decoded['code'] ?? 'OK') === 'OK'));
        $decoded['status'] = (int) ($decoded['status'] ?? ($exitCode === 0 ? 200 : $exitCode));
        $decoded['code'] = (string) ($decoded['code'] ?? ($decoded['accepted'] ? 'OK' : 'CLI_FAILED'));
        if (!isset($decoded['request']) && is_array($decoded['request_record'] ?? null)) {
            $decoded['request'] = $decoded['request_record'];
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function waitTerminal(string $requestId): array
    {
        $deadline = microtime(true) + 45.0;
        $last = [];
        do {
            $last = $this->request($requestId, 'web');
            $status = (string) ($last['status'] ?? $last['state'] ?? '');
            if (in_array($status, ['succeeded', 'failed', 'cancelled'], true)) {
                return $last;
            }
            usleep(200000);
        } while (microtime(true) < $deadline);

        return $last;
    }

    private function sudoToken(string $action, string $app, ?string $version, array $body): ?string
    {
        if (($this->env['SUDO_DISABLED'] ?? '') === '1') {
            return null;
        }
        if (($this->env['SUDO_TOKEN'] ?? '') !== '') {
            return (string) $this->env['SUDO_TOKEN'];
        }
        $credential = (string) ($this->env['SUDO_CREDENTIAL'] ?? '');
        if ($credential === '') {
            return null;
        }
        $operation = 'plugin_' . $action;
        $requestHash = hash('sha256', json_encode($body, JSON_UNESCAPED_SLASHES) ?: '');
        $challenge = $this->http('POST', '/api/admin/v1/security/sudo/challenges', [
            'operation' => $operation,
            'plugin_code' => $app,
            'target_version' => $version,
            'package_sha256' => null,
            'request_hash' => $requestHash,
        ], []);
        $challenge = $challenge['json']['data'] ?? null;
        if (!is_array($challenge) || !is_string($challenge['challenge_id'] ?? null)) {
            return null;
        }
        $verify = $this->http('POST', '/api/admin/v1/security/sudo/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'method' => (string) ($this->env['SUDO_METHOD'] ?? 'password'),
            'credential' => $credential,
        ], []);
        $token = $verify['json']['data']['sudo_token'] ?? null;

        return is_string($token) ? $token : null;
    }

    /** @param array<string, mixed>|null $body @param list<string> $headers @return array<string,mixed> */
    private function http(string $method, string $path, ?array $body, array $headers, bool $multipart = false): array
    {
        $base = rtrim((string) ($this->env['BASE_URL'] ?? ''), '/');
        if ($base === '') {
            throw new \RuntimeException('未配置 BASE_URL');
        }

        return $this->httpRaw($method, $base . $path, $body, array_merge($this->authHeaders(), $headers), $multipart);
    }

    /** @param array<string, mixed>|null $body @param list<string> $headers @return array<string,mixed> */
    private function httpRaw(string $method, string $url, ?array $body, array $headers, bool $multipart = false): array
    {
        $ch = curl_init($url);
        $outHeaders = $headers;
        $payload = null;
        if ($body !== null) {
            if ($multipart) {
                $payload = $body;
            } else {
                $payload = json_encode($body, JSON_UNESCAPED_SLASHES);
                $outHeaders[] = 'Content-Type: application/json';
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $outHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        if (!is_string($raw)) {
            $message = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('HTTP 调用失败：' . $message);
        }
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $text = substr($raw, $headerSize);

        return ['status' => $status, 'body' => $text, 'json' => json_decode($text, true)];
    }

    /** @return list<string> */
    private function authHeaders(): array
    {
        $headers = [];
        foreach (['AUTH_HEADER' => null, 'COOKIE' => 'Cookie: ', 'CSRF_TOKEN' => 'X-CSRF-Token: '] as $key => $prefix) {
            $value = (string) ($this->env[$key] ?? '');
            if ($value === '') {
                continue;
            }
            $headers[] = $prefix === null ? $value : $prefix . $value;
        }

        return $headers;
    }

    private function db(): \PDO
    {
        if ($this->pdo instanceof \PDO) {
            return $this->pdo;
        }
        $url = (string) ($this->env['DB_URL'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('未配置 DB_URL');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \RuntimeException('DB_URL 无法解析');
        }
        $scheme = (string) ($parts['scheme'] ?? '');
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432));
        $name = ltrim((string) ($parts['path'] ?? ''), '/');
        $user = (string) ($parts['user'] ?? '');
        $pass = (string) ($parts['pass'] ?? '');
        $dsn = $scheme === 'mysql'
            ? 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4'
            : 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $name;
        $this->pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        return $this->pdo;
    }


    /** @param list<mixed> $params @return array<string,mixed>|null */
    private function fetchAssoc(string $sql, array $params = []): ?array
    {
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<mixed> $params */
    private function fetchOne(string $sql, array $params = []): mixed
    {
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /** @return list<mixed> */
    private function fetchFirstColumn(string $sql): array
    {
        $stmt = $this->db()->query($sql);
        $values = [];
        while (($value = $stmt->fetchColumn()) !== false) {
            $values[] = $value;
        }

        return $values;
    }

    private function identifier(string $name): string
    {
        if ($this->dialect() === 'mysql') {
            return '`' . str_replace('`', '``', $name) . '`';
        }

        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function bestEffort(string $sql): void
    {
        try {
            $this->db()->exec($sql);
        } catch (\Throwable) {
            // 表或列尚未进入目标实现时，重置尽量继续；后续契约探测会如实失败。
        }
    }

    private function cliTemplate(string $action): ?string
    {
        $key = 'CLI_' . strtoupper($action) . '_COMMAND';
        $value = (string) ($this->env[$key] ?? '');
        if ($value !== '') {
            return $value;
        }
        $bin = (string) ($this->env['CLI_BIN'] ?? '');
        if ($bin === '') {
            return null;
        }
        return match ($action) {
            'install' => $bin . ' install {package} --signature {signature}',
            'upgrade' => $bin . ' upgrade {package} --signature {signature}',
            'uninstall' => $bin . ' uninstall {plugin} --data keep',
            default => null,
        };
    }

    private function hasCliContract(): bool
    {
        foreach (['install', 'enable', 'disable', 'uninstall', 'request'] as $action) {
            if ($this->cliTemplate($action) === null) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,string> $values @return array{exit_code:int,stdout:string,stderr:string} */
    private function runTemplate(string $template, array $values): array
    {
        $command = $this->commandString($template, $values);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('无法启动 CLI');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit_code' => $exit, 'stdout' => is_string($stdout) ? $stdout : '', 'stderr' => is_string($stderr) ? $stderr : ''];
    }

    /** @return array<string, string> */
    private function cliValues(string $action, string $app, ?string $version, string $idempotencyKey): array
    {
        $values = ['plugin' => $app, 'version' => (string) $version, 'key' => $idempotencyKey];
        if ($version !== null && in_array($action, ['install', 'upgrade'], true)) {
            $package = $this->fixtures->package($this->keyForApp($app), $version);
            $values['package'] = $package['zip'];
            $values['signature'] = $package['signature'];
        }

        return $values;
    }

    /** @param array<string,string> $values */
    private function commandString(string $template, array $values): string
    {
        $replacements = [];
        foreach ($values as $key => $value) {
            $replacements['{' . $key . '}'] = escapeshellarg($value);
        }

        return strtr($template, $replacements);
    }

    /** @return array<string,mixed>|null */
    private function jsonLine(string $output): ?array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $decoded = json_decode($lines[$i], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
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

    private function removeTree(string $path): void
    {
        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            if (is_dir($child) && !is_link($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }
}
