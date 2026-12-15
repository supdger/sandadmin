<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Application\File\StorageTopology;

return [
    // 存储根在 web 根之外（webman 的 public/ 才是 web 根），且对象键是随机串、不可被猜到路径
    'root' => runtime_path() . DIRECTORY_SEPARATOR . 'files',
    'max_bytes' => StorageConfig::DEFAULT_MAX_BYTES,
    'allowed_mime_types' => StorageConfig::defaultAllowedMimeTypes(),
    'allowed_extensions' => StorageConfig::defaultAllowedExtensions(),
    // 本机临时下载 URL 的 HMAC 密钥；生产必须显式配置至少 32 字节随机串。
    // 留空时存储读写可用，temporaryUrl 明确拒绝，绝不退化成无签名链接。
    'url_secret' => getenv('SAND_FILE_URL_SECRET') === false
        ? ($_ENV['SAND_FILE_URL_SECRET'] ?? '')
        : getenv('SAND_FILE_URL_SECRET'),
    // 宿主登记的插件文件用途绑定表，形状为 usage => ['plugin' => 插件标识, 'handler' => 受信任回调]。
    // 回调只能由宿主装配显式写入；空表表示当前没有获准进入文件执行域的插件用途。
    'plugin_file_usages' => [],
    // 同时接流量的部署副本数，由 FileStorageGuard 启动时判定。直接取原始环境串：
    // 未设置保持 null（旧版单机兼容），空串等显式值原样交给 StorageTopology 严格校验，
    // 不经 env() 以免 "null"/"true" 之类字面量被转换成缺省或布尔。
    'instances' => getenv(StorageTopology::ENV_KEY) === false
        ? ($_ENV[StorageTopology::ENV_KEY] ?? null)
        : getenv(StorageTopology::ENV_KEY),
];
