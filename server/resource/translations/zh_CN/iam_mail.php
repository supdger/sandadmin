<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// SandIAM 邮件文案的 zh_CN 语言包（独立门户，不服务后台账号）。
return [
    'password_reset_subject' => 'SandIAM 密码重置票据',
    'password_reset_body' => "你好，{{login_name}}：\n\n你正在重置 SandIAM 产品用户密码。请在 30 分钟内输入下面的一次性重置票据：\n\n{{reset_token}}\n\n如果这不是你的操作，请忽略本邮件。\n",
];
