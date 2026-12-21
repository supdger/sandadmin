<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Sandadmin\Application\Error\ErrorText;

/**
 * 安装与初始化目录布局，适配只读容器部署：
 * 宿主代码目录可只读，运行临时目录与持久化 .env 挂载在独立可写卷。
 */
final readonly class SetupLayout
{
    public const ENV_FILE_VAR = 'SANDADMIN_ENV_FILE';
    public const RUNTIME_DIR_VAR = 'SANDADMIN_RUNTIME_DIR';

    public string $serverRoot;

    public string $runtimeRoot;

    public string $envFile;

    public function __construct(
        string $serverRoot,
        ?string $runtimeRoot = null,
        ?string $envFile = null,
    ) {
        $normalizedRoot = rtrim($serverRoot, '/\\');
        if ($normalizedRoot === '') {
            throw new \InvalidArgumentException(ErrorText::detail('setup_server_root_required'));
        }
        $this->serverRoot = $normalizedRoot;

        $resolvedRuntime = $runtimeRoot !== null && trim($runtimeRoot) !== ''
            ? rtrim(trim($runtimeRoot), '/\\')
            : $normalizedRoot . '/runtime';
        $this->runtimeRoot = $resolvedRuntime;

        $resolvedEnv = $envFile !== null && trim($envFile) !== ''
            ? trim($envFile)
            : $normalizedRoot . '/.env';
        $this->envFile = $resolvedEnv;
    }

    public static function fromServerRoot(string $serverRoot): self
    {
        $runtimeDir = self::readEnvVar(self::RUNTIME_DIR_VAR);
        $envFile = self::readEnvVar(self::ENV_FILE_VAR);

        return new self(
            $serverRoot,
            $runtimeDir !== '' ? $runtimeDir : null,
            $envFile !== '' ? $envFile : null,
        );
    }

    public function isReadOnlyHost(): bool
    {
        return !is_writable($this->serverRoot);
    }

    public function isRuntimeWritable(): bool
    {
        if (is_dir($this->runtimeRoot)) {
            return is_writable($this->runtimeRoot);
        }

        return is_writable(dirname($this->runtimeRoot));
    }

    /** 原子替换 .env 需要在目标文件所在目录创建临时文件，必须检查目录写权限。 */
    public function isEnvWritable(): bool
    {
        $directory = dirname($this->envFile);
        if (is_dir($directory)) {
            return is_writable($directory);
        }

        return is_writable(dirname($directory));
    }

    public function canInitialize(): bool
    {
        return $this->isRuntimeWritable() && $this->isEnvWritable();
    }

    public function installLockPath(): string
    {
        return $this->runtimeRoot . '/install.lock';
    }

    public function installingLockPath(): string
    {
        return $this->runtimeRoot . '/installing.lock';
    }

    public function setupTokenPath(): string
    {
        return $this->runtimeRoot . '/setup.token';
    }

    private static function readEnvVar(string $name): string
    {
        $value = getenv($name);
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
        $super = $_ENV[$name] ?? null;

        return is_string($super) ? trim($super) : '';
    }
}
