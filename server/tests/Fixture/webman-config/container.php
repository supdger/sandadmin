<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

$container = new Webman\Container();
$container->addDefinitions([
    Sandadmin\Infra\Runtime\WorkerDrain::class => static function (): Sandadmin\Infra\Runtime\WorkerDrain {
        return new Sandadmin\Infra\Runtime\WorkerDrain(
            new Sandadmin\Tests\Support\ManualTicker(),
            30,
            null,
            static function (): void {
            },
        );
    },
]);

return $container;
