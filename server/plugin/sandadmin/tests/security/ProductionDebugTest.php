<?php
// 用法：php tests/security/ProductionDebugTest.php（在 server/ 下；只注册类加载，不加载 Composer 文件级 helper）
declare(strict_types=1);

namespace Webman {
    if (!interface_exists(Bootstrap::class)) {
        interface Bootstrap
        {
            public static function start(mixed $worker): void;
        }
    }
}

namespace {
    $GLOBALS['stubConfig'] = [];

    function config(string $key, mixed $default = null): mixed
    {
        $values = $GLOBALS['stubConfig'] ?? [];

        return is_array($values) ? ($values[$key] ?? $default) : $default;
    }

    function env(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        return $value === false ? $default : $value;
    }

    function base_path(bool $returnPhar = true): string
    {
        return dirname(__DIR__, 4);
    }

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Sandadmin\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
        if ($class === 'Webman\\Config') {
            require dirname(__DIR__, 4) . '/vendor/workerman/webman-framework/src/Config.php';
        }
    });

    require __DIR__ . '/../../src/Bootstrap/Stderr.php';
    require __DIR__ . '/../../src/Bootstrap/ProductionDebugGuard.php';
    use Sandadmin\Bootstrap\ProductionDebugGuard as G;
    $fail = 0;
    $check = function (bool $ok, string $name) use (&$fail): void {
        echo ($ok ? 'PASS ' : 'FAIL ') . "$name\n";
        $fail += $ok ? 0 : 1;
    };
    $throws = function (callable $fn): bool {
        try {
            $fn();
            return false;
        } catch (RuntimeException) {
            return true;
        }
    };
    $readDebugFlag = function (): mixed {
        $appConfig = require __DIR__ . '/../../../../config/app.php';

        return is_array($appConfig) ? ($appConfig['debug'] ?? null) : null;
    };

    // config/app.php 默认 debug=false，并正确解析字符串
    putenv('APP_DEBUG');
    $check($readDebugFlag() === false, 'config/app.php 未设 APP_DEBUG 时 debug=false');
    putenv('APP_DEBUG=false');
    $check($readDebugFlag() === false, 'APP_DEBUG="false" 解析为 false');
    putenv('APP_DEBUG=true');
    $check($readDebugFlag() === true, 'APP_DEBUG="true" 解析为 true');
    putenv('APP_DEBUG');

    $check($throws(fn () => G::assertSafe('production', true)), 'production + debug=true 拒绝');
    $check($throws(fn () => G::assertSafe('PROD', '1')), 'PROD + "1" 拒绝');
    $check(!$throws(fn () => G::assertSafe('production', false)), 'production + debug=false 通过');
    $check(!$throws(fn () => G::assertSafe('development', true)), 'development + debug=true 通过（开发区分）');

    putenv('APP_ENV=production');
    $GLOBALS['stubConfig'] = ['app.debug' => true];
    $halted = false;
    $halt = function (object $worker) use (&$halted): void {
        $halted = true;
    };
    $threw = $throws(fn () => G::start(new stdClass(), $halt));
    $check($threw && $halted, 'start()：生产 + debug 抛错并停止主进程');
    $GLOBALS['stubConfig'] = ['app.debug' => false];
    $check(!$throws(fn () => G::start(new stdClass(), fn () => null)), 'start()：生产 + debug=false 正常');
    putenv('APP_ENV');

    $boot = require __DIR__ . '/../../config/bootstrap.php';
    $check(is_array($boot)
        && ($boot[0] ?? null) === G::class
        && ($boot[1] ?? null) === \Sandadmin\Bootstrap\ContractIntegrityGuard::class
        && ($boot[2] ?? null) === \Sandadmin\Bootstrap\ExecutionAssemblyGuard::class, 'ProductionDebugGuard 第一，契约校验先于执行装配冻结');
    echo $fail ? "$fail failed\n" : "all passed\n";
    exit($fail ? 1 : 0);
}
