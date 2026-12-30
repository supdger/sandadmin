<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use RuntimeException;

/**
 * 内核落位与双模装配校验异常（fail-closed）。
 */
final class KernelLocationException extends RuntimeException
{
    public const CODE_MISSING = 'KERNEL_MISSING';
    public const CODE_DUPLICATE = 'KERNEL_DUPLICATE';
    public const CODE_FORBIDDEN_VENDOR_SOURCE = 'KERNEL_FORBIDDEN_VENDOR_SOURCE';
    public const CODE_INVALID_LAYOUT = 'KERNEL_INVALID_LAYOUT';
    public const CODE_INVALID_ASSEMBLY_POINTER = 'KERNEL_INVALID_ASSEMBLY_POINTER';
    public const CODE_INVALID_ASSEMBLY = 'KERNEL_INVALID_ASSEMBLY';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $localPath = null,
        public readonly ?string $localVersion = null,
        public readonly ?string $vendorPath = null,
        public readonly ?string $vendorVersion = null,
    ) {
        parent::__construct($message);
    }

    public static function missing(string $hostRoot, string $expectedLocalPath, string $packageName): self
    {
        return new self(
            self::CODE_MISSING,
            sprintf(
                '未检测到可用的 SandAdmin 内核（宿主目录：%s；本地内核路径：%s；正式发包名：%s），拒绝启动。',
                $hostRoot,
                $expectedLocalPath,
                $packageName,
            ),
            localPath: $expectedLocalPath,
        );
    }

    public static function duplicate(
        string $localPath,
        string $localVersion,
        string $vendorPath,
        string $vendorVersion,
    ): self {
        return new self(
            self::CODE_DUPLICATE,
            sprintf(
                '检测到双份 SandAdmin 内核并存，拒绝启动（不自动删除，不按加载顺序静默选择）：'
                . '本地内核=%s（版本=%s）；vendor 内核=%s（版本=%s）。',
                $localPath,
                $localVersion,
                $vendorPath,
                $vendorVersion,
            ),
            localPath: $localPath,
            localVersion: $localVersion,
            vendorPath: $vendorPath,
            vendorVersion: $vendorVersion,
        );
    }

    public static function forbiddenVendorSource(string $vendorPath, string $vendorVersion, string $reason): self
    {
        return new self(
            self::CODE_FORBIDDEN_VENDOR_SOURCE,
            sprintf(
                '检测到不符合 D04 正式发包边界的 vendor 内核，拒绝启动：路径=%s（版本=%s）；原因：%s。',
                $vendorPath,
                $vendorVersion,
                $reason,
            ),
            vendorPath: $vendorPath,
            vendorVersion: $vendorVersion,
        );
    }

    public static function invalidLayout(string $kernelRoot, string $missingSegment): self
    {
        return new self(
            self::CODE_INVALID_LAYOUT,
            sprintf('SandAdmin 内核目录结构不完整（内核根目录：%s，缺少：%s），拒绝启动。', $kernelRoot, $missingSegment),
        );
    }

    public static function invalidAssemblyPointer(string $pointerPath, string $reason): self
    {
        return new self(
            self::CODE_INVALID_ASSEMBLY_POINTER,
            sprintf('装配激活指针非法（%s）：%s', $pointerPath, $reason),
        );
    }

    public static function invalidAssembly(string $assemblyPath, string $reason): self
    {
        return new self(
            self::CODE_INVALID_ASSEMBLY,
            sprintf('装配代次完整性校验失败（%s）：%s', $assemblyPath, $reason),
        );
    }
}
