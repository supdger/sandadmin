<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\BuildKind;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 网页安装与高危通道闸门。
 * 生产等于编译制品，构建形态只委托 BuildKind 判定；
 * SAND_PACKAGE_OPS 只是未编译开发构建里的网页申请通道开关；
 * 受信任管理网络默认仅允许回环与 RFC1918/ULA 内网段，可通过配置收紧。
 */
final class PackageGate
{
    public const COMPILED_MESSAGE = '这个后台不能在网页上安装或升级插件，要加插件请找负责部署的人。';

    public const UPDATE_COMPILED_MESSAGE = '这个后台不能在网页上升级，要升级请找负责部署的人。';

    public const COMPILED_PLUGIN_MESSAGE = '这个后台不能在网页上安装或升级插件，要加插件请找负责部署的人。';

    /** @var list<string> */
    private const DEFAULT_TRUSTED_CIDRS = [
        '127.0.0.1/32',
        '::1/128',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        'fc00::/7',
    ];

    public static function production(?string $buildManifest = null): bool
    {
        return self::compiled($buildManifest);
    }

    public static function compiled(?string $buildManifest = null): bool
    {
        if ($buildManifest !== null) {
            return BuildKind::compiledForFile($buildManifest);
        }

        return BuildKind::compiled();
    }

    public static function opsEnabled(?string $buildManifest = null): bool
    {
        if (self::compiled($buildManifest)) {
            return false;
        }

        return getenv('SAND_PACKAGE_OPS') === '1';
    }

    /**
     * 校验访问来源是否位于受信任管理网络。
     *
     * @param list<string>|null $cidrs 显式注入网段列表；为 null 时读取配置或默认内网段
     */
    public static function isTrustedNetwork(string $clientIp, ?array $cidrs = null): bool
    {
        $trimmed = trim($clientIp);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $allowed = $cidrs ?? self::trustedNetworkCidrs();
        if ($allowed === []) {
            return false;
        }

        return IpUtils::checkIp($trimmed, $allowed);
    }

    /** @return list<string> */
    public static function trustedNetworkCidrs(): array
    {
        $configured = function_exists('config')
            ? config('plugin.sandadmin.security.admin_network_cidrs')
            : null;
        if (is_array($configured)) {
            // 显式配置即权威：空数组表示拒绝全部，绝不回退到默认内网段。
            return self::cleanCidrs($configured);
        }
        $rawEnv = getenv('SAND_ADMIN_NETWORK_CIDRS');
        if (is_string($rawEnv)) {
            if (trim($rawEnv) === '') {
                return [];
            }

            return self::cleanCidrs(explode(',', $rawEnv));
        }

        return self::DEFAULT_TRUSTED_CIDRS;
    }

    /**
     * @param array<mixed> $raw
     *
     * @return list<string>
     */
    private static function cleanCidrs(array $raw): array
    {
        $result = [];
        foreach ($raw as $entry) {
            if (!is_string($entry)) {
                throw new \InvalidArgumentException('package management network config contains a non-string cidr');
            }
            $value = trim($entry);
            if ($value === '') {
                continue;
            }
            if (!self::validCidr($value)) {
                throw new \InvalidArgumentException('package management network config contains invalid cidr: ' . $value);
            }
            $result[] = $value;
        }

        return $result;
    }

    private static function validCidr(string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (preg_match('/\A[0-9]{1,3}\z/', $parts[1]) !== 1) {
            return false;
        }
        $bits = (int) $parts[1];
        $max = str_contains($parts[0], ':') ? 128 : 32;

        return $bits <= $max;
    }
}
