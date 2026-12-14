<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * DB 兜底读：Redis 熔断 open 时唯一允许的缓存路径。
 * 只认白名单、匹配发布版本、有效期内、已预热且已激活的数据；没有源表
 * 加载器——DB miss、版本/载荷无效、查询超时或预算不可证实都结束该缓存
 * 请求，绝不回源。预热未完成的批次（无激活哨兵）不可读。
 */
final class FallbackCache
{
    public function __construct(
        private readonly DatabaseCacheStore $store,
        private readonly CacheBudget $budget,
        private readonly CacheCircuit $circuit,
    ) {
    }

    /**
     * 白名单点查：先扣配额，再对主库缓存表做一次摘要点查。
     * 本方法没有 loader 参数，也永远不会接收一个——这是契约硬边界。
     */
    public function lookup(PreparedCacheKey $key): CacheLookup
    {
        if (!$this->circuit->isAvailable()) {
            return CacheLookup::unavailable();
        }
        $slot = $this->budget->tryAcquire();
        if ($slot === null) {
            return CacheLookup::limited();
        }
        try {
            $dataKey = $key->key();
            $activationKey = $key->activationKey();
            $rows = $this->store->findRows([$dataKey->digest(), $activationKey->digest()]);
        } catch (\Throwable) {
            $this->circuit->reportFailure();

            return CacheLookup::unavailable();
        } finally {
            $this->budget->release();
        }
        $this->circuit->reportSuccess();
        // 激活哨兵缺失、发布版本/数据摘要不符或当前键不在本次已验批次清单中，均视为不可读（防同发布版缩集残留）
        $activationRow = $rows[bin2hex($key->activationKey()->digest())] ?? null;
        if (
            $activationRow === null
            || !$this->isKeyBatchApproved(
                $activationRow['payload'],
                bin2hex($dataKey->digest()),
                $key->releaseVersion(),
                $key->datasetDigest(),
            )
        ) {
            return CacheLookup::unavailable();
        }
        $row = $rows[bin2hex($dataKey->digest())] ?? null;
        if ($row === null) {
            // DB miss：故障期间不穿透，结束该缓存请求
            return CacheLookup::unavailable();
        }
        $payload = $row['payload'];
        if (is_resource($payload)) {
            $payload = stream_get_contents($payload);
        }
        if ($payload === null) {
            return CacheLookup::negativeHit('database');
        }
        if (!is_string($payload) || strlen($payload) > CacheValue::PAYLOAD_MAX_BYTES) {
            return CacheLookup::unavailable();
        }
        try {
            return CacheLookup::hit(CacheValue::payload($payload), 'database');
        } catch (\InvalidArgumentException) {
            return CacheLookup::unavailable();
        }
    }

    /** 校验激活哨兵中发布版本、数据摘要与已验批次清单，阻断同发布版缩集预热后旧摘要键残留被误读。 */
    private function isKeyBatchApproved(
        mixed $activationPayload,
        string $dataDigestHex,
        string $expectedReleaseVersion,
        string $expectedDatasetDigest,
    ): bool {
        if (is_resource($activationPayload)) {
            $activationPayload = stream_get_contents($activationPayload);
        }
        if (!is_string($activationPayload) || $activationPayload === '') {
            return false;
        }
        try {
            $decoded = json_decode($activationPayload, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (!is_array($decoded) || ($decoded['activated'] ?? null) !== true) {
            return false;
        }
        if (($decoded['release_version'] ?? null) !== $expectedReleaseVersion) {
            return false;
        }
        if (($decoded['dataset_digest'] ?? null) !== $expectedDatasetDigest) {
            return false;
        }
        $approved = $decoded['approved_key_digests'] ?? null;
        if (!is_array($approved)) {
            return false;
        }

        return in_array($dataDigestHex, $approved, true);
    }
}
