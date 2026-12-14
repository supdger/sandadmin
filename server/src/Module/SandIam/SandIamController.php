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
            $bearer = $this->optionalBearer($request);
            if ($bearer !== null) {
                $result = $this->runtime()->oauth->authorize($input, $bearer);

                return $this->success(302, [], ['Location' => $result['redirect_uri']]);
            }
            $portalToken = $this->portalToken($request);
            if ($portalToken === null) {
                $silent = $this->runtime()->oauth->buildInteractionRedirect($input, 'login_required');
                if ($silent !== null) {
                    return $this->success(302, [], ['Location' => $silent]);
                }

                return $this->success(302, [], ['Location' => '/portal/login?next=' . rawurlencode($request->uri())]);
            }
            try {
                $identity = $this->requireAuthPortal($request);
            } catch (SandIamException $error) {
                if ($error->status !== 401) {
                    throw $error;
                }
                $silent = $this->runtime()->oauth->buildInteractionRedirect($input, 'login_required');
                if ($silent !== null) {
                    return $this->success(302, [], ['Location' => $silent]);
                }
                $response = $this->success(302, [], ['Location' => '/portal/login?next=' . rawurlencode($request->uri())]);

                return $response->withHeader('Set-Cookie', $this->portalCookie('', 0));
            }
            $result = $this->runtime()->oauth->authorizePortal(
                $input,
                $identity['user'],
                IamSql::str($identity['session']['auth_time']),
            );

            return $this->success(302, [], ['Location' => $result['redirect_uri']]);
        } catch (SandIamException $error) {
            if ($error->oauthError === 'consent_required') {
                if (($input['prompt'] ?? null) === 'none' && $error->redirectUri !== null) {
                    return $this->redirectFailure($error);
                }
                $query = $request->queryString();

                return $this->success(302, [], ['Location' => '/portal/authorize' . ($query === '' ? '' : '?' . $query)]);
            }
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
            $this->applyBasicClient($request, $input);
            $result = $this->runtime()->oauth->token($input);

            return $this->success(200, $result, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }


    public function portalLogin(Request $request): Response
    {
        try {
            $this->assertPortalCsrf($request);
            $body = $this->body($request);
            $result = $this->runtime()->portalSessions->login(
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'login_name'),
                $this->stringField($body, 'password'),
            );
            $response = $this->success(200, [
                'user' => $this->portalUser($result['user'], $result['tenant']),
                'expires_in' => 43200,
            ], ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);

            return $response->withHeader('Set-Cookie', $this->portalCookie($result['session_token'], 43200));
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function logout(Request $request): Response
    {
        try {
            $token = $this->portalToken($request);
            if ($token !== null) {
                $this->assertPortalCsrf($request);
                $this->runtime()->portalSessions->logout($token);
            }
            $response = $this->success(200, ['logged_out' => true], ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);

            return $response->withHeader('Set-Cookie', $this->portalCookie('', 0));
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function passwordResetRequest(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $this->runtime()->users->requestPasswordReset(
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'login_name'),
            );

            return $this->success(200, ['accepted' => true], ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function passwordResetConfirm(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $this->runtime()->users->resetPassword(
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'login_name'),
                $this->stringField($body, 'reset_token'),
                $this->stringField($body, 'password'),
            );

            return $this->success(200, ['reset' => true], ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function securityCenter(Request $request): Response
    {
        try {
            $identity = $this->requireAuthPortal($request);
            $result = $this->runtime()->portalSessions->securityCenter(
                IamSql::int($identity['user']['id']),
                IamSql::int($identity['session']['id']),
            );
            $result['user'] = $this->portalUser($identity['user'], $identity['tenant']);

            return $this->success(200, $result);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function offlineSession(Request $request, string $session_id): Response
    {
        try {
            $this->assertPortalCsrf($request);
            $identity = $this->requireAuthPortal($request);
            $this->runtime()->portalSessions->offlineSession(
                IamSql::int($identity['user']['id']),
                IamSql::int($session_id),
            );

            return $this->success(200, ['offline' => true]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function revokeConsent(Request $request, string $consent_id): Response
    {
        try {
            $this->assertPortalCsrf($request);
            $identity = $this->requireAuthPortal($request);
            $this->runtime()->portalSessions->revokeConsent(
                IamSql::int($identity['user']['id']),
                IamSql::int($consent_id),
            );

            return $this->success(200, ['revoked' => true]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function consentStatus(Request $request): Response
    {
        try {
            $identity = $this->requireAuthPortal($request);
            $status = $this->runtime()->oauth->consentStatus($this->query($request), $identity['user']);

            return $this->success(200, $status);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function approveConsent(Request $request): Response
    {
        try {
            $this->assertPortalCsrf($request);
            $identity = $this->requireAuthPortal($request);
            $this->runtime()->oauth->approveConsent($this->body($request), $identity['user']);

            return $this->success(200, ['approved' => true]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function userinfo(Request $request): Response
    {
        try {
            $result = $this->runtime()->oauth->userinfo($this->requireAuth($request));

            return $this->success(200, $result, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (SandIamException $error) {
            if ($error->status === 401) {
                $challenge = 'Bearer realm="sandiam"';
                if ($error->oauthError === 'invalid_token') {
                    $challenge .= ', error="invalid_token"';
                }

                return $this->failure($error, ['WWW-Authenticate' => $challenge]);
            }

            return $this->failure($error);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function revoke(Request $request): Response
    {
        try {
            $input = $this->body($request);
            $this->applyBasicClient($request, $input);
            $this->runtime()->oauth->revoke($input);

            return new Response(200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], '');
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function introspect(Request $request): Response
    {
        try {
            $input = $this->body($request);
            $this->applyBasicClient($request, $input);
            $result = $this->runtime()->oauth->introspect($input);

            return $this->success(200, $result, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function clientsIndex(Request $request): Response
    {
        try {
            return $this->success(200, ['clients' => $this->runtime()->clients->list($this->requireAuth($request))]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function clientsCreate(Request $request): Response
    {
        try {
            $body = $this->body($request);
            $result = $this->runtime()->clients->create(
                $this->requireAuth($request),
                $this->stringField($body, 'tenant_code'),
                $this->stringField($body, 'name'),
                $this->stringListField($body, 'redirect_uris'),
                ($body['public_client'] ?? false) === true,
                array_key_exists('allowed_scopes', $body) ? $this->stringListField($body, 'allowed_scopes') : null,
            );
            $application = $this->publicApplication($result['application']);

            return $this->success(201, ['client' => $application, 'client_secret' => $result['client_secret']]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function clientsUpdate(Request $request, string $client_id): Response
    {
        try {
            $body = $this->body($request);
            $client = $this->runtime()->clients->update(
                $this->requireAuth($request),
                $client_id,
                $this->stringField($body, 'name'),
                $this->stringListField($body, 'redirect_uris'),
                $this->stringListField($body, 'allowed_scopes'),
            );

            return $this->success(200, ['client' => $client]);
        } catch (\Throwable $error) {
            return $this->failure($error);
        }
    }

    public function clientsRotateSecret(Request $request, string $client_id): Response
    {
        try {
            $result = $this->runtime()->clients->rotateSecret($this->requireAuth($request), $client_id);

            return $this->success(200, $result);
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
                'userinfo_endpoint' => $issuer . '/api/iam/v1/oauth/userinfo',
                'revocation_endpoint' => $issuer . '/api/iam/v1/oauth/revoke',
                'introspection_endpoint' => $issuer . '/api/iam/v1/oauth/introspect',
                'jwks_uri' => $issuer . '/.well-known/jwks.json',
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
                'scopes_supported' => ScopePolicy::SUPPORTED_SCOPES,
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

    /** @param array<string,string> $headers */
    private function failure(\Throwable $error, array $headers = []): Response
    {
        if ($error instanceof SandIamException) {
            return $this->deny($error->status, $error->oauthError, $error->getMessage(), $headers);
        }
        error_log('SandIAM 请求失败 ' . $error::class . ': ' . $error->getMessage());

        return $this->deny(500, 'server_error', ErrorText::detail('iam_server_error'), $headers);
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

    /** @param array<string,string> $headers */
    private function deny(int $status, string $error, string $message, array $headers = []): Response
    {
        return new Response(
            $status,
            array_merge(['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], $headers),
            (string) json_encode(['error' => $error, 'error_description' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }


    private function optionalBearer(Request $request): ?string
    {
        $header = $request->header('authorization');
        if (!is_string($header) || !str_starts_with(strtolower($header), 'bearer ')) {
            return null;
        }
        $token = trim(substr($header, 7));

        return $token === '' ? null : $token;
    }

    private function portalToken(Request $request): ?string
    {
        $token = $request->cookie(PortalSessionService::COOKIE_NAME);
        if (!is_string($token) || trim($token) === '') {
            return null;
        }

        return trim($token);
    }

    /** @return array{user:array<string,mixed>,tenant:array<string,mixed>,session:array<string,mixed>} */
    private function requireAuthPortal(Request $request): array
    {
        $token = $this->portalToken($request);
        if ($token === null) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }

        return $this->runtime()->portalSessions->authenticate($token);
    }

    private function assertPortalCsrf(Request $request): void
    {
        if ($request->header('x-sandiam-portal') !== '1') {
            throw SandIamException::forbidden(ErrorText::detail('iam_portal_csrf_invalid'));
        }
    }

    private function portalCookie(string $token, int $maxAge): string
    {
        $parts = [
            PortalSessionService::COOKIE_NAME . '=' . rawurlencode($token),
            'Path=/',
            'Max-Age=' . $maxAge,
            'HttpOnly',
            'Secure',
            'SameSite=Lax',
        ];

        return implode('; ', $parts);
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $tenant
     * @return array<string,mixed>
     */
    private function portalUser(array $user, array $tenant): array
    {
        $result = $this->publicUser($user);
        $result['tenant_code'] = IamSql::str($tenant['code']);

        return $result;
    }

    /** @param array<string,mixed> $input */
    private function applyBasicClient(Request $request, array &$input): void
    {
        $authorization = $request->header('authorization');
        if (!is_string($authorization) || !str_starts_with(strtolower($authorization), 'basic ')) {
            return;
        }
        $decoded = base64_decode(trim(substr($authorization, 6)), true);
        if ($decoded !== false && str_contains($decoded, ':')) {
            [$clientId, $secret] = explode(':', $decoded, 2);
            $input['client_id'] = rawurldecode($clientId);
            $input['client_secret'] = rawurldecode($secret);
        }
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function publicUser(array $user): array
    {
        return [
            'id' => (string) IamSql::int($user['id']),
            'tenant_id' => (string) IamSql::int($user['tenant_id']),
            'login_name' => IamSql::str($user['login_name']),
            'display_name' => IamSql::str($user['display_name']),
            'email' => ($user['email'] ?? null) === null ? null : IamSql::str($user['email']),
            'phone' => ($user['phone'] ?? null) === null ? null : IamSql::str($user['phone']),
            'state' => IamSql::str($user['state']),
        ];
    }

    /**
     * @param array<string,mixed> $application
     * @return array<string,mixed>
     */
    private function publicApplication(array $application): array
    {
        $redirectUris = json_decode(IamSql::str($application['redirect_uris']), true);
        if (!is_array($redirectUris)) {
            $redirectUris = [];
        }

        return [
            'client_id' => IamSql::str($application['client_id']),
            'name' => IamSql::str($application['name']),
            'redirect_uris' => $redirectUris,
            'allowed_scopes' => ScopePolicy::applicationScopes($application),
            'must_pkce' => IamSql::bool($application['must_pkce']),
            'status' => IamSql::int($application['status']),
            'version' => IamSql::int($application['version']),
        ];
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


    /**
     * @param array<string,mixed> $body
     * @return list<string>
     */
    private function stringListField(array $body, string $key): array
    {
        $value = $body[$key] ?? null;
        if (!is_array($value)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_field_required', ['key' => $key]));
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw SandIamException::invalidRequest(ErrorText::detail('iam_field_format_invalid', ['key' => $key]));
            }
            $result[] = trim($item);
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
