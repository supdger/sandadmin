<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/**
 * 安全流式导入引擎。引擎只保存当前批次，不把文件或结果集整体放进内存；
 * 行校验失败跳过该行并记录行号与字段，合法行继续按批输出。
 *
 * @phpstan-import-type ImportValue from ImportField
 */
final class ImportEngine
{
    public function __construct(
        private readonly ImportSchema $schema,
        private readonly ImportDedupeStore $dedupe,
    ) {
    }

    public function run(
        StreamInput $input,
        ImportFormat $format,
        ImportQuota $quota,
        string $orgKey,
        string $kind,
        ImportBatchWriter $batch,
    ): ImportResult {
        $this->checkOrg($orgKey);
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $kind) !== 1) {
            throw TransferException::badValue('kind', '导入类型必须是小写蛇形');
        }
        $reader = match ($format) {
            ImportFormat::Csv => new CsvStreamReader(),
            ImportFormat::Json => new JsonStreamReader(),
        };
        $rowsRead = 0;
        $rowsAccepted = 0;
        $rowsDuplicate = 0;
        $batchCount = 0;
        $batchRows = [];
        $batchHashes = [];
        $issues = [];

        try {
            try {
                foreach ($reader->rows($input, $quota) as $row) {
                    $rowsRead++;
                    $quota->checkRows($rowsRead);
                    $checked = $this->schema->validate($row->values, $format === ImportFormat::Csv, $row->line);
                    foreach ($checked['issues'] as $issue) {
                        $issues[] = $issue;
                    }
                    $quota->checkIssues(count($issues));
                    if ($checked['issues'] !== []) {
                        continue;
                    }

                    $hash = $this->schema->dedupeKey($checked['values'], $row->values, $format === ImportFormat::Csv, $row->source);
                    if (!$this->dedupe->claim($orgKey, $kind, $hash)) {
                        $rowsDuplicate++;
                        continue;
                    }
                    $batchRows[] = $checked['values'];
                    $batchHashes[] = $hash;
                    $rowsAccepted++;
                    if (count($batchRows) >= $quota->batchSize) {
                        $batch->write($batchRows, $orgKey, $kind);
                        $batchCount++;
                        $batchRows = [];
                        $batchHashes = [];
                    }
                }
            } catch (TransferException $error) {
                if ($error->parseLine === null) {
                    throw $error;
                }
                $issues[] = new ImportIssue($error->parseLine, '_row', 'PARSE_FAILED', $error->getMessage());
                $quota->checkIssues(count($issues));
            }

            if ($batchRows !== []) {
                $batch->write($batchRows, $orgKey, $kind);
                $batchCount++;
            }
        } catch (\Throwable $error) {
            $this->releaseClaims($orgKey, $kind, $batchHashes);
            throw $error;
        }

        return new ImportResult($rowsRead, $rowsAccepted, $rowsDuplicate, $batchCount, $issues);
    }

    /** @param list<string> $hashes */
    private function releaseClaims(string $orgKey, string $kind, array $hashes): void
    {
        foreach ($hashes as $hash) {
            $this->dedupe->release($orgKey, $kind, $hash);
        }
    }

    private function checkOrg(string $orgKey): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/', $orgKey) !== 1) {
            throw TransferException::badValue('org_key', '组织标识格式非法');
        }
    }
}
