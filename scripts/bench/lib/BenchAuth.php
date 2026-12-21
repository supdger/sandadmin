<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminBench;

use RuntimeException;

final class BenchAuth
{
    /**
     * 测试验证码答案只从一次性 Docker 测试库读取，不绕过产品验证码校验链。
     *
     * @param array<string,string> $writeHeaders
     * @return array{cookie:string,samples:list<array<string,mixed>>,captcha_shape:array{rows:int,distinct_ids:int,max_id:int|null}}
     */
    public static function login(string $baseUrl, BenchDbProbe $probe, string $username, string $password, array $writeHeaders): array
    {
        $samples = [];
        $captcha = BenchHttp::request('GET', $baseUrl . '/api/admin/v1/auth/captcha');
        $captchaBody = json_decode($captcha['body'], true);
        $captchaId = is_array($captchaBody) && is_array($captchaBody['data'] ?? null) && is_string($captchaBody['data']['captcha_id'] ?? null)
            ? $captchaBody['data']['captcha_id'] : '';
        $samples[] = BenchHttp::sample('login_captcha_create', $captcha, BenchHttp::envelopeOk($captcha) && $captchaId !== '');
        if ($captchaId === '') {
            throw new RuntimeException('验证码未签发');
        }
        $points = $probe->captchaPoints($captchaId);
        $captchaShape = $probe->idShape('sand_system_login_captcha');
        $verify = BenchHttp::jsonRequest('POST', $baseUrl . '/api/admin/v1/auth/captcha/verify', [
            'captcha_id' => $captchaId,
            'points' => $points,
        ], $writeHeaders);
        $verifyBody = json_decode($verify['body'], true);
        $ticket = is_array($verifyBody) && is_array($verifyBody['data'] ?? null) && is_string($verifyBody['data']['login_ticket'] ?? null)
            ? $verifyBody['data']['login_ticket'] : '';
        $samples[] = BenchHttp::sample('login_captcha_verify', $verify, BenchHttp::envelopeOk($verify) && $ticket !== '');
        $login = BenchHttp::jsonRequest('POST', $baseUrl . '/api/admin/v1/auth/login', [
            'username' => $username,
            'password' => $password,
            'login_ticket' => $ticket !== '' ? $ticket : $captchaId,
        ], $writeHeaders);
        $cookie = BenchHttp::sessionCookie($login);
        $samples[] = BenchHttp::sample('login_password', $login, BenchHttp::envelopeOk($login) && $cookie !== null);
        if ($cookie === null) {
            throw new RuntimeException('会话 Cookie 未下发；body=' . substr($login['body'], 0, 240));
        }

        return ['cookie' => $cookie, 'samples' => $samples, 'captcha_shape' => $captchaShape];
    }
}
