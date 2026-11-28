<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 统一脱敏器：实例无请求态，CLI 与日志各自构造但共用 RedactionRules。 */
final class Redactor
{
    public const MASK = '[REDACTED]';

    private const URI_CREDENTIAL_PATTERN = '~(?P<prefix>\b[a-z][a-z0-9+.-]*://[^\s/?#@:]+:)(?P<password>[^\s/?#@]+)(?=@)~i';

    private const SAFE_IDENTIFIER_PATTERN = '~^[A-Za-z0-9_-]{8,128}$~';

    /** @var list<string> */
    private const TRACKING_KEY_FRAGMENTS = [
        'request_id',
        'x_request_id',
        'trace_id',
        'task_id',
        'run_id',
        'attempt_id',
        'correlation_id',
        'span_id',
    ];

    /** @var list<RedactionRule> */
    private readonly array $rules;

    private readonly string $labeledPattern;

    private readonly string $escapedLabeledPattern;

    private readonly string $trackingPattern;

    private readonly string $escapedTrackingPattern;

    public function __construct()
    {
        $this->rules = RedactionRules::all();
        $fragments = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->keyFragments as $fragment) {
                $fragments[] = self::buildFragmentPattern($fragment);
            }
        }
        $alternation = implode('|', array_unique($fragments));
        $pattern = <<<'REGEX'
~(?P<open>["']?)(?P<key>[A-Za-z0-9_-]*(?:%KEYS%)[A-Za-z0-9_-]*)(?P=open)(?P<sep>\s*[:=]\s*)(?:(?P<dq>")(?P<double>(?:\\.|[^"\\])*)"|(?P<sq>')(?P<single>(?:\\.|[^'\\])*)'|(?P<plain>(?:(?:Bearer|Basic)\s+)?[^\s,;&\]\}]+))~iu
REGEX;
        $this->labeledPattern = str_replace('%KEYS%', $alternation, $pattern);
        $escapedPattern = <<<'REGEX'
~\\"(?P<key>[A-Za-z0-9_-]*(?:%KEYS%)[A-Za-z0-9_-]*)\\"(?P<sep>\s*:\s*)(?:\\"(?P<quoted>.*?)(?=\\")|(?P<scalar>-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null))~sui
REGEX;
        $this->escapedLabeledPattern = str_replace('%KEYS%', $alternation, $escapedPattern);

        $trackingFragments = [];
        foreach (self::TRACKING_KEY_FRAGMENTS as $fragment) {
            $trackingFragments[] = self::buildFragmentPattern($fragment);
        }
        $trackingAlternation = implode('|', $trackingFragments);
        $trackingPattern = <<<'REGEX'
~(?<![A-Za-z0-9_-])(?P<open>["']?)(?P<key>(?:%KEYS%))(?P=open)(?P<sep>\s*[:=]\s*)(?:(?P<dq>")(?P<double>(?:\\.|[^"\\])*)"|(?P<sq>')(?P<single>(?:\\.|[^'\\])*)'|(?P<plain>[^\s,;&\]\}]+))~iu
REGEX;
        $this->trackingPattern = str_replace('%KEYS%', $trackingAlternation, $trackingPattern);
        $escapedTrackingPattern = <<<'REGEX'
~\\"(?P<key>(?:%KEYS%))\\"(?P<sep>\s*:\s*)\\"(?P<quoted>.*?)\\"~sui
REGEX;
        $this->escapedTrackingPattern = str_replace('%KEYS%', $trackingAlternation, $escapedTrackingPattern);
    }

    public static function standard(): self
    {
        return new self();
    }

    public function maskFor(SensitiveKind $kind, string $value): string
    {
        return match ($kind) {
            SensitiveKind::Password, SensitiveKind::Token, SensitiveKind::Secret, SensitiveKind::Email => self::MASK,
            SensitiveKind::Phone => $this->maskMiddle($value, 3, 4),
            SensitiveKind::IdCard => $this->maskIdDocument($value),
        };
    }

    /** 自由文本先保护明确的追踪标识，再处理 URI 用户信息、敏感键值对与裸值。 */
    public function redactText(string $text): string
    {
        [$redacted, $heldTracking] = $this->holdTrackingLabeled($text);
        $redacted = $this->redactUriCredentials($redacted);
        $redacted = $this->redactEscapedLabeled($redacted);
        $redacted = $this->redactLabeled($redacted);
        foreach ($this->rules as $rule) {
            if ($rule->valuePattern === null) {
                continue;
            }
            $result = preg_replace_callback(
                $rule->valuePattern,
                fn (array $matches): string => $this->maskFor($rule->kind, $matches[0]),
                $redacted,
            );
            if ($result === null) {
                throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
            }
            $redacted = $result;
        }

        return self::restoreTrackingLabeled($redacted, $heldTracking);
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public function redactContext(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            $redacted[$key] = $this->redactValue($value, is_string($key) ? $key : null);
        }

        return $redacted;
    }

    /**
     * 日志上下文值类型由调用方决定，无法用更窄类型表达；对象一律转成不可携带业务数据的形态。
     */
    public function redactValue(mixed $value, ?string $field = null): mixed
    {
        $kind = $field === null ? null : $this->detectKind($field);
        if ($kind !== null) {
            if ($value === null) {
                return null;
            }
            if (is_scalar($value)) {
                return $this->maskFor($kind, (string) $value);
            }

            return self::MASK;
        }
        if (
            $field !== null
            && self::isTrackingField($field)
            && is_scalar($value)
            && !is_bool($value)
            && self::isSafeIdentifier((string) $value)
        ) {
            return $value;
        }
        if (is_string($value)) {
            return $this->redactText($value);
        }
        if (is_array($value)) {
            $redacted = [];
            foreach ($value as $key => $item) {
                $redacted[$key] = $this->redactValue($item, is_string($key) ? $key : null);
            }

            return $redacted;
        }
        if ($value instanceof SensitiveString) {
            return self::MASK;
        }
        if ($value instanceof \Throwable) {
            return $this->formatThrowable($value);
        }
        if ($value instanceof \Stringable) {
            try {
                return $this->redactText((string) $value);
            } catch (\Throwable) {
                return '[object ' . $value::class . ']';
            }
        }
        if (is_object($value)) {
            return '[object ' . $value::class . ']';
        }

        return $value;
    }

    /**
     * 先把明确追踪标识的完整键值段换成内部占位符；只有整个值符合请求标识字符集才保护，
     * 含空白、URI、凭证或 escape 的值仍按普通文本进入后续脱敏规则。
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function holdTrackingLabeled(string $text): array
    {
        /** @var array<string, string> $held */
        $held = [];
        $tokenBase = "\x00SANDTRACK\x00";
        while (str_contains($text, $tokenBase)) {
            $tokenBase .= 'X';
        }
        $hold = static function (array $matches) use (&$held, $tokenBase): string {
            $whole = $matches[0] ?? null;
            if (!is_string($whole)) {
                throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
            }
            if (!self::isSafeIdentifier(self::matchedTrackingValue($matches))) {
                return $whole;
            }
            $token = $tokenBase . count($held) . "\x00";
            $held[$token] = $whole;

            return $token;
        };

        foreach ([$this->escapedTrackingPattern, $this->trackingPattern] as $pattern) {
            $result = preg_replace_callback($pattern, $hold, $text);
            if ($result === null) {
                throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
            }
            $text = $result;
        }

        return [$text, $held];
    }

    /** @param array<string, string> $held */
    private static function restoreTrackingLabeled(string $text, array $held): string
    {
        return strtr($text, $held);
    }

    /** @param array<array-key, mixed> $matches */
    private static function matchedTrackingValue(array $matches): string
    {
        foreach (['double', 'single', 'plain', 'quoted'] as $group) {
            $value = $matches[$group] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function isSafeIdentifier(string $value): bool
    {
        return preg_match(self::SAFE_IDENTIFIER_PATTERN, $value) === 1;
    }

    private static function isTrackingField(string $field): bool
    {
        $normalized = self::canonicalizeKey($field);
        foreach (self::TRACKING_KEY_FRAGMENTS as $fragment) {
            if ($normalized === self::canonicalizeKey($fragment)) {
                return true;
            }
        }

        return false;
    }

    private function redactEscapedLabeled(string $text): string
    {
        $result = preg_replace_callback(
            $this->escapedLabeledPattern,
            static function (array $matches): string {
                $prefix = '\\"' . ($matches['key'] ?? '') . '\\"' . ($matches['sep'] ?? '');
                if (($matches['scalar'] ?? '') !== '') {
                    return $prefix . self::MASK;
                }

                return $prefix . '\\"' . self::MASK;
            },
            $text,
        );
        if ($result === null) {
            throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
        }

        return $result;
    }

    private function redactUriCredentials(string $text): string
    {
        $result = preg_replace_callback(
            self::URI_CREDENTIAL_PATTERN,
            static fn (array $matches): string => $matches['prefix'] . self::MASK,
            $text,
        );
        if ($result === null) {
            throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
        }

        return $result;
    }

    private static function buildFragmentPattern(string $fragment): string
    {
        $parts = explode('_', $fragment);

        return implode('[_-]?', array_map(
            static fn (string $part): string => preg_quote($part, '~'),
            $parts,
        ));
    }

    private function redactLabeled(string $text): string
    {
        $result = preg_replace_callback(
            $this->labeledPattern,
            function (array $matches): string {
                $key = $matches['key'] ?? '';
                $kind = $this->detectKind($key) ?? SensitiveKind::Secret;
                $quote = ($matches['dq'] ?? '') !== '' ? '"' : ((($matches['sq'] ?? '') !== '') ? '\'' : '');
                $value = ($matches['double'] ?? '') !== ''
                    ? $matches['double']
                    : ((($matches['single'] ?? '') !== '') ? $matches['single'] : ($matches['plain'] ?? ''));
                $open = $matches['open'] ?? '';

                return $open . $key . $open . ($matches['sep'] ?? '') . $quote . $this->maskFor($kind, $value) . $quote;
            },
            $text,
        );
        if ($result === null) {
            throw new \RuntimeException('SENSITIVE_REDACTION_FAILED');
        }

        return $result;
    }

    /** @return array{class: string, message: string, code: int, file: string, line: int} */
    private function formatThrowable(\Throwable $error): array
    {
        return [
            'class' => $error::class,
            'message' => $this->redactText($error->getMessage()),
            'code' => $error->getCode(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ];
    }

    private function detectKind(string $field): ?SensitiveKind
    {
        $normalized = self::canonicalizeKey($field);
        foreach ($this->rules as $rule) {
            foreach ($rule->keyFragments as $fragment) {
                if (str_contains($normalized, self::canonicalizeKey($fragment))) {
                    return $rule->kind;
                }
            }
        }

        return null;
    }

    private static function canonicalizeKey(string $key): string
    {
        return str_replace(['-', '_'], '', strtolower($key));
    }

    /** 短证件号只露首尾会泄露大部分本体；隐藏位数不足三位时全掩码。 */
    private function maskIdDocument(string $value): string
    {
        if (strlen($value) - 8 < 3) {
            return self::MASK;
        }

        return $this->maskMiddle($value, 4, 4);
    }

    private function maskMiddle(string $value, int $prefix, int $suffix): string
    {
        $length = strlen($value);
        if ($length <= $prefix + $suffix) {
            return self::MASK;
        }
        $hidden = max(1, $length - $prefix - $suffix);

        return substr($value, 0, $prefix) . str_repeat('*', $hidden) . substr($value, -$suffix);
    }
}
