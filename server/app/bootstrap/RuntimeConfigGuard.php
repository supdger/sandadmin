<?php

declare(strict_types=1);

namespace app\bootstrap;

use InvalidArgumentException;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Http\CurlOutboundClient;
use Sandadmin\Infra\Http\TlsVerificationScanner;
use Sandadmin\Infra\Runtime\DatabaseStartupCheck;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\StartupConfigValidator;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Webman\Bootstrap;

/**
 * 常驻进程配置启动自检与回收装配：配置 schema 非法、生产源码含出网 TLS
 * 禁用写法（R61）或数据库握手失败即拒绝启动；随后为 worker 挂内存水位回收定时器。
 * 请求数回收由 RuntimeGuardMiddleware 承担，这里管非 HTTP worker。
 */
final class RuntimeConfigGuard implements Bootstrap
{
    /** 内存水位检查周期（秒）。 */
    private const MEMORY_CHECK_SECONDS = 10.0;

    /**
     * @param array<mixed>|null $config 测试注入；空取运行配置
     * @param StreamTicker|null $ticker 测试注入；空走 Workerman\Timer（仅 worker 内可用）
     * @param string|null $sourceRoot 测试注入；空取 server 根
     * @param null|callable(object): void $halt 测试注入；默认停止主进程避免 worker 重启风暴
     */
    public static function start(
        mixed $worker,
        ?array $config = null,
        ?StreamTicker $ticker = null,
        ?string $sourceRoot = null,
        ?callable $halt = null,
    ): void {
        $runtimeConfig = $config ?? self::runtimeConfig();
        try {
            StartupConfigValidator::assertValid($runtimeConfig);
            self::assertOutboundTls(self::appEnv(), $sourceRoot ?? base_path(), self::outboundConfig());
        } catch (InvalidArgumentException $error) {
            fwrite(STDERR, '[sandadmin] 启动配置校验失败: ' . $error->getMessage() . PHP_EOL);
            if (is_object($worker)) {
                ($halt ?? ProductionDebugGuard::haltMaster(...))($worker);
            }
            throw $error;
        }

        if (is_object($worker)) {
            self::assertDatabaseHandshake($runtimeConfig['database'] ?? null);
            register_shutdown_function(static function (): void {
                try {
                    ProcessDatabase::fromWebman()?->close();
                } catch (\Throwable) {
                    // 进程退出收尾只尽力释放物理会话，不掩盖先有退出原因。
                }
            });
        }

        $recycle = ProcessRecycle::fromConfig();
        ($ticker ?? new WorkermanTicker())->every(self::MEMORY_CHECK_SECONDS, static function () use ($recycle): void {
            $recycle->checkMemory();
        });
    }

    /**
     * R61 生产启动自检：静态扫描宿主源码与配置，发现关闭证书链或主机名
     * 校验的写法即 fail-closed。开发环境不拦，静态门禁在合并前全环境拦截。
     *
     * @param array<string, mixed> $outboundConfig
     * @throws InvalidArgumentException
     */
    public static function assertOutboundTls(mixed $appEnv, string $sourceRoot, array $outboundConfig = []): void
    {
        if (!ProductionDebugGuard::isProduction($appEnv)) {
            return;
        }
        try {
            CurlOutboundClient::assertConfigValid($outboundConfig);
            $report = TlsVerificationScanner::scan($sourceRoot);
        } catch (InvalidArgumentException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('生产环境出网 TLS 校验自检失败：' . $error->getMessage(), 0, $error);
        }
        if ($report['files'] === 0) {
            throw new InvalidArgumentException('生产环境出网 TLS 校验自检失败：未找到可扫描的宿主 PHP 源码');
        }
        if ($report['findings'] === []) {
            return;
        }
        $lines = [];
        foreach (array_slice($report['findings'], 0, 5) as $finding) {
            $lines[] = $finding['file'] . ':' . $finding['line'] . ' ' . $finding['rule'];
        }
        $suffix = count($report['findings']) > 5 ? '；其余 ' . (count($report['findings']) - 5) . ' 处略' : '';
        throw new InvalidArgumentException('生产环境出网 TLS 校验自检失败：' . implode('；', $lines) . $suffix);
    }

    /** @return array<string, mixed> */
    private static function outboundConfig(): array
    {
        if (!function_exists('config')) {
            return [];
        }
        $config = config('outbound', []);
        if (!is_array($config)) {
            return [];
        }
        $outbound = [];
        foreach ($config as $key => $value) {
            if (is_string($key)) {
                $outbound[$key] = $value;
            }
        }

        return $outbound;
    }

    private static function appEnv(): mixed
    {
        $env = getenv('APP_ENV');

        return $env === false ? ($_ENV['APP_ENV'] ?? null) : $env;
    }

    /**
     * worker fork 后的首个启动检查：完整数据库配置必须完成真实 TLS/角色握手。
     * 握手连接立即释放，业务连接仍按进程内懒建账本重新建立并复核。
     *
     * @param mixed $database
     */
    private static function assertDatabaseHandshake(mixed $database): void
    {
        if (!is_array($database)) {
            return;
        }
        $connections = $database['connections'] ?? null;
        if (!is_array($connections)) {
            return;
        }
        $default = $database['default'] ?? null;
        $connection = is_string($default) && $default !== '' ? ($connections[$default] ?? null) : null;
        if (!is_array($connection)) {
            $connection = $connections['pgsql'] ?? null;
        }
        if (!is_array($connection) || !DatabaseConfig::isComplete($connection)) {
            return;
        }

        $pdo = DatabaseStartupCheck::connect($connection);
        unset($pdo);
    }

    /** @return array<mixed> */
    private static function runtimeConfig(): array
    {
        return [
            'runtime' => config('runtime', []),
            'stream' => config('stream', []),
            'server' => config('server', []),
            'task' => config('task', []),
            'process' => config('process', []),
            'database' => config('database', []),
            'think-orm' => config('think-orm', []),
            'observability' => config('observability', []),
        ];
    }
}
