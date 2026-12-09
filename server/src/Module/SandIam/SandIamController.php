<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

use support\Request;
use support\Response;

/**
 * SandIAM 独立 HTTP 入口。它只认 SandIAM RS256 令牌，
 * 不读取 sandadmin_session、不调用平台后台 AuthMiddleware 或权限守卫。
 */
final class SandIamController
{
    public function __construct(private readonly ?SandIamKernel $kernel = null)
    {
    }

    public function register(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $result = $this->runtime()->users->register(
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'login_name'),
                $this->stringField($body, 'password'),
                $this->optionalString($body, 'display_name') ?? $this->stringField($body, 'login_name'),
                $this->optionalString($body, 'email'),
                $this->optionalString($body, 'phone'),
            );

            return $this->success(201, $result);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function login(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $result = $this->runtime()->users->login(
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'client_id'),
                $this->stringField($body, 'login_name'),
                $this->stringField($body, 'password'),
            );

            return $this->success(200, $result);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function me(Request $request): Response
    {
        try {
            $authenticated = $this->runtime()->users->authenticateAccessToken($this->requireAuth($request));
            ScopePolicy::assertClaim($authenticated['claims'], ScopePolicy::PROFILE);

            return $this->success(200, ['user' => $this->scopedUser($authenticated['user'], $authenticated['claims'])]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function updateMe(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $profile = [];
            if (array_key_exists('display_name', $body)) {
                $displayName = $this->optionalString($body, 'display_name');
                if ($displayName === null) {
                    throw SandIamException::invalidRequest(ErrorText::detail('iam_display_name_required'));
                }
                $profile['display_name'] = $displayName;
            }
            if (array_key_exists('email', $body)) {
                $profile['email'] = $this->optionalString($body, 'email');
            }
            if (array_key_exists('phone', $body)) {
                $profile['phone'] = $this->optionalString($body, 'phone');
            }
            $token = $this->requireAuth($request);
            $authenticated = $this->runtime()->users->authenticateAccessToken($token);
            ScopePolicy::assertClaim($authenticated['claims'], ScopePolicy::USER_WRITE);
            $user = $this->runtime()->users->updateProfile($token, $profile);

            return $this->success(200, ['user' => $this->scopedUser($user, $authenticated['claims'])]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function freezeMe(Request $request): Response
    {
        try {
            $authenticated = $this->runtime()->users->authenticateAccessToken($this->requireAuth($request));
            ScopePolicy::assertClaim($authenticated['claims'], ScopePolicy::USER_FREEZE);
            $this->runtime()->users->freeze(IamSql::int($authenticated['user']['id']), ErrorText::detail('iam_self_freeze_reason'));

            return $this->success(200, ['frozen' => true]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function authorize(Request $request): Response
    {
        try {
            $input = $this->query($request);
            $result = $this->runtime()->oauth->authorize($input, $this->requireAuth($request));

            return $this->success(302, [], ['Location' => $result['redirect_uri']]);
        } catch (SandIamException $error) {
            if ($error->redirectUri !== null) {
                return $this->redirectFailure($error);
            }

            return $this->failure($error);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function token(Request $request): Response
    {
        try {
            $input = $this->body($request);
            $authorization = $request->header('authorization');
            if (is_string($authorization) && str_starts_with(strtolower($authorization), 'basic ')) {
                $decoded = base64_decode(trim(substr($authorization, 6)), true);
                if ($decoded !== false && str_contains($decoded, ':')) {
                    [$clientId, $secret] = explode(':', $decoded, 2);
                    $input['client_id'] = rawurldecode($clientId);
                    $input['client_secret'] = rawurldecode($secret);
                }
            }
            $result = $this->runtime()->oauth->token($input);

            return $this->success(200, $result, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function jwks(Request $request): Response
    {
        try {
            return $this->success(200, $this->runtime()->signingKeys->jwks(), ['Cache-Control' => 'public, max-age=300']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function discovery(Request $request): Response
    {
        try {
            $issuer = $this->runtime()->config->issuer;

            return $this->success(200, [
                'issuer' => $issuer,
                'authorization_endpoint' => $issuer . '/api/iam/v1/oauth/authorize',
                'token_endpoint' => $issuer . '/api/iam/v1/oauth/token',
                'jwks_uri' => $issuer . '/.well-known/jwks.json',
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            ], ['Cache-Control' => 'public, max-age=300']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     */
    private function success(int $status, array $body, array $headers = []): Response
    {
        $content = $body === [] && $status === 302 ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response(
            $status,
            array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers),
            $content,
        );
    }

    private function failure(\Throwable $error): Response
    {
        if ($error instanceof SandIamException) {
            return $this->deny($error->status, $error->oauthError, $error->getMessage());
        }
        error_log('SandIAM 请求失败 ' . $error::class . ': ' . $error->getMessage());

        return $this->deny(500, 'server_error', ErrorText::detail('iam_server_error'));
    }

    private function redirectFailure(SandIamException $error): Response
    {
        $redirectUri = $error->redirectUri;
        if ($redirectUri === null) {
            return $this->failure($error);
        }
        $query = ['error' => $error->oauthError];
        if ($error->state !== null) {
            $query['state'] = $error->state;
        }
        $separator = str_contains($redirectUri, '?') ? '&' : '?';

        return $this->success(302, [], [
            'Location' => $redirectUri . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        ]);
    }

    private function deny(int $status, string $error, string $message): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
            (string) json_encode(['error' => $error, 'error_description' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function requireAuth(Request $request): string
    {
        $header = $request->header('authorization');
        if (!is_string($header) || !str_starts_with(strtolower($header), 'bearer ')) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_missing'));
        }
        $token = trim(substr($header, 7));
        if ($token === '') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_token_missing'));
        }

        return $token;
    }

    private function runtime(): SandIamKernel
    {
        $kernel = $this->kernel ?? SandIamKernel::fromWebman();
        if (!$kernel instanceof SandIamKernel) {
            throw new \RuntimeException('SandIAM runtime is unavailable');
        }

        return $kernel;
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $claims
     * @return array<string,mixed>
     */
    private function scopedUser(array $user, array $claims): array
    {
        return [
            'id' => (string) IamSql::int($user['id']),
            'tenant_id' => (string) IamSql::int($user['tenant_id']),
            'login_name' => IamSql::str($user['login_name']),
            'display_name' => IamSql::str($user['display_name']),
            'email' => ScopePolicy::has($claims, ScopePolicy::EMAIL) && ($user['email'] ?? null) !== null
                ? IamSql::str($user['email'])
                : null,
            'phone' => ScopePolicy::has($claims, ScopePolicy::PHONE) && ($user['phone'] ?? null) !== null
                ? IamSql::str($user['phone'])
                : null,
            'state' => IamSql::str($user['state']),
        ];
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $this->stringKeys($posted);
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->stringKeys($decoded) : [];
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        $query = $request->get();

        return is_array($query) ? $this->stringKeys($query) : [];
    }

    /**
     * @param array<mixed> $raw
     * @return array<string,mixed>
     */
    private function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array<string,mixed> $body */
    private function optionalString(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_format_invalid', ['key' => $key]));
        }

        return trim($value);
    }

    /** @param array<string,mixed> $body */
    private function stringField(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_required', ['key' => $key]));
        }

        return trim($value);
    }
}
