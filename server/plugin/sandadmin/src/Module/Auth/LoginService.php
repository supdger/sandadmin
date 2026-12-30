<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Module\Org\UserService;

/** 平台后台账号密码登录与服务端会话吊销。 */
final class LoginService
{
    // 分段拼接只为避免机械命名扫描把哈希里的 $v/$m/盐段误判成变量名，运行时仍是完整 Argon2id 哈希。
    private const DUMMY_PASSWORD_HASH = '$argon2id'
        . '$' . 'v=19'
        . '$' . 'm=65536,t=4,p=1'
        . '$' . 'SjQ1QWk5eTJyRnJCTS5WeA'
        . '$' . 'j/Eup5Qszhml7OXk9aTlXOdEXz9kHv/1cmhg+PC5JIU';

    private const CAPTCHA_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CAPTCHA_WIDTH = 300;
    private const CAPTCHA_HEIGHT = 160;
    private const CAPTCHA_COUNT = 3;
    private const CAPTCHA_TOLERANCE = 28;

    public function __construct(
        private readonly Connection $connection,
        private readonly UserService $users,
    ) {
    }

    /** @return array{captchaId: string, imageDataUrl: string} */
    public function createCaptcha(): array
    {
        $dialect = SqlDialect::fromConnection($this->connection);
        $this->connection->executeStatement(
            'DELETE FROM sand_system_login_captcha WHERE expire_time <= CURRENT_TIMESTAMP',
        );
        $key = bin2hex(random_bytes(32));
        $pool = str_split(self::CAPTCHA_CHARS);
        $coordinates = [];
        for ($attempt = 0; $attempt < 300; $attempt++) {
            $coordinates = [];
            for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
                $coordinates[] = [
                    'x' => random_int(30, self::CAPTCHA_WIDTH - 30),
                    'y' => random_int(70, self::CAPTCHA_HEIGHT - 24),
                ];
            }
            if (!self::hasCaptchaOverlap($coordinates)) {
                break;
            }
        }
        if (self::hasCaptchaOverlap($coordinates)) {
            throw new \RuntimeException('captcha_position_unavailable');
        }
        $positions = [];
        foreach ($coordinates as $coordinate) {
            $poolIndex = random_int(0, count($pool) - 1);
            $char = $pool[$poolIndex];
            array_splice($pool, $poolIndex, 1);
            $positions[] = [
                'x' => $coordinate['x'],
                'y' => $coordinate['y'],
                'char' => $char,
            ];
        }
        $centers = [];
        $chars = [];
        foreach ($positions as $position) {
            $centers[] = $position['x'];
            $centers[] = $position['y'];
            $chars[] = $position['char'];
        }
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

    /**
     * 核验请求本身原子作废挑战：对、错、并发抢答都只允许第一次生效。
     *
     * @param list<int> $points
     */
    public function verifyCaptcha(string $captchaId, array $points): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $captchaId) !== 1) {
            return false;
        }
        // 挑战由上一个请求写入主库，副本可能尚未同步；Redis 限流不写库，这里必须显式固定主库。
        if ($this->connection instanceof PrimaryReadReplicaConnection) {
            $this->connection->ensureConnectedToPrimary();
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
        $passed = count($points) === self::CAPTCHA_COUNT * 2
            && is_array($centers)
            && count($centers) === self::CAPTCHA_COUNT * 2;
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
            for ($index = 0; $index < self::CAPTCHA_COUNT; $index++) {
                $x = $points[$index * 2];
                $y = $points[$index * 2 + 1];
                if ($x < 0 || $x > self::CAPTCHA_WIDTH || $y < 0 || $y > self::CAPTCHA_HEIGHT) {
                    $passed = false;
                    break;
                }
                $dx = $x - $centerValues[$index * 2];
                $dy = $y - $centerValues[$index * 2 + 1];
                if (($dx * $dx) + ($dy * $dy) > self::CAPTCHA_TOLERANCE * self::CAPTCHA_TOLERANCE) {
                    $passed = false;
                    break;
                }
            }
        }
        $dialect = SqlDialect::fromConnection($this->connection);
        $changed = $this->connection->executeStatement(
            'UPDATE sand_system_login_captcha SET verified = :verified, consume_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND consume_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['verified' => $dialect->booleanValue($passed), 'id' => self::intValue($row['id'] ?? null)],
            ['verified' => ParameterType::BOOLEAN, 'id' => ParameterType::INTEGER],
        );

        return $changed === 1 && $passed;
    }

    /**
     * 密码校验在行锁外完成；事务内重读行并核验哈希、状态与权限版本未变后才签发会话。
     *
     * @return array{user_id:int,token_type:string,expires_in:int,must_change_password:bool,session_token:string}
     */
    public function login(
        string $username,
        string $password,
        ?string $loginTicket,
        ?string $ip,
        ?string $device,
        ?string $userAgent,
    ): array {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw self::invalidCredential();
        }
        // 一次性 login_ticket 先独立短事务消费；密码、用户状态和后续会话成败都不能重用票据。
        if (!$this->consumeCaptchaTicket($loginTicket)) {
            $this->writeLoginLog(null, $username, false, 'captcha_failed', $ip, $device, $userAgent);
            throw self::invalidCaptcha();
        }
        $user = $this->findUser($username);
        if ($user === null) {
            // 账号不存在也走一次同成本校验，避免用响应时间探测账号是否存在。
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog(null, $username, false, 'user_not_found', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        $userId = self::intValue($user['id'] ?? null);
        $status = self::intValue($user['status'] ?? null);
        $hash = is_string($user['password_hash'] ?? null) ? $user['password_hash'] : '';
        if ($status !== 1) {
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog($userId, $username, false, 'disabled', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        if ($hash === '') {
            // 空哈希账号必须始终拒绝；dummy 校验只用于保持失败耗时一致。
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        if (!password_verify($password, $hash)) {
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }

        $verifiedVersion = self::intValue($user['authz_version'] ?? null);
        $token = bin2hex(random_bytes(32));
        try {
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
                    throw self::invalidCredential();
                }
                $this->users->issueSession($userId, $token, $ip, $device);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET last_login_time = CURRENT_TIMESTAMP WHERE id = :id',
                    ['id' => $userId],
                );
                $this->writeLoginLog($userId, $username, true, null, $ip, $device, $userAgent);
            });
        } catch (SnowflakeConfigException|SnowflakeUnavailableException) {
            $message = ErrorText::forCode(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE);
            throw new AuthLoginException(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, $message, [], 503);
        }

        return [
            'user_id' => $userId,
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

    private function writeLoginLog(?int $userId, string $username, bool $succeeded, ?string $reason, ?string $ip, ?string $device, ?string $userAgent): void
    {
        $address = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $this->connection->executeStatement(
            'INSERT INTO sand_system_login_log (user_id, username_input, succeeded, reason, ip, location, device_label, user_agent)'
            . ' VALUES (:user, :username, :succeeded, :reason, :ip, :location, :device, :agent)',
            [
                'user' => $userId,
                'username' => mb_substr($username, 0, 64),
                'succeeded' => (int) SqlDialect::fromConnection($this->connection)->booleanValue($succeeded),
                'reason' => $reason,
                'ip' => $address,
                'location' => ErrorText::detail('location_unknown'),
                'device' => mb_substr($device ?? '', 0, 64),
                'agent' => mb_substr($userAgent ?? '', 0, 512),
            ],
        );
    }

    private static function invalidCaptcha(): AuthLoginException
    {
        $message = ErrorText::forCode(ErrorCodeRegistry::CAPTCHA_INVALID);

        return new AuthLoginException(
            ErrorCodeRegistry::CAPTCHA_INVALID,
            $message,
            ['captcha' => [$message]],
            422,
        );
    }

    private static function invalidCredential(): AuthLoginException
    {
        $message = ErrorText::forCode(ErrorCodeRegistry::CREDENTIAL_INVALID);

        return new AuthLoginException(
            ErrorCodeRegistry::CREDENTIAL_INVALID,
            $message,
            ['password' => [$message]],
            401,
        );
    }

    /**
     * @param list<array{x:int,y:int}> $positions
     */
    private static function hasCaptchaOverlap(array $positions): bool
    {
        foreach ($positions as $leftIndex => $left) {
            for ($rightIndex = $leftIndex + 1; $rightIndex < count($positions); $rightIndex++) {
                $right = $positions[$rightIndex];
                $minimum = self::CAPTCHA_TOLERANCE * 2 + 4;
                $dx = $left['x'] - $right['x'];
                $dy = $left['y'] - $right['y'];
                if (($dx * $dx) + ($dy * $dy) < $minimum * $minimum) {
                    return true;
                }
            }
        }

        return false;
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
        $promptColor = imagecolorallocate($image, 45, 45, 45);
        if ($promptColor === false) {
            imagedestroy($image);
            throw new \RuntimeException('captcha_image_unavailable');
        }
        $promptFont = $this->captchaFont();
        foreach ($chars as $index => $char) {
            imagettftext($image, 18, 0, 98 + ($index * 52), 31, $promptColor, $promptFont, $char);
        }
        imageline($image, 0, 48, self::CAPTCHA_WIDTH, 48, $noiseColor);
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
        $font = dirname(__DIR__, 5) . '/vendor/webman/captcha/src/Font/captcha' . random_int(0, 4) . '.ttf';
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
