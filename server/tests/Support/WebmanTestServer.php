<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

/** 真库 HTTP 测试入口：启动当前 worktree 的 webman，并用 curl 走真实路由分发。 */
final class WebmanTestServer
{
    private static ?self $instance = null;

    private bool $stopped = false;

    private function __construct(
        public readonly int $port,
        private readonly string $serverRoot,
    ) {
    }

    public static function shared(): self
    {
        if (self::$instance instanceof self && !self::$instance->stopped) {
            return self::$instance;
        }
        [$port, $channelPort] = self::freePortPair();
        $serverRoot = dirname(__DIR__, 2);
        self::ensureJwtConfig($serverRoot);
        $env = self::inheritedEnv();
        foreach (self::serverEnv($port, $channelPort) as $name => $value) {
            $env[$name] = $value;
        }
        $outputFile = $serverRoot . '/runtime/webman-test-server.log';
        $exitCode = self::command([PHP_BINARY, 'start.php', 'start', '-d'], $serverRoot, $env, $outputFile);
        if ($exitCode !== 0) {
            throw new \RuntimeException('webman 测试服务启动失败，日志：' . self::tail($outputFile));
        }
        $server = new self($port, $serverRoot);
        self::$instance = $server;
        register_shutdown_function(static function () use ($server): void {
            $server->stop();
        });
        $server->waitReady();

        return $server;
    }

    /**
     * @param array<string,mixed> $body
     * @param list<string> $extraHeaders
     * @return array{status:int,body:string,json:array<string,mixed>|null,headers:array<string,string>}
     */
    public function request(string $method, string $path, array $body = [], ?string $token = null, array $extraHeaders = []): array
    {
        if ($method === '') {
            throw new \RuntimeException('测试 HTTP 方法不能为空');
        }
        $headers = array_merge(['Accept: application/json'], $extraHeaders);
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method !== 'GET' && $method !== 'HEAD') {
            $payload = json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                throw new \RuntimeException('测试请求 JSON 编码失败');
            }
            $options[CURLOPT_POSTFIELDS] = $payload;
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }
        $curl = curl_init('http://127.0.0.1:' . $this->port . $path);
        if ($curl === false) {
            throw new \RuntimeException('测试 HTTP 客户端初始化失败');
        }
        curl_setopt_array($curl, $options);
        $response = curl_exec($curl);
        if (!is_string($response)) {
            $message = curl_error($curl);
            curl_close($curl);
            throw new \RuntimeException('测试 HTTP 请求失败：' . $message);
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);
        $headerText = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        $responseHeaders = [];
        foreach (explode("\r\n", $headerText) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        $decoded = json_decode($responseBody, true);
        $json = null;
        if (is_array($decoded)) {
            $json = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $json[$key] = $value;
                }
            }
        }

        return ['status' => $status, 'body' => $responseBody, 'json' => $json, 'headers' => $responseHeaders];
    }

    /**
     * 以 OAuth 标准的 application/x-www-form-urlencoded 形状发真实 HTTP 请求。
     *
     * @param array<string,string> $fields
     * @param list<string> $extraHeaders
     * @return array{status:int,body:string,json:array<string,mixed>|null,headers:array<string,string>}
     */
    public function requestForm(string $method, string $path, array $fields, ?string $token = null, array $extraHeaders = []): array
    {
        if ($method === '') {
            throw new \RuntimeException('测试 HTTP 方法不能为空');
        }
        $headers = array_merge(['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], $extraHeaders);
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $curl = curl_init('http://127.0.0.1:' . $this->port . $path);
        if ($curl === false) {
            throw new \RuntimeException('测试 HTTP 客户端初始化失败');
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
        ]);
        $response = curl_exec($curl);
        if (!is_string($response)) {
            $message = curl_error($curl);
            curl_close($curl);
            throw new \RuntimeException('测试 HTTP 请求失败：' . $message);
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);
        $headerText = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        $responseHeaders = [];
        foreach (explode("\r\n", $headerText) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        $decoded = json_decode($responseBody, true);
        $json = null;
        if (is_array($decoded)) {
            $json = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $json[$key] = $value;
                }
            }
        }

        return ['status' => $status, 'body' => $responseBody, 'json' => $json, 'headers' => $responseHeaders];
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $env = self::inheritedEnv();
        self::command([PHP_BINARY, 'start.php', 'stop'], $this->serverRoot, $env, $this->serverRoot . '/runtime/webman-test-server-stop.log');
    }

    /** @return array{0:int,1:int} */
    private static function freePortPair(): array
    {
        for ($port = 19100; $port <= 19198; $port++) {
            if (self::portFree($port) && self::portFree($port + 1)) {
                return [$port, $port + 1];
            }
        }
        throw new \RuntimeException('19100-19198 内没有可用测试端口');
    }

    private static function portFree(int $port): bool
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:' . $port, $errorNumber, $errorText);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /** @return array<string,string> */
    private static function inheritedEnv(): array
    {
        return getenv();
    }

    /** @return array<string,string> */
    private static function serverEnv(int $port, int $channelPort): array
    {
        $databaseUrl = getenv('SAND_TEST_DB_URL');
        if (!is_string($databaseUrl) || trim($databaseUrl) === '') {
            throw new \RuntimeException('真实 HTTP 测试需要 SAND_TEST_DB_URL');
        }
        $parts = parse_url($databaseUrl);
        if (!is_array($parts)) {
            throw new \RuntimeException('SAND_TEST_DB_URL 无法解析');
        }
        $scheme = is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '';
        if (!in_array($scheme, ['pgsql', 'mysql'], true)) {
            throw new \RuntimeException('SAND_TEST_DB_URL 只支持 pgsql/mysql');
        }

        return [
            'DB_TYPE' => $scheme,
            'DB_HOST' => is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1',
            'DB_PORT' => (string) (is_int($parts['port'] ?? null) ? $parts['port'] : ($scheme === 'pgsql' ? 5432 : 3306)),
            'DB_CONNECT_TIMEOUT' => '2',
            'DB_NAME' => trim(is_string($parts['path'] ?? null) ? $parts['path'] : '', '/'),
            'DB_USER' => urldecode(is_string($parts['user'] ?? null) ? $parts['user'] : ''),
            'DB_PASSWORD' => urldecode(is_string($parts['pass'] ?? null) ? $parts['pass'] : ''),
            'DB_PREFIX' => '',
            'DB_CHARSET' => 'utf8mb4',
            'SAND_CRYPTO_KEY' => 'v1=' . base64_encode(str_repeat('k', 32)),
            'SAND_IAM_ISSUER' => 'https://iam.example.test',
            'SAND_IAM_AUDIENCE' => 'sandiam',
            'SAND_IDGEN_NODE_RANGE' => '0-1023',
            'SAND_IDGEN_NODE_ID' => '0',
            'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS' => '10',
            'SAND_DEV_LOGIN' => '1',
            'SAND_TEST_SNOWFLAKE_BOOTSTRAP' => '1',
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'false',
            'SANDADMIN_SERVER_LISTEN' => 'http://127.0.0.1:' . $port,
            'SANDADMIN_CHANNEL_PORT' => (string) $channelPort,
            'SANDADMIN_WEB_WORKERS' => '1',
            'SANDADMIN_TASK_WORKERS' => '0',
        ];
    }

    private static function ensureJwtConfig(string $serverRoot): void
    {
        $configFile = $serverRoot . '/config/plugin/tinywan/jwt/app.php';
        $existing = is_file($configFile) ? file_get_contents($configFile) : false;
        if (is_string($existing) && !str_contains($existing, '__JWT_ACCESS_SECRET_KEY__')) {
            return;
        }
        $template = $serverRoot . '/vendor/tinywan/jwt/src/config/plugin/tinywan/jwt/app.php';
        $content = file_get_contents($template);
        if (!is_string($content)) {
            throw new \RuntimeException('缺少 tinywan/jwt 配置模板');
        }
        $content = strtr($content, [
            '__JWT_ACCESS_SECRET_KEY__' => bin2hex(random_bytes(32)),
            '__JWT_REFRESH_SECRET_KEY__' => bin2hex(random_bytes(32)),
        ]);
        if (!is_dir(dirname($configFile)) && !mkdir(dirname($configFile), 0775, true) && !is_dir(dirname($configFile))) {
            throw new \RuntimeException('无法创建测试 JWT 配置目录');
        }
        if (file_put_contents($configFile, $content, LOCK_EX) === false) {
            throw new \RuntimeException('无法写入测试 JWT 配置');
        }
        chmod($configFile, 0600);
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $env
     */
    private static function command(array $command, string $cwd, array $env, string $outputFile): int
    {
        $runtimeDir = dirname($outputFile);
        if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
            throw new \RuntimeException('无法创建测试服务日志目录');
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $outputFile, 'ab'],
            2 => ['file', $outputFile, 'ab'],
        ];
        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            return 127;
        }

        return proc_close($process);
    }

    private function waitReady(): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $curl = curl_init('http://127.0.0.1:' . $this->port . '/');
            if ($curl !== false) {
                curl_setopt_array($curl, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 1,
                    CURLOPT_CONNECTTIMEOUT => 1,
                ]);
                $response = curl_exec($curl);
                curl_close($curl);
                if ($response !== false) {
                    return;
                }
            }
            usleep(200000);
        }
        $this->stop();
        throw new \RuntimeException('webman 测试服务未按时就绪，日志：' . self::tail($this->serverRoot . '/runtime/webman-test-server.log'));
    }

    private static function tail(string $file): string
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if (!is_string($content)) {
            return '<无日志>';
        }

        return mb_substr($content, -2000);
    }
}
