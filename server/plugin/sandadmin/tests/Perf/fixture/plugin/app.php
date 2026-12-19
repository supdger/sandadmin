<?php

declare(strict_types=1);

return [
    'enable' => getenv('SANDADMIN_BENCH_ROUTES') === '1' && is_file(dirname(__DIR__, 6) . '/.sand-dev-build'),
    'routes' => [],
];
