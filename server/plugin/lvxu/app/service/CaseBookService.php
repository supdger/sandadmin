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
            'title' => self::text($case, 'title'),
            'party_name' => self::text($case, 'party_name'),
            'summary' => self::text($case, 'note'),
            'stage' => self::text($case, 'stage'),
        ];
    }

    /** @return array<string,mixed>|null */
    public function findCase(int $orgId, string $docketNo): ?array
    {
        return $this->store()->findByDocketNo($orgId, trim($docketNo));
    }

    /** @return list<array<string,mixed>> */
    public function upcoming(int $orgId, int $days, ?string $docketNo = null): array
    {
        return $this->store()->upcoming($orgId, $days, $docketNo);
    }

    /** @param array<string,mixed> $case */
    private static function text(array $case, string $key): string
    {
        $value = $case[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    private function store(): CaseStore
    {
        return $this->store ?? LvxuRuntime::cases();
    }
}
