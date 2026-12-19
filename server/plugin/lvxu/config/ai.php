<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use plugin\lvxu\app\ai\LvxuAiExtension;

return [
    'extensions' => [
        static fn (): LvxuAiExtension => new LvxuAiExtension(),
    ],
];
