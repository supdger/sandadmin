<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Security\DatabaseLimitStore;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\UserService;

/** 平台后台账号登录、点选验证码、MFA 挑战与会话吊销。 */
final class LoginService
{
    private const CAPTCHA_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CAPTCHA_WIDTH = 300;
    private const CAPTCHA_HEIGHT = 160;
    private const CAPTCHA_COUNT = 3;
    private const CAPTCHA_TOLERANCE = 40;

    public function __construct(
        private readonly Connection $connection,
        private readonly UserService $users,
        private readonly MfaService $mfa,
    ) {
    }

    /** @return array{captchaId: string, imageDataUrl: string} */
    public function createCaptcha(string $ip): array
    {
        $this->assertCaptchaRate($ip, 'create', 30);
        $key = bin2hex(random_bytes(32));
        $centers = [];
        $chars = [];
        $usedX = [];
        for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
            $x = 0;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $x = random_int(50, self::CAPTCHA_WIDTH - 50);
                $clear = true;
                foreach ($usedX as $previous) {
                    if (abs($previous - $x) <= 70) {
                        $clear = false;
                        break;
                    }
                }
                if ($clear) {
                    break;
                }
            }
            $usedX[] = $x;
            $y = random_int(55, self::CAPTCHA_HEIGHT - 45);
            $centers[] = $x;
            $centers[] = $y;
            $chars[] = self::CAPTCHA_CHARS[random_int(0, strlen(self::CAPTCHA_CHARS) - 1)];
        }
        $dialect = SqlDialect::fromConnection($this->connection);
        $this->connection->executeStatement(
            'INSERT INTO sand_system_login_captcha (id, captcha_key, centers_json, expire_time)'
            . ' VALUES (:id, :key, ' . $dialect->jsonParameter(':centers') . ', CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(5, 'minute') . ')',
            [
                'id' => SnowflakeRuntime::next(),
                'key' => $key,
                'centers' => json_encode($centers, JSON_THROW_ON_ERROR),
            ],
        );

        return ['captchaId' => $key, 'imageDataUrl' => $this->captchaImage($chars, $centers)];
    }

    /** @param list<int> $points */
    public function verifyCaptcha(string $captchaId, array $points, string $ip): bool
    {
        $this->assertCaptchaRate($ip, 'verify', 60);
        if (preg_match('/\A[0-9a-f]{64}\z/', $captchaId) !== 1 || count($points) !== self::CAPTCHA_COUNT * 2) {
            return false;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, centers_json FROM sand_system_login_captcha'
            . ' WHERE captcha_key = :key AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['key' => $captchaId],
        );
        if (!is_array($row)) {
            return false;
        }
        $rawCenters = $row['centers_json'] ?? null;
        $centers = is_array($rawCenters) ? $rawCenters : (is_string($rawCenters) ? json_decode($rawCenters, true) : null);
        if (!is_array($centers) || count($centers) !== self::CAPTCHA_COUNT * 2) {
            return false;
        }
        $centerValues = [];
        foreach ($centers as $center) {
            if (!is_numeric($center)) {
                return false;
            }
            $centerValues[] = (int) $center;
        }
        foreach ($points as $point) {
            if ($point < 0 || $point > 1000) {
                return false;
            }
        }
        for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
            $dx = $points[$index * 2] - $centerValues[$index * 2];
            $dy = $points[$index * 2 + 1] - $centerValues[$index * 2 + 1];
            if (($dx * $dx) + ($dy * $dy) > self::CAPTCHA_TOLERANCE * self::CAPTCHA_TOLERANCE) {
                return false;
            }
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_login_captcha SET verified = true WHERE id = :id',
            ['id' => self::intValue($row['id'] ?? null)],
        );

        return true;
    }

    public function captchaRequired(string $username): bool
    {
        $account = $this->normalizedAccount($username);
        if ($account === '') {
            return false;
        }
        $subject = hash('sha256', 'login-guard|account|login:' . $account);
        $count = $this->connection->fetchOne(
            'SELECT failed_count FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
            ['kind' => 'account', 'hash' => $subject],
        );

        return is_numeric($count) && (int) $count >= 3;
    }

    /**
     * @param list<int>|null $captchaAnswer
     * @return array<string, mixed>
     */
    public function login(
        string $username,
        string $password,
        ?string $captchaId,
        ?array $captchaAnswer,
        ?string $mfaTicket,
        ?string $secondFactorCode,
        ?string $ip,
        ?string $device,
        ?string $userAgent,
    ): array {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
        }
        $requiresCaptcha = $this->captchaRequired($username);
        $captchaRow = null;
        if ($captchaId !== null && $captchaId !== '') {
            $captchaRow = $this->captchaRow($captchaId);
        }
        if ($requiresCaptcha && (!$this->captchaVerified($captchaRow) || $captchaAnswer === null)) {
            $this->writeLoginLog(null, $username, false, 'captcha_failed', $ip, $device, $userAgent);
            throw new AuthLoginException(4001, 'CAPTCHA_INVALID', ErrorText::detail('captcha_required'), ['captcha' => [ErrorText::detail('captcha_required_field')]]);
        }

        $user = $this->findUser($username);
        if ($user === null) {
            $this->consumeCaptcha($captchaRow);
            $this->writeLoginLog(null, $username, false, 'user_not_found', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
        }
        $userId = self::intValue($user['id'] ?? null);
        if (self::intValue($user['status'] ?? null) !== 1) {
            $this->consumeCaptcha($captchaRow);
            $this->writeLoginLog($userId, $username, false, 'disabled', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::detail('account_disabled'), ['username' => [ErrorText::detail('account_disabled')]], 403);
        }
        $hash = is_string($user['password_hash'] ?? null) ? $user['password_hash'] : '';
        if ($hash === '' || !password_verify($password, $hash)) {
            $this->consumeCaptcha($captchaRow);
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
        }

        $securityUser = $this->mfa->findUser($userId);
        $hasMfa = $securityUser !== null && $this->mfa->hasActiveCredential($userId);
        if ($hasMfa) {
            if ($mfaTicket === null || $mfaTicket === '' || $secondFactorCode === null || $secondFactorCode === '') {
                $ticket = $this->issueMfaTicket($userId);
                return [
                    'mfa_required' => true,
                    'mfa_ticket' => $ticket,
                    'available_methods' => ['totp', 'recovery_code'],
                    'must_change_password' => $this->truthy($user['must_change_password'] ?? null),
                ];
            }
            if (!$this->consumeMfaTicket($userId, $mfaTicket)) {
                $this->consumeCaptcha($captchaRow);
                $this->writeLoginLog($userId, $username, false, 'otp_expired', $ip, $device, $userAgent);
                throw new AuthLoginException(4002, 'MFA_CODE_INVALID', ErrorText::detail('mfa_login_ticket_expired'), ['code' => [ErrorText::detail('mfa_login_ticket_expired')]], 422);
            }
            if (!$this->mfa->verifySecondFactor($userId, $secondFactorCode)) {
                $this->consumeCaptcha($captchaRow);
                $this->writeLoginLog($userId, $username, false, 'otp_invalid', $ip, $device, $userAgent);
                throw new AuthLoginException(4002, 'MFA_CODE_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::MFA_CODE_INVALID), ['code' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::MFA_CODE_INVALID)]], 422);
            }
        }

        $this->consumeCaptcha($captchaRow);
        $verifiedVersion = self::intValue($user['authz_version'] ?? null);
        $token = bin2hex(random_bytes(32));
        $this->connection->transactional(function () use ($userId, $hash, $verifiedVersion, $token, $ip, $device, $username, $userAgent): void {
            $locked = $this->connection->fetchAssociative(
                'SELECT password_hash, status, authz_version FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                ['id' => $userId],
            );
            $lockedHash = is_array($locked) && is_string($locked['password_hash'] ?? null) ? $locked['password_hash'] : '';
            if (!is_array($locked)
                || $lockedHash === ''
                || !hash_equals($lockedHash, $hash)
                || self::intValue($locked['status'] ?? null) !== 1
                || self::intValue($locked['authz_version'] ?? null) !== $verifiedVersion) {
                throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
            }
            $this->users->issueSession($userId, $token, $ip, $device);
            $this->connection->executeStatement(
                'UPDATE sand_system_user SET last_login_time = CURRENT_TIMESTAMP WHERE id = :id',
                ['id' => $userId],
            );
            $this->writeLoginLog($userId, $username, true, null, $ip, $device, $userAgent);
        });

        return [
            'token_type' => 'Bearer',
            'expires_in' => SessionPolicy::absoluteSeconds(),
            'must_change_password' => $this->truthy($user['must_change_password'] ?? null),
            'session_token' => $token,
        ];
    }

    public function logout(string $token): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'logout\''
            . ' WHERE token_hash = :hash AND revoked_time IS NULL',
            ['hash' => hash('sha256', $token)],
        );
    }

    /** @return array<string, mixed>|null */
    private function findUser(string $username): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, phone, nickname, password_hash, status, must_change_password, authz_version'
            . ' FROM sand_system_user'
            . ' WHERE (lower(username) = lower(:account) OR phone = :account) AND delete_time IS NULL'
            . ' LIMIT 1',
            ['account' => $username],
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function captchaRow(?string $captchaId): ?array
    {
        if ($captchaId === null || preg_match('/\A[0-9a-f]{64}\z/', $captchaId) !== 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, verified FROM sand_system_login_captcha'
            . ' WHERE captcha_key = :key AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['key' => $captchaId],
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed>|null $row */
    private function captchaVerified(?array $row): bool
    {
        return is_array($row) && $this->truthy($row['verified'] ?? null);
    }

    /** @param array<string, mixed>|null $row */
    private function consumeCaptcha(?array $row): void
    {
        if (!is_array($row)) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_login_captcha SET consume_time = CURRENT_TIMESTAMP WHERE id = :id AND consume_time IS NULL',
            ['id' => self::intValue($row['id'] ?? null)],
        );
    }

    private function issueMfaTicket(int $userId): string
    {
        $ticket = bin2hex(random_bytes(32));
        $dialect = SqlDialect::fromConnection($this->connection);
        $this->connection->executeStatement(
            'INSERT INTO sand_system_mfa_login_ticket (id, user_id, ticket_hash, expire_time)'
            . ' VALUES (:id, :user, :hash, CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(10, 'minute') . ')',
            ['id' => SnowflakeRuntime::next(), 'user' => $userId, 'hash' => hash('sha256', $ticket)],
        );

        return $ticket;
    }

    private function consumeMfaTicket(int $userId, string $ticket): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $ticket) !== 1) {
            return false;
        }
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_mfa_login_ticket SET consume_time = CURRENT_TIMESTAMP'
            . ' WHERE user_id = :user AND ticket_hash = :hash AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['user' => $userId, 'hash' => hash('sha256', $ticket)],
        );

        return $changed === 1;
    }

    private function writeLoginLog(?int $userId, string $username, bool $succeeded, ?string $reason, ?string $ip, ?string $device, ?string $userAgent): void
    {
        $address = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $this->connection->executeStatement(
            'INSERT INTO sand_system_login_log (user_id, username_input, succeeded, reason, ip, location, device_label, user_agent)'
            . ' VALUES (:user, :username, :succeeded, :reason, :ip, :location, :device, :agent)',
            [
                'user' => $userId,
                'username' => mb_substr($username, 0, 64),
                'succeeded' => $succeeded,
                'reason' => $reason,
                'ip' => $address,
                'location' => ErrorText::detail('location_unknown'),
                'device' => mb_substr($device ?? '', 0, 64),
                'agent' => mb_substr($userAgent ?? '', 0, 512),
            ],
        );
    }

    private function assertCaptchaRate(string $ip, string $action, int $limit): void
    {
        $subject = trim($ip) !== '' ? trim($ip) : '0.0.0.0';
        $decision = (new DatabaseLimitStore($this->connection))->hit('ip', 'captcha|' . $action . '|' . $subject, $limit, 300);
        if (!$decision->allowed) {
            throw new AuthLoginException(4029, \Sandadmin\Contract\Generated\ErrorCodeRegistry::RATE_LIMITED, ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::RATE_LIMITED), [], 429);
        }
    }

    private function normalizedAccount(string $username): string
    {
        $account = trim($username);
        $account = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', $account) ?? $account;
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($account, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $account = $normalized;
            }
        }

        return mb_strtolower($account);
    }

    /**
     * @param list<string> $chars
     * @param list<int> $centers
     */
    private function captchaImage(array $chars, array $centers): string
    {
        $colors = ['rgb(22,93,255)', 'rgb(60,120,40)', 'rgb(180,80,40)', 'rgb(120,60,160)', 'rgb(30,30,30)'];
        $noise = '';
        for ($index = 0; $index < 14; $index++) {
            $noise .= '<circle cx="' . random_int(0, self::CAPTCHA_WIDTH) . '" cy="' . random_int(0, self::CAPTCHA_HEIGHT) . '" r="' . random_int(2, 6) . '" fill="rgb(200,205,215)"/>';
        }
        $glyphs = '';
        foreach ($chars as $index => $char) {
            $x = $centers[$index * 2];
            $y = $centers[$index * 2 + 1];
            $rotate = random_int(-20, 20);
            $color = $colors[$index % count($colors)];
            $glyphs .= '<text x="' . $x . '" y="' . ($y + 12) . '" text-anchor="middle" font-size="34" font-family="sans-serif" font-weight="600" fill="' . $color . '" transform="rotate(' . $rotate . ' ' . $x . ' ' . $y . ')">' . htmlspecialchars($char, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</text>';
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . self::CAPTCHA_WIDTH . '" height="' . self::CAPTCHA_HEIGHT . '"><rect width="' . self::CAPTCHA_WIDTH . '" height="' . self::CAPTCHA_HEIGHT . '" fill="rgb(247,248,250)"/>' . $noise . $glyphs . '</svg>';

        return 'data:image/svg+xml;utf8,' . rawurlencode($svg);
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
