<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * SMTP 邮箱投递。口令只进 PHPMailer 鉴权字段，令牌只进邮件正文；
 * 本类不写日志，也不把投递异常原文透出（避免意外带出服务器敏感信息）。
 */
final class EmailResetDelivery implements PasswordResetDelivery
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly string $siteOrigin,
    ) {
    }

    public static function fromConfig(): self
    {
        $recovery = function_exists('config') ? config('recovery') : null;
        $email = is_array($recovery) && is_array($recovery['email'] ?? null) ? $recovery['email'] : [];
        $security = function_exists('config') ? config('security') : null;
        $origin = is_array($security) && is_string($security['site_origin'] ?? null) ? $security['site_origin'] : '';

        $settings = [];
        foreach ($email as $key => $value) {
            if (is_string($key)) {
                $settings[$key] = $value;
            }
        }

        return new self($settings, $origin);
    }

    public function channel(): string
    {
        return 'email';
    }

    public function available(): bool
    {
        return $this->text('host') !== ''
            && $this->text('from_address') !== ''
            && filter_var($this->text('from_address'), FILTER_VALIDATE_EMAIL) !== false
            && in_array($this->text('encryption'), ['tls', 'ssl'], true)
            && $this->siteOrigin() !== null;
    }

    public function sendResetProof(string $email, string $token): void
    {
        if (!$this->available()) {
            throw new PasswordResetDeliveryException(ErrorText::detail('email_recovery_not_configured'));
        }
        $origin = $this->siteOrigin();
        if ($origin === null) {
            throw new PasswordResetDeliveryException(ErrorText::detail('site_origin_missing'));
        }
        $link = $origin . '/recovery/reset#token=' . rawurlencode($token);
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $this->text('host');
            $mail->Port = $this->port();
            $mail->SMTPAuth = $this->text('username') !== '';
            if ($mail->SMTPAuth) {
                $mail->Username = $this->text('username');
                $mail->Password = $this->text('password');
            }
            $encryption = $this->text('encryption');
            if ($encryption === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } elseif ($encryption === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } else {
                throw new PasswordResetDeliveryException(ErrorText::detail('email_encryption_invalid'));
            }
            $mail->Timeout = 10;
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($this->text('from_address'), $this->text('from_name'));
            $mail->addAddress($email);
            $mail->Subject = ErrorText::detail('reset_email_subject');
            $mail->Body = ErrorText::detail('reset_email_body', ['link' => $link]);
            $mail->send();
        } catch (\Throwable) {
            throw new PasswordResetDeliveryException(ErrorText::detail('reset_email_failed'));
        }
    }

    private function siteOrigin(): ?string
    {
        $origin = rtrim(trim($this->siteOrigin), '/');
        if ($origin === '' || filter_var($origin, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($origin);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
        $host = strtolower(is_string($parts['host'] ?? null) ? $parts['host'] : '');
        if ($scheme === 'https') {
            return $origin;
        }
        if ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1')) {
            return $origin;
        }

        return null;
    }

    private function text(string $key): string
    {
        $value = $this->config[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    private function port(): int
    {
        $value = $this->config['port'] ?? 587;
        if (!is_int($value)) {
            $value = is_string($value) && preg_match('/^[0-9]+$/', $value) === 1 ? (int) $value : 587;
        }

        return max(1, min(65535, $value));
    }
}
