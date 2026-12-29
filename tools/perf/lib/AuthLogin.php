<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

use RuntimeException;

/** 真实登录链压测夹具：验证码坐标只从专用测试库读取，不绕过服务端校验链。 */
final class AuthLogin
{
    /**
     * @param array<string,string> $writeHeaders
     * @return array{cookie:string,samples:list<array<string,mixed>>}
     */
    public static function login(string $baseUrl, DbProbe $probe, string $username, string $password, array $writeHeaders): array
    {
        $samples = [];
        $captcha = HttpClient::request('GET', $baseUrl . '/api/admin/v1/auth/captcha');
        $captchaBody = json_decode($captcha['body'], true);
        $captchaId = is_array($captchaBody) && is_array($captchaBody['data'] ?? null) && is_string($captchaBody['data']['captcha_id'] ?? null)
            ? $captchaBody['data']['captcha_id'] : '';
        $samples[] = HttpClient::sample('login_captcha_create', $captcha, HttpClient::envelopeOk($captcha) && $captchaId !== '');
        if ($captchaId === '') {
            throw new RuntimeException('验证码未签发');
        }
        $points = $probe->captchaPoints($captchaId);
        $verify = HttpClient::jsonRequest('POST', $baseUrl . '/api/admin/v1/auth/captcha/verify', [
            'captcha_id' => $captchaId,
            'points' => $points,
        ], $writeHeaders);
        $verifyBody = json_decode($verify['body'], true);
        $ticket = is_array($verifyBody) && is_array($verifyBody['data'] ?? null) && is_string($verifyBody['data']['login_ticket'] ?? null)
            ? $verifyBody['data']['login_ticket'] : '';
        $samples[] = HttpClient::sample('login_captcha_verify', $verify, HttpClient::envelopeOk($verify) && $ticket !== '');
        $login = HttpClient::jsonRequest('POST', $baseUrl . '/api/admin/v1/auth/login', [
            'username' => $username,
            'password' => $password,
            'login_ticket' => $ticket !== '' ? $ticket : $captchaId,
        ], $writeHeaders);
        $cookie = HttpClient::sessionCookie($login);
        $samples[] = HttpClient::sample('login_password', $login, HttpClient::envelopeOk($login) && $cookie !== null);
        if ($cookie === null) {
            throw new RuntimeException('会话 Cookie 未下发；body=' . substr($login['body'], 0, 240));
        }

        return ['cookie' => $cookie, 'samples' => $samples];
    }

    /** @return array<string,string> */
    public static function writeHeaders(string $baseUrl): array
    {
        return [
            'X-Requested-With' => 'XMLHttpRequest',
            'Origin' => $baseUrl,
        ];
    }
}
