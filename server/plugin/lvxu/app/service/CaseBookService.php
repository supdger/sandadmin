<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

/** 律序案卷最小示例读取服务；真实案卷存储接入前先固定一条可验收数据。 */
final class CaseBookService
{
    private const DEMO_CASE_NO = '（2026）鲁0202民初1001号';

    /**
     * @return array{case_no:string,found:bool,title:string,party_name:string,summary:string,stage:string}
     */
    public function lookup(string $caseNo): array
    {
        $caseNo = trim($caseNo);
        if ($caseNo !== self::DEMO_CASE_NO) {
            return [
                'case_no' => $caseNo,
                'found' => false,
                'title' => '',
                'party_name' => '',
                'summary' => '未找到该案号对应的案卷摘要',
                'stage' => '',
            ];
        }

        return [
            'case_no' => $caseNo,
            'found' => true,
            'title' => '民间借贷纠纷',
            'party_name' => '张三',
            'summary' => '原告主张被告偿还借款本金及利息，双方对还款期限与利息约定存在争议，案件处于一审审理阶段。',
            'stage' => 'trial',
        ];
    }
}
