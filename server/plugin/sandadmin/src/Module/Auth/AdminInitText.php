<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Translator;

/** 管理员初始化文案读取；key 缺失时返回 key，由调用侧与测试挡住漏登记。 */
final class AdminInitText
{
    public static function text(string $key): string
    {
        $translator = new Translator('zh_CN');
        $translator->setFallbackLocales(['zh_CN']);
        $translator->addLoader('phpfile', new PhpFileLoader());
        $file = dirname(__DIR__, 3) . '/resource/translations/zh_CN/admin_init.php';
        if (is_file($file)) {
            $translator->addResource('phpfile', $file, 'zh_CN', 'admin_init');
        }

        return $translator->trans($key, [], 'admin_init', 'zh_CN');
    }

    private function __construct()
    {
    }
}
