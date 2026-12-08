<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\IdWindowWitness;
use Sandadmin\Infra\Id\WitnessDomain;
use Sandadmin\Infra\Id\WitnessNode;
use Sandadmin\Infra\Id\WitnessRegistration;
use Sandadmin\Infra\Id\WitnessReserve;
use Sandadmin\Infra\Id\WitnessSeal;

/**
 * 文件持久化见证端夹具：每次调用都在 flock 内从独立文件重载状态并原子落盘，
 * 进程内对象销毁或业务库回档都不会带走见证水位。只用于集成测试。
 */
final class FileIdWindowWitness implements IdWindowWitness
{
    public function __construct(
        private readonly string $path,
        private readonly IdNodeTarget $target,
        private readonly string $domainKey = 'test-domain',
    ) {
    }

    public function readDomain(): WitnessDomain
    {
        return $this->call(static fn (FakeIdWindowWitness $witness): WitnessDomain => $witness->readDomain());
    }

    public function readNode(int $nodeId): WitnessNode
    {
        return $this->call(static fn (FakeIdWindowWitness $witness): WitnessNode => $witness->readNode($nodeId));
    }

    public function reserve(WitnessReserve $operation): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($operation): null {
            $witness->reserve($operation);

            return null;
        });
    }

    public function seal(WitnessSeal $operation): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($operation): null {
            $witness->seal($operation);

            return null;
        });
    }

    public function authorizeRegistration(WitnessRegistration $registration): string
    {
        return $this->call(static fn (FakeIdWindowWitness $witness): string => $witness->authorizeRegistration($registration));
    }

    public function attestProduction(string $evidence, WitnessRegistration $registration): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($evidence, $registration): null {
            $witness->attestProduction($evidence, $registration);

            return null;
        });
    }

    public function authorizeRecovery(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target): string
    {
        return $this->call(
            static fn (FakeIdWindowWitness $witness): string => $witness->authorizeRecovery($evidence, $expectedGeneration, $untilByNode, $target),
        );
    }

    public function register(WitnessRegistration $registration): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($registration): null {
            $witness->register($registration);

            return null;
        });
    }

    public function freeze(string $evidence, int $expectedGeneration): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($evidence, $expectedGeneration): null {
            $witness->freeze($evidence, $expectedGeneration);

            return null;
        });
    }

    public function recover(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target, string $authorizationToken = ''): void
    {
        $this->call(static function (FakeIdWindowWitness $witness) use ($evidence, $expectedGeneration, $untilByNode, $target, $authorizationToken): null {
            $witness->recover($evidence, $expectedGeneration, $untilByNode, $target, $authorizationToken);

            return null;
        });
    }

    /**
     * @template T
     * @param callable(FakeIdWindowWitness): T $operation
     * @return T
     */
    private function call(callable $operation): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('见证夹具目录创建失败');
        }
        $handle = fopen($this->path . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('见证夹具锁打开失败');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('见证夹具加锁失败');
            }
            $witness = $this->load();
            try {
                return $operation($witness);
            } finally {
                $this->store($witness);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function load(): FakeIdWindowWitness
    {
        if (!is_file($this->path)) {
            return new FakeIdWindowWitness($this->target, $this->domainKey);
        }
        $serialized = file_get_contents($this->path);
        if (!is_string($serialized) || $serialized === '') {
            throw new \RuntimeException('见证夹具状态读取失败');
        }
        $witness = unserialize($serialized, ['allowed_classes' => true]);
        if (!$witness instanceof FakeIdWindowWitness) {
            throw new \RuntimeException('见证夹具状态形状非法');
        }

        return $witness;
    }

    private function store(FakeIdWindowWitness $witness): void
    {
        $temporary = $this->path . '.tmp';
        $bytes = file_put_contents($temporary, serialize($witness), LOCK_EX);
        if ($bytes === false || !rename($temporary, $this->path)) {
            throw new \RuntimeException('见证夹具状态落盘失败');
        }
    }
}
