<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * 由请求解析文件操作身份的接缝。生产实现按有效登录会话、角色权限
 * 与可信请求组织组装；解析失败必须返回空身份，不能回落匿名通过。
 */
interface FileActorProvider
{
    /**
     * @param object $request webman 请求对象；实现方自行收窄类型
     */
    public function actor(object $request): ?FileActor;
}
