<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/** SandIAM 找回密码邮件投递；SMTP 未配置时不投递，接口仍保持防枚举一致响应。 */
final readonly class PasswordResetMailer
{
    public function __construct(
        private ?string $host,
        private int $port,
        private ?string $username,
        private ?string $password,
        private string $encryption,
        private ?string $fromEmail,
        private string $fromName,
    ) {
    }

    public static function fromEnv(): self
    {
        $port = self::envString('SAND_IAM_SMTP_PORT');
        $encryption = strtolower(self::envString('SAND_IAM_SMTP_ENCRYPTION') ?? 'tls');
        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $encryption = 'tls';
        }

        return new self(
            self::envString('SAND_IAM_SMTP_HOST'),
            $port !== null && ctype_digit($port) ? (int) $port : 587,
            self::envString('SAND_IAM_SMTP_USERNAME'),
            self::envString('SAND_IAM_SMTP_PASSWORD'),
            $encryption,
            self::envString('SAND_IAM_SMTP_FROM_EMAIL'),
            self::envString('SAND_IAM_SMTP_FROM_NAME') ?? 'SandIAM',
        );
    }

    public function send(string $email, string $loginName, string $resetToken): void
    {
        if ($this->host === null || $this->fromEmail === null || filter_var($email, FILTER_VALIDATE_EMAIL) !== $email) {
            return;
        }
        $mailer = new PHPMailer(true);
        try {
            $mailer->isSMTP();
            $mailer->Host = $this->host;
            $mailer->Port = $this->port;
            $mailer->Timeout = 10;
            $mailer->CharSet = 'UTF-8';
            if ($this->encryption === 'ssl') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($this->encryption === 'tls') {
                $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }
            if ($this->username !== null) {
                $mailer->SMTPAuth = true;
                $mailer->Username = $this->username;
                $mailer->Password = $this->password ?? '';
            }
            $mailer->setFrom($this->fromEmail, $this->fromName);
            $mailer->addAddress($email);
            $text = self::mailText();
            $mailer->isHTML(false);
            $mailer->Subject = $text['password_reset_subject'];
            $mailer->Body = strtr($text['password_reset_body'], [
                '{{login_name}}' => $loginName,
                '{{reset_token}}' => $resetToken,
            ]);
            $mailer->send();
        } catch (MailerException $error) {
            error_log('SandIAM 密码重置邮件发送失败：' . $error->getMessage());
        }
    }

    /** @return array{password_reset_subject:string,password_reset_body:string} */
    private static function mailText(): array
    {
        $file = dirname(__DIR__, 3) . '/resource/translations/zh_CN/iam_mail.php';
        $text = require $file;
        if (!is_array($text)
            || !is_string($text['password_reset_subject'] ?? null)
            || !is_string($text['password_reset_body'] ?? null)
        ) {
            throw new \RuntimeException('SandIAM mail translation invalid');
        }

        return [
            'password_reset_subject' => $text['password_reset_subject'],
            'password_reset_body' => $text['password_reset_body'],
        ];
    }

    private static function envString(string $name): ?string
    {
        $value = function_exists('env') ? env($name) : getenv($name);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
