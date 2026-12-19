<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

/** 案卷读取门面：真实案件表已接入，保留窄接口供 AI 工具使用。 */
final readonly class CaseBookService
{
    public function __construct(private ?CaseStore $store = null)
    {
    }

    /**
     * @return array{docket_no:string,found:bool,title:string,party_name:string,summary:string,stage:string}
     */
    public function lookup(int $orgId, string $docketNo): array
    {
        $docketNo = trim($docketNo);
        $case = $this->store()->findByDocketNo($orgId, $docketNo);
        if ($case === null) {
            return [
                'docket_no' => $docketNo,
                'found' => false,
                'title' => '',
                'party_name' => '',
                'summary' => '未找到该案号对应的案卷摘要',
                'stage' => '',
            ];
        }

        return [
            'docket_no' => self::text($case, 'docket_no'),
            'found' => true,
            'title' => self::maskParty(self::text($case, 'title'), self::text($case, 'party_name')),
            'party_name' => self::text($case, 'party_name'),
            'summary' => self::maskParty(self::text($case, 'note'), self::text($case, 'party_name')),
            'stage' => self::text($case, 'stage'),
        ];
    }

    /** @return array<string,mixed>|null */
    public function findCase(int $orgId, string $docketNo): ?array
    {
        $case = $this->store()->findByDocketNo($orgId, trim($docketNo));
        if ($case === null) {
            return null;
        }
        $partyName = self::text($case, 'party_name');
        foreach (['title', 'note'] as $key) {
            $case[$key] = self::maskParty(self::text($case, $key), $partyName);
        }

        return $case;
    }

    /** @return list<array<string,mixed>> */
    public function upcoming(int $orgId, int $days, ?string $docketNo = null): array
    {
        $items = $this->store()->upcoming($orgId, $days, $docketNo);
        foreach ($items as $index => $item) {
            $partyName = self::text($item, 'party_name');
            $item['title'] = self::maskParty(self::text($item, 'title'), $partyName);
            $items[$index] = $item;
        }

        return $items;
    }

    /** @param array<string,mixed> $case */
    private static function text(array $case, string $key): string
    {
        $value = $case[$key] ?? '';

        return is_string($value) ? $value : '';
    }


    private static function maskParty(string $text, string $partyName): string
    {
        if ($text === '' || trim($partyName) === '') {
            return $text;
        }
        $parts = preg_split('/[、,，;；\s]+/u', trim($partyName)) ?: [];
        $parts[] = trim($partyName);
        $tokens = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if (mb_strlen($part) >= 2 && !in_array($part, $tokens, true)) {
                $tokens[] = $part;
            }
        }
        $names = $tokens;
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($names as $name) {
            $text = str_replace($name, '[已脱敏]', $text);
        }

        return $text;
    }

    private function store(): CaseStore
    {
        return $this->store ?? LvxuRuntime::cases();
    }
}
