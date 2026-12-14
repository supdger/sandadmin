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
        $positions = [];
        for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
            $positions[] = ['x' => $centers[$index * 2], 'y' => $centers[$index * 2 + 1], 'char' => $chars[$index]];
        }
        usort($positions, static fn (array $left, array $right): int => $left['x'] <=> $right['x']);
        $centers = [];
        $chars = [];
        foreach ($positions as $position) {
            $centers[] = $position['x'];
            $centers[] = $position['y'];
            $chars[] = $position['char'];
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
        $passed = is_array($centers) && count($centers) === self::CAPTCHA_COUNT * 2;
        $centerValues = [];
        if ($passed) {
            foreach ($centers as $center) {
                if (!is_numeric($center)) {
                    $passed = false;
                    break;
                }
                $centerValues[] = (int) $center;
            }
        }
        if ($passed) {
            foreach ($points as $point) {
                if ($point < 0 || $point > 1000) {
                    $passed = false;
                    break;
                }
            }
        }
        if ($passed) {
            for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
                $dx = $points[$index * 2] - $centerValues[$index * 2];
                $dy = $points[$index * 2 + 1] - $centerValues[$index * 2 + 1];
                if (($dx * $dx) + ($dy * $dy) > self::CAPTCHA_TOLERANCE * self::CAPTCHA_TOLERANCE) {
                    $passed = false;
                    break;
                }
            }
        }
        // 核验请求本身就原子作废挑战：对、错、并发抢答都只允许第一次生效。
        $dialect = SqlDialect::fromConnection($this->connection);
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_login_captcha SET verified = :verified, consume_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['verified' => $dialect->booleanValue($passed), 'id' => self::intValue($row['id'] ?? null)],
        );

        return $changed === 1 && $passed;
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
        $hasMfaPayload = is_string($mfaTicket) && $mfaTicket !== '' && is_string($secondFactorCode) && $secondFactorCode !== '';
        $mfaTicketUserId = null;
        if ($hasMfaPayload) {
            // MFA 票据本身就是“密码与验证码已过”的短时效凭据；无论第二因子对错，
            // 先原子作废，后续请求不能拿同一张票反复试码。
            $mfaTicketUserId = $this->consumeMfaTicket($mfaTicket);
            if ($mfaTicketUserId === null) {
                $this->writeLoginLog(null, $username, false, 'otp_expired', $ip, $device, $userAgent);
                throw new AuthLoginException(4002, 'MFA_CODE_INVALID', ErrorText::detail('mfa_login_ticket_expired'), ['code' => [ErrorText::detail('mfa_login_ticket_expired')]], 422);
            }
        }
        $requiresCaptcha = $this->captchaRequired($username);
        // captcha_key 通过核验后就是一次性 login_ticket：密码校验前先删除，
        // 无论密码、MFA 成败都不能重用。captchaAnswer 只是旧客户端兼容字段，不参与信任判定。
        $captchaTicketValid = $this->consumeCaptchaTicket($captchaId);
        if ($requiresCaptcha && !$captchaTicketValid && $mfaTicketUserId === null) {
            $this->writeLoginLog(null, $username, false, 'captcha_failed', $ip, $device, $userAgent);
            throw new AuthLoginException(4001, 'CAPTCHA_INVALID', ErrorText::detail('captcha_required'), ['captcha' => [ErrorText::detail('captcha_required_field')]]);
        }

        $user = $this->findUser($username);
        if ($user === null) {
            $this->writeLoginLog(null, $username, false, 'user_not_found', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
        }
        $userId = self::intValue($user['id'] ?? null);
        if (self::intValue($user['status'] ?? null) !== 1) {
            $this->writeLoginLog($userId, $username, false, 'disabled', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::detail('account_disabled'), ['username' => [ErrorText::detail('account_disabled')]], 403);
        }
        $hash = is_string($user['password_hash'] ?? null) ? $user['password_hash'] : '';
        if ($hash === '' || !password_verify($password, $hash)) {
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw new AuthLoginException(4002, 'CREDENTIAL_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID), ['password' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::CREDENTIAL_INVALID)]]);
        }

        $securityUser = $this->mfa->findUser($userId);
        $hasMfa = $securityUser !== null && $this->mfa->hasActiveCredential($userId);
        if ($hasMfa) {
            if (!$hasMfaPayload) {
                $ticket = $this->issueMfaTicket($userId);
                return [
                    'mfa_required' => true,
                    'mfa_ticket' => $ticket,
                    'available_methods' => ['totp', 'recovery_code'],
                    'must_change_password' => $this->truthy($user['must_change_password'] ?? null),
                ];
            }
            if ($mfaTicketUserId !== $userId) {
                $this->writeLoginLog($userId, $username, false, 'otp_expired', $ip, $device, $userAgent);
                throw new AuthLoginException(4002, 'MFA_CODE_INVALID', ErrorText::detail('mfa_login_ticket_expired'), ['code' => [ErrorText::detail('mfa_login_ticket_expired')]], 422);
            }
            if (!$this->mfa->verifySecondFactor($userId, $secondFactorCode)) {
                $this->writeLoginLog($userId, $username, false, 'otp_invalid', $ip, $device, $userAgent);
                throw new AuthLoginException(4002, 'MFA_CODE_INVALID', ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::MFA_CODE_INVALID), ['code' => [ErrorText::forCode(\Sandadmin\Contract\Generated\ErrorCodeRegistry::MFA_CODE_INVALID)]], 422);
            }
        }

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

    private function consumeMfaTicket(string $ticket): ?int
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $ticket) !== 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, user_id FROM sand_system_mfa_login_ticket'
            . ' WHERE ticket_hash = :hash AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['hash' => hash('sha256', $ticket)],
        );
        if (!is_array($row)) {
            return null;
        }
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_mfa_login_ticket SET consume_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['id' => self::intValue($row['id'] ?? null)],
        );
        if ($changed !== 1) {
            return null;
        }
        $userId = self::intValue($row['user_id'] ?? null);

        return $userId > 0 ? $userId : null;
    }

    private function consumeCaptchaTicket(?string $captchaId): bool
    {
        if (!is_string($captchaId) || preg_match('/\A[0-9a-f]{64}\z/', $captchaId) !== 1) {
            return false;
        }

        return $this->connection->executeStatement(
            'DELETE FROM sand_system_login_captcha'
            . ' WHERE captcha_key = :key AND verified = true AND consume_time IS NOT NULL AND expire_time > CURRENT_TIMESTAMP',
            ['key' => $captchaId],
        ) === 1;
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
                'succeeded' => SqlDialect::fromConnection($this->connection)->booleanValue($succeeded),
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
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            throw new \RuntimeException('captcha_gd_unavailable');
        }
        $image = imagecreatetruecolor(self::CAPTCHA_WIDTH, self::CAPTCHA_HEIGHT);
        if ($image === false) {
            throw new \RuntimeException('captcha_image_unavailable');
        }
        $background = imagecolorallocate($image, 247, 248, 250);
        $noiseColor = imagecolorallocate($image, 200, 205, 215);
        if ($background === false || $noiseColor === false) {
            imagedestroy($image);
            throw new \RuntimeException('captcha_image_unavailable');
        }
        imagefill($image, 0, 0, $background);
        for ($index = 0; $index < 14; $index++) {
            imageellipse(
                $image,
                random_int(0, self::CAPTCHA_WIDTH),
                random_int(0, self::CAPTCHA_HEIGHT),
                random_int(4, 12),
                random_int(4, 12),
                $noiseColor,
            );
        }
        for ($index = 0; $index < 6; $index++) {
            imageline(
                $image,
                random_int(0, self::CAPTCHA_WIDTH),
                random_int(0, self::CAPTCHA_HEIGHT),
                random_int(0, self::CAPTCHA_WIDTH),
                random_int(0, self::CAPTCHA_HEIGHT),
                $noiseColor,
            );
        }
        $palette = [
            [22, 93, 255],
            [60, 120, 40],
            [180, 80, 40],
            [120, 60, 160],
            [30, 30, 30],
        ];
        foreach ($chars as $index => $char) {
            [$red, $green, $blue] = $palette[$index % count($palette)];
            $color = imagecolorallocate($image, $red, $green, $blue);
            if ($color === false) {
                imagedestroy($image);
                throw new \RuntimeException('captcha_image_unavailable');
            }
            $font = $this->captchaFont();
            $size = 28;
            $rotate = random_int(-20, 20);
            $box = imagettfbbox($size, $rotate, $font, $char);
            if (!is_array($box)) {
                imagedestroy($image);
                throw new \RuntimeException('captcha_image_unavailable');
            }
            $xs = [];
            $ys = [];
            foreach ([0, 2, 4, 6] as $offset) {
                $value = $box[$offset] ?? null;
                if (!is_numeric($value)) {
                    imagedestroy($image);
                    throw new \RuntimeException('captcha_image_unavailable');
                }
                $xs[] = (float) $value;
            }
            foreach ([1, 3, 5, 7] as $offset) {
                $value = $box[$offset] ?? null;
                if (!is_numeric($value)) {
                    imagedestroy($image);
                    throw new \RuntimeException('captcha_image_unavailable');
                }
                $ys[] = (float) $value;
            }
            $minX = min($xs);
            $maxX = max($xs);
            $minY = min($ys);
            $maxY = max($ys);
            $x = $centers[$index * 2];
            $y = $centers[$index * 2 + 1];
            $textX = (int) round($x - (($minX + $maxX) / 2));
            $textY = (int) round($y - (($minY + $maxY) / 2));
            imagettftext($image, $size, $rotate, $textX, $textY, $color, $font, $char);
        }
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        if (!is_string($png) || $png === '') {
            throw new \RuntimeException('captcha_image_unavailable');
        }

        return 'data:image/png;base64,' . base64_encode($png);
    }

    private function captchaFont(): string
    {
        $font = dirname(__DIR__, 3) . '/vendor/webman/captcha/src/Font/captcha' . random_int(0, 4) . '.ttf';
        if (!is_file($font)) {
            throw new \RuntimeException('captcha_font_unavailable');
        }

        return $font;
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
