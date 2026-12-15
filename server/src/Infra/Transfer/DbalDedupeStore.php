<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Id\SnowflakeIssuer;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Transfer\ImportDedupeStore;

/** 以唯一约束与认领令牌实现原子幂等；并发下只有令牌命中者视为首次。 */
final class DbalDedupeStore implements ImportDedupeStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeIssuer $ids,
    ) {
    }

    public function claim(string $orgKey, string $kind, string $hash): bool
    {
        $token = bin2hex(random_bytes(32));
        $params = [
            'id' => $this->ids->next(),
            'org_key' => $orgKey,
            'kind' => $kind,
            'claim_hash' => $hash,
            'claim_token' => $token,
        ];
        $sql = 'INSERT INTO sand_system_import_claim (id, org_key, kind, claim_hash, claim_token)'
            . ' VALUES (:id, :org_key, :kind, :claim_hash, :claim_token) '
            . $this->dialect()->upsertNothingClause(['org_key', 'kind', 'claim_hash']);
        $this->connection->executeStatement($sql, $params);
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_import_claim'
            . ' WHERE org_key = :org_key AND kind = :kind AND claim_hash = :claim_hash AND claim_token = :claim_token',
            $params,
        );

        return $found !== false && $found !== null;
    }

    public function release(string $orgKey, string $kind, string $hash): void
    {
        $this->connection->executeStatement(
            'DELETE FROM sand_system_import_claim'
            . ' WHERE org_key = :org_key AND kind = :kind AND claim_hash = :claim_hash',
            ['org_key' => $orgKey, 'kind' => $kind, 'claim_hash' => $hash],
        );
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
