<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * 平台对象存储端口。键以字符串边界传入便于与元数据表交互，
 * 实现方必须用 ObjectKey 校验并拒绝跨组织键；本地磁盘与
 * S3 兼容存储使用同一契约，业务不感知后端差异。
 */
interface SecureObjectStorage
{
    /** 为指定组织分配随机对象键并流式写入，返回完整键；未显式传组织时使用适配器绑定组织。 */
    public function write(mixed $stream, ?int $maxBytes = null, ?int $orgId = null): string;

    /** 写入调用方指定的组织内对象键；重复写入同一键由调用方状态机保证语义。 */
    public function put(string $key, mixed $stream, ?int $maxBytes = null): int;

    /**
     * 打开只读流；调用方负责关闭。
     *
     * @return resource
     */
    public function read(string $key): mixed;

    public function exists(string $key): bool;

    public function delete(string $key): void;

    /** 生成带过期时间与防篡改签名的临时下载 URL。 */
    public function temporaryUrl(string $key, \DateTimeImmutable $expiresAt): string;
}
