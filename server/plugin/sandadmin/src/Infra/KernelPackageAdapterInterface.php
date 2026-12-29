<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 正式发包内核模式（模式 V）适配接口。
 *
 * 1.0 默认仅以本地模式（模式 L）交付；取得真实 Packagist 发布授权并正式发包后，
 * 由该接口统一承载 vendor/ 下正式内核包的定位、版本读取与来源合法性校验，
 * 避免在业务与启动路径散落硬编码路径。
 */
interface KernelPackageAdapterInterface
{
    /** 正式发包模式对应的主 Composer 包名（如 supdger/sandadmin-kernel）。 */
    public function packageName(): string;

    /**
     * 在指定宿主根目录的 vendor/ 下探测内核包根目录；未安装返回 null。
     *
     * 即使检测到违规来源（如软链、path 仓或本地 artifact 仓），也必须返回实际路径，
     * 以便 KernelLocationGuard 能拦截并报告重复或违规来源。
     */
    public function locateInHost(string $hostRoot): ?string;

    /** 读取已定位到的 vendor 内核版本；无法识别时返回 unknown。 */
    public function readVersion(string $hostRoot, string $packageRoot): string;

    /**
     * 校验已定位到的 vendor 内核是否满足 D04 正式发包来源要求；
     * 违规时返回可读拒绝原因，合法返回 null。
     */
    public function violationReason(string $hostRoot, string $packageRoot): ?string;
}
