<?php
// 用法：php tests/security/ProductionDebugTest.php（在 server/ 下；无需 vendor）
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
        return __DIR__;
    }

    require __DIR__ . '/../../app/bootstrap/ProductionDebugGuard.php';
    use app\bootstrap\ProductionDebugGuard as G;
    $fail = 0;
    $check = function (bool $ok, string $name) use (&$fail): void {
        echo ($ok ? 'PASS ' : 'FAIL ') . "$name\n";
        $fail += $ok ? 0 : 1;
    };
    $catchRuntime = function (callable $fn): ?RuntimeException {
        try {
            $fn();
            return null;
        } catch (RuntimeException $error) {
            return $error;
        }
    };
    $throws = function (callable $fn) use ($catchRuntime): bool {
        return $catchRuntime($fn) !== null;
    };
    $readDebugFlag = function (): mixed {
        $appConfig = require __DIR__ . '/../../config/app.php';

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
    $thrown = $catchRuntime(fn () => G::start(new stdClass(), $halt));
    $check($thrown !== null && $halted, 'start()：生产 + debug 抛错并停止主进程');
    $check(
        $thrown !== null && $thrown->getMessage() === '生产环境安全启动检查未通过；缺少自动加载，无法输出脱敏后的原因',
        'start()：无 autoload 时重抛固定拒启提示',
    );
    $check(
        $thrown !== null && $thrown->getPrevious() === null && !str_contains($thrown->getMessage(), '禁止开启 app.debug'),
        'start()：无 autoload 时不带 previous 或原始异常细节',
    );
    $GLOBALS['stubConfig'] = ['app.debug' => false];
    $check(!$throws(fn () => G::start(new stdClass(), fn () => null)), 'start()：生产 + debug=false 正常');
    putenv('APP_ENV');

    $boot = require __DIR__ . '/../../config/bootstrap.php';
    $check(is_array($boot) && ($boot[0] ?? null) === G::class, 'ProductionDebugGuard 为首个 bootstrap');
    echo $fail ? "$fail failed\n" : "all passed\n";
    exit($fail ? 1 : 0);
}
