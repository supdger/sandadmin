<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

return [
    'event_loop' => '',
    // reload -g 下框架不强杀 worker；30 秒硬上限由应用层 drain timer 执行。
    'stop_timeout' => 30,
    'pid_file' => runtime_path() . '/webman.pid',
    'status_file' => runtime_path() . '/webman.status',
    'stdout_file' => runtime_path() . '/logs/stdout.log',
    'log_file' => runtime_path() . '/logs/workerman.log',
    // B6 local uploads default to 100MiB. The extra mebibyte covers multipart framing.
    'max_package_size' => \Sandadmin\Application\File\StorageConfig::DEFAULT_MAX_BYTES + (1024 * 1024)
];
