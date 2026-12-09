<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Domain\Http\OutboundResponse;

/** 出站 HTTP 替身：记录请求并按固定状态与响应体应答。 */
final class RecordingOutboundClient implements OutboundHttpClientInterface
{
    /** @var list<OutboundRequest> */
    private array $requests = [];

    public function __construct(
        private readonly int $status,
        private readonly string $body,
    ) {
    }

    public function request(OutboundRequest $request): OutboundResponse
    {
        $this->requests[] = $request;

        return new OutboundResponse($this->status, [], $this->body);
    }

    /** @return list<OutboundRequest> */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): OutboundRequest
    {
        $request = end($this->requests);
        if (!$request instanceof OutboundRequest) {
            throw new \RuntimeException('尚未记录出站请求');
        }

        return $request;
    }
}
