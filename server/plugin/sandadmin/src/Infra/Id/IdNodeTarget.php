<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 权威登记库的物理身份；host/port 是部署批准的直连写主地址，不经过只读代理。 */
final readonly class IdNodeTarget
{
    public function __construct(
        public string $dialect,
        public string $serverId,
        public string $database,
        public string $schema,
        public string $host,
        public int $port,
    ) {
        if (!in_array($dialect, ['postgres', 'mysql'], true) || $serverId === '' || $database === '' || $schema === '' || $host === '' || $port < 1) {
            throw new \InvalidArgumentException('发号登记库目标身份不完整');
        }
    }

    /** 规范化比较键：只含身份字段，不含凭据。 */
    public function key(): string
    {
        return implode('|', [
            $this->dialect,
            strtolower($this->serverId),
            $this->database,
            $this->schema,
            strtolower($this->host),
            (string) $this->port,
        ]);
    }

    public function sameAs(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /** 控制证据绑定的物理目标摘要；不含口令，但包含部署批准的直连 host/port。 */
    public function digest(): string
    {
        return 'sha256:' . hash('sha256', $this->key());
    }

    /** @param array<mixed> $value 见证端 target 对象 */
    public static function fromArray(array $value): self
    {
        $dialect = $value['dialect'] ?? null;
        $serverId = $value['server_id'] ?? null;
        $database = $value['database'] ?? null;
        $schema = $value['schema'] ?? null;
        $host = $value['host'] ?? null;
        $port = $value['port'] ?? null;
        if (!is_string($dialect) || !is_string($serverId) || !is_string($database) || !is_string($schema) || !is_string($host)) {
            throw new \InvalidArgumentException('见证端目标身份字段缺失或类型非法');
        }
        if (is_string($port) && preg_match('/^\d+$/', $port) === 1) {
            $port = (int) $port;
        }
        if (!is_int($port)) {
            throw new \InvalidArgumentException('见证端目标端口类型非法');
        }

        return new self($dialect, $serverId, $database, $schema, $host, $port);
    }

    /** status 输出身份形状；host 只保留存在性，避免把内网拓扑散进终端日志。
     * @return array{dialect:string,server_id:string,database:string,schema:string,has_direct_endpoint:bool}
     */
    public function safeArray(): array
    {
        return [
            'dialect' => $this->dialect,
            'server_id' => $this->serverId,
            'database' => $this->database,
            'schema' => $this->schema,
            'has_direct_endpoint' => true,
        ];
    }

    /** @return array{dialect:string,server_id:string,database:string,schema:string,host:string,port:int} */
    public function toArray(): array
    {
        return [
            'dialect' => $this->dialect,
            'server_id' => $this->serverId,
            'database' => $this->database,
            'schema' => $this->schema,
            'host' => $this->host,
            'port' => $this->port,
        ];
    }
}
