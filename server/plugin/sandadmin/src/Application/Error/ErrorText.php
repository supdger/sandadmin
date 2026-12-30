<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Error;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\HostGeneration;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * 接口错误文案读取。错误码默认文案在 domain=error，字段级与场景文案在
 * domain=error_detail；key 缺失时返回 key 本身，由检查脚本挡住漏登记。
 */
final class ErrorText
{
    private const CODE_DOMAIN = 'error';
    private const DETAIL_DOMAIN = 'error_detail';

    private readonly Translator $translator;

    /** @param list<string> $fallbackLocales */
    public function __construct(
        string $translationPath,
        string $locale = 'zh_CN',
        array $fallbackLocales = ['zh_CN'],
    ) {
        $this->translator = new Translator($locale);
        $this->translator->setFallbackLocales($fallbackLocales);
        $this->translator->addLoader('phpfile', new PhpFileLoader());
        foreach (array_unique(array_merge([$locale], $fallbackLocales)) as $candidate) {
            foreach ([self::CODE_DOMAIN, self::DETAIL_DOMAIN] as $domain) {
                $file = rtrim($translationPath, '/') . '/' . $candidate . '/' . $domain . '.php';
                if ($candidate === 'zh_CN' && $domain === self::CODE_DOMAIN && $translationPath === self::kernelPath()) {
                    $file = HostGeneration::path('server/plugin/sandadmin/resource/translations/zh_CN/error.php', $file);
                }
                if (is_file($file)) {
                    $this->translator->addResource('phpfile', $file, $candidate, $domain);
                }
            }
        }
    }

    /** @param array<string, string> $replace {{name}} 占位替换表 */
    public static function forCode(string $code, array $replace = [], ?string $locale = null): string
    {
        return self::fromConfig()->text(self::CODE_DOMAIN, ErrorCodeRegistry::messageKey($code), $replace, $locale);
    }

    /** @param array<string, string> $replace {{name}} 占位替换表 */
    public static function detail(string $key, array $replace = [], ?string $locale = null): string
    {
        return self::fromConfig()->text(self::DETAIL_DOMAIN, $key, $replace, $locale);
    }

    /** @param array<string, string> $replace {{name}} 占位替换表 */
    public function text(string $domain, string $key, array $replace = [], ?string $locale = null): string
    {
        $text = $this->translator->trans($key, [], $domain, $locale);
        if ($text === $key || $replace === []) {
            return $text;
        }
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs['{{' . $name . '}}'] = $value;
        }

        return strtr($text, $pairs);
    }

    private static function kernelPath(): string
    {
        return dirname(__DIR__, 3) . '/resource/translations';
    }

    private static function fromConfig(): self
    {
        $locale = config('translation.locale', 'zh_CN');
        $fallback = config('translation.fallback_locale', ['zh_CN']);
        $fallbackLocales = [];
        if (is_array($fallback)) {
            foreach ($fallback as $candidate) {
                if (is_string($candidate) && $candidate !== '') {
                    $fallbackLocales[] = $candidate;
                }
            }
        }
        if ($fallbackLocales === []) {
            $fallbackLocales = ['zh_CN'];
        }

        return new self(
            self::kernelPath(),
            is_string($locale) && $locale !== '' ? $locale : 'zh_CN',
            $fallbackLocales,
        );
    }
}
