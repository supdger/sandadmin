<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\RequestBody;
use Webman\Http\Request;

final class RequestBodyTest extends TestCase
{
    public function testParsesJsonWithoutVendorPostCache(): void
    {
        $body = json_encode(['account' => 'admin', 'second_factor' => ['code' => 'x']], JSON_THROW_ON_ERROR);
        $request = new Request("POST /x HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\n\r\n" . $body);

        self::assertSame(['account' => 'admin', 'second_factor' => ['code' => 'x']], RequestBody::parse($request));
    }

    public function testParsesFormBody(): void
    {
        $request = new Request("POST /x HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/x-www-form-urlencoded\r\n\r\naccount=admin");

        self::assertSame(['account' => 'admin'], RequestBody::parse($request));
    }

    public function testBadJsonIsEmptyInput(): void
    {
        $request = new Request("POST /x HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\n\r\n{bad");

        self::assertSame([], RequestBody::parse($request));
    }
}
