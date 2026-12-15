<?php

declare(strict_types=1);

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\OpenPlatform\ApiKey;
use Sandadmin\Module\OpenPlatform\ApiKeyStore;
use Sandadmin\Module\OpenPlatform\WebhookDelivery;
use Sandadmin\Module\OpenPlatform\WebhookStore;
use Sandadmin\Module\OpenPlatform\WebhookSubscription;

/**
 * 开放平台双库仓储。只使用显式列、参数绑定与两库通用 SQL；
 * 表结构见 server/docs/open-platform-security-contract.md。
 */
final class OpenPlatformStore implements ApiKeyStore, WebhookStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function saveKey(ApiKey $key): void
    {
        $data = [
            'org_key' => $key->orgKey,
            'prefix' => $key->prefix,
            'secret_hash' => $key->secretHash,
            'secret_box' => $key->secretBox,
            'previous_secret_hash' => $key->previousSecretHash,
            'previous_secret_box' => $key->previousSecretBox,
            'scopes_json' => self::json($key->scopes),
            'status' => $key->status,
            'expire_time' => $this->nullableTime($key->expireTime),
            'revoke_time' => $this->nullableTime($key->revokeTime),
            'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ];
        $this->saveRow('sand_open_api_key', $key->id, $data, ['scopes_json']);
    }

    public function saveActiveKeyChange(ApiKey $expected, ApiKey $next): bool
    {
        $dialect = $this->dialect();
        $params = [
            'id' => $expected->id,
            'prefix' => $next->prefix,
            'secret_hash' => $next->secretHash,
            'secret_box' => $next->secretBox,
            'previous_secret_hash' => $next->previousSecretHash,
            'previous_secret_box' => $next->previousSecretBox,
            'scopes_json' => self::json($next->scopes),
            'status' => $next->status,
            'expire_time' => $this->nullableTime($next->expireTime),
            'revoke_time' => $this->nullableTime($next->revokeTime),
            'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
            'expected_hash' => $expected->secretHash,
            'expected_previous' => $expected->previousSecretHash ?? '',
        ];
        $sql = 'UPDATE ' . $dialect->identifier('sand_open_api_key')
            . ' SET prefix = :prefix, secret_hash = :secret_hash, secret_box = :secret_box,'
            . ' previous_secret_hash = :previous_secret_hash, previous_secret_box = :previous_secret_box,'
            . ' scopes_json = ' . $dialect->jsonParameter(':scopes_json') . ', status = :status,'
            . ' expire_time = :expire_time, revoke_time = :revoke_time, update_time = :update_time'
            . ' WHERE id = :id AND status = 1 AND revoke_time IS NULL'
            . ' AND secret_hash = :expected_hash AND COALESCE(previous_secret_hash, \'\') = :expected_previous';
        $affected = $this->connection->executeStatement($sql, $params);

        return $affected === 1;
    }

    public function findKey(string $id): ?ApiKey
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'org_key', 'prefix', 'secret_hash', 'secret_box', 'previous_secret_hash', 'previous_secret_box', 'scopes_json', 'status', 'expire_time', 'revoke_time')
            ->from('sand_open_api_key')
            ->where('id = :id')
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        if (!is_array($row)) {
            return null;
        }
        return new ApiKey(
            self::text($row['id'] ?? null),
            self::text($row['org_key'] ?? null),
            self::text($row['prefix'] ?? null),
            self::text($row['secret_hash'] ?? null),
            self::text($row['secret_box'] ?? null),
            self::nullableText($row['previous_secret_hash'] ?? null),
            self::nullableText($row['previous_secret_box'] ?? null),
            self::stringList($row['scopes_json'] ?? null),
            self::number($row['status'] ?? null),
            self::date($row['expire_time'] ?? null),
            self::date($row['revoke_time'] ?? null),
        );
    }

    public function saveSubscription(WebhookSubscription $subscription): void
    {
        $data = [
            'org_key' => $subscription->orgKey,
            'target_url' => $subscription->targetUrl,
            'topics_json' => self::json($subscription->topics),
            'secret_box' => $subscription->secretBox,
            'status' => $subscription->status,
            'failure_count' => $subscription->failureCount,
            'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ];
        $this->saveRow('sand_open_webhook_subscription', $subscription->id, $data, ['topics_json']);
    }

    public function resetSubscriptionFailures(string $subscriptionId): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_open_webhook_subscription SET failure_count = 0, update_time = :update_time WHERE id = :id',
            ['update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), 'id' => $subscriptionId],
        );
    }

    public function incrementSubscriptionFailure(string $subscriptionId, int $disableThreshold): void
    {
        $this->connection->executeStatement(
            'UPDATE sand_open_webhook_subscription SET status = CASE WHEN failure_count + 1 >= :threshold THEN 2 ELSE status END,'
            . ' failure_count = failure_count + 1, update_time = :update_time'
            . ' WHERE id = :id',
            [
                'threshold' => max(1, $disableThreshold),
                'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
                'id' => $subscriptionId,
            ],
        );
    }

    public function findSubscription(string $id): ?WebhookSubscription
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'org_key', 'target_url', 'topics_json', 'secret_box', 'status', 'failure_count')
            ->from('sand_open_webhook_subscription')
            ->where('id = :id')->andWhere('delete_time IS NULL')
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        return is_array($row) ? $this->subscriptionRow($row) : null;
    }

    /** @return list<WebhookSubscription> */
    public function subscriptionsFor(string $orgKey, string $topic): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'org_key', 'target_url', 'topics_json', 'secret_box', 'status', 'failure_count')
            ->from('sand_open_webhook_subscription')
            ->where('org_key = :org_key')->andWhere('delete_time IS NULL')
            ->setParameter('org_key', $orgKey)
            ->executeQuery()->iterateAssociative();
        $items = [];
        foreach ($rows as $row) {
            $subscription = $this->subscriptionRow($row);
            if ($subscription->matches($topic)) {
                $items[] = $subscription;
            }
        }
        return $items;
    }

    public function addDelivery(WebhookDelivery $delivery): WebhookDelivery
    {
        $dialect = $this->dialect();
        $now = $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $row = ['id' => $delivery->id, 'create_time' => $now] + $this->deliveryValues($delivery);
        $columns = array_keys($row);
        $quoted = [];
        $placeholders = [];
        foreach ($columns as $column) {
            $quoted[] = $dialect->identifier($column);
            $placeholders[] = ':' . $column;
        }
        $sql = 'INSERT INTO ' . $dialect->identifier('sand_open_webhook_delivery')
            . ' (' . implode(', ', $quoted) . ') VALUES (' . implode(', ', $placeholders) . ') '
            . $dialect->upsertNothingClause(['subscription_id', 'event_id']);
        $this->connection->executeStatement($sql, $row);
        $stored = $this->findDelivery($delivery->subscriptionId, $delivery->eventId);
        if ($stored === null) {
            throw new \RuntimeException('Webhook 投递写入后读取失败');
        }
        return $stored;
    }

    public function saveDelivery(WebhookDelivery $delivery): void
    {
        $this->saveRow('sand_open_webhook_delivery', $delivery->id, $this->deliveryValues($delivery));
    }

    public function renewClaimedDelivery(
        WebhookDelivery $delivery,
        \DateTimeImmutable $leaseEnd,
        \DateTimeImmutable $now,
        int $leaseSeconds,
        int $renewBeforeSeconds,
    ): ?\DateTimeImmutable {
        if ($leaseEnd <= $now) {
            return null;
        }
        $leaseEndText = $this->timeValue($leaseEnd);
        $nowText = $this->timeValue($now);
        if ($leaseEnd->getTimestamp() - $now->getTimestamp() > max(1, $renewBeforeSeconds)) {
            $held = $this->connection->fetchOne(
                'SELECT id FROM sand_open_webhook_delivery'
                . ' WHERE id = :id AND state = \'pending\' AND attempt_count = :attempt_count'
                . ' AND next_time = :lease_end AND next_time > :now',
                [
                    'id' => $delivery->id,
                    'attempt_count' => $delivery->attemptCount,
                    'lease_end' => $leaseEndText,
                    'now' => $nowText,
                ],
            );

            return $held === false ? null : $leaseEnd;
        }

        $renewedLeaseEnd = $now->modify('+' . max(1, $leaseSeconds) . ' seconds');
        $renewed = $this->connection->transactional(function (Connection $connection) use ($delivery, $leaseEndText, $nowText, $renewedLeaseEnd): ?\DateTimeImmutable {
            $held = $connection->fetchOne(
                'SELECT id FROM sand_open_webhook_delivery'
                . ' WHERE id = :id AND state = \'pending\' AND attempt_count = :attempt_count'
                . ' AND next_time = :lease_end AND next_time > :now FOR UPDATE',
                [
                    'id' => $delivery->id,
                    'attempt_count' => $delivery->attemptCount,
                    'lease_end' => $leaseEndText,
                    'now' => $nowText,
                ],
            );
            if ($held === false) {
                return null;
            }
            // MySQL 对值未变化的 UPDATE 返回 0；行锁内的条件复核已经证明持有权。
            $connection->executeStatement(
                'UPDATE sand_open_webhook_delivery SET next_time = :new_lease_end, update_time = :update_time WHERE id = :id',
                [
                    'new_lease_end' => $this->timeValue($renewedLeaseEnd),
                    'update_time' => $nowText,
                    'id' => $delivery->id,
                ],
            );
            $delivery->nextTime = $renewedLeaseEnd;

            return $renewedLeaseEnd;
        });

        return $renewed;
    }

    public function saveClaimedDelivery(WebhookDelivery $delivery, \DateTimeImmutable $leaseEnd): bool
    {
        $values = $this->deliveryValues($delivery);
        $values['id'] = $delivery->id;
        $values['lease_end'] = $this->timeValue($leaseEnd);
        $affected = $this->connection->executeStatement(
            'UPDATE sand_open_webhook_delivery SET state = :state, attempt_count = :attempt_count, next_time = :next_time,'
            . ' response_status = :response_status, error = :error, update_time = :update_time'
            . ' WHERE id = :id AND attempt_count = :expected_count AND next_time = :lease_end',
            [
                'state' => $values['state'],
                'attempt_count' => $values['attempt_count'],
                'next_time' => $values['next_time'],
                'response_status' => $values['response_status'],
                'error' => $values['error'],
                'update_time' => $values['update_time'],
                'id' => $values['id'],
                'expected_count' => $delivery->attemptCount,
                'lease_end' => $values['lease_end'],
            ],
        );

        return $affected === 1;
    }

    public function findDelivery(string $subscriptionId, string $eventId): ?WebhookDelivery
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'subscription_id', 'org_key', 'event_id', 'topic', 'payload', 'state', 'attempt_count', 'next_time', 'response_status', 'error')
            ->from('sand_open_webhook_delivery')
            ->where('subscription_id = :subscription_id')->andWhere('event_id = :event_id')
            ->setParameter('subscription_id', $subscriptionId)
            ->setParameter('event_id', $eventId)
            ->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        return is_array($row) ? $this->deliveryRow($row) : null;
    }

    /** @return list<WebhookDelivery> */
    public function claimDueDeliveries(\DateTimeImmutable $now, int $limit, int $leaseSeconds): array
    {
        $leaseEnd = $now->modify('+' . max(1, $leaseSeconds) . ' seconds');

        return $this->connection->transactional(function (Connection $connection) use ($now, $limit, $leaseEnd): array {
            $builder = $connection->createQueryBuilder()
                ->select('id', 'subscription_id', 'org_key', 'event_id', 'topic', 'payload', 'state', 'attempt_count', 'next_time', 'response_status', 'error')
                ->from('sand_open_webhook_delivery')
                ->where('state = :state')->andWhere('next_time <= :now')
                ->addOrderBy('next_time', 'ASC')
                ->setMaxResults(max(1, $limit));
            $rows = $connection->fetchAllAssociative(
                $builder->getSQL() . ' FOR UPDATE SKIP LOCKED',
                ['state' => 'pending', 'now' => $this->timeValue($now)],
            );
            $items = [];
            foreach ($rows as $row) {
                $delivery = $this->deliveryRow($row);
                $claimedCount = $delivery->attemptCount + 1;
                $affected = $connection->executeStatement(
                    'UPDATE sand_open_webhook_delivery SET attempt_count = :count, next_time = :lease_end, update_time = :update_time'
                    . ' WHERE id = :id AND state = \'pending\' AND next_time <= :now',
                    [
                        'count' => $claimedCount,
                        'lease_end' => $this->timeValue($leaseEnd),
                        'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
                        'id' => $delivery->id,
                        'now' => $this->timeValue($now),
                    ],
                );
                if ($affected === 1) {
                    $delivery->attemptCount = $claimedCount;
                    $delivery->nextTime = $leaseEnd;
                    $items[] = $delivery;
                }
            }

            return $items;
        });
    }

    /** @return array<string, string|int|null> */
    private function deliveryValues(WebhookDelivery $delivery): array
    {
        return [
            'subscription_id' => $delivery->subscriptionId,
            'org_key' => $delivery->orgKey,
            'event_id' => $delivery->eventId,
            'topic' => $delivery->topic,
            'payload' => $delivery->payload,
            'state' => $delivery->state,
            'attempt_count' => $delivery->attemptCount,
            'next_time' => $this->timeValue($delivery->nextTime),
            'response_status' => $delivery->responseStatus,
            'error' => $delivery->error,
            'update_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ];
    }

    /**
     * 用数据库自己的冲突更新语义做原子 upsert；MySQL 对内容不变的 UPDATE 返回 0，
     * 不能把 affected rows 当作“行不存在”。
     *
     * @param array<string, string|int|null> $data
     * @param list<string> $jsonColumns
     */
    private function saveRow(string $table, string $id, array $data, array $jsonColumns = []): void
    {
        $dialect = $this->dialect();
        $now = $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $row = ['id' => $id, 'create_time' => $now] + $data;
        $columns = array_keys($row);
        $quoted = [];
        $placeholders = [];
        foreach ($columns as $column) {
            $quoted[] = $dialect->identifier($column);
            $placeholder = ':' . $column;
            $placeholders[] = in_array($column, $jsonColumns, true) ? $dialect->jsonParameter($placeholder) : $placeholder;
        }
        $updates = [];
        foreach (array_keys($data) as $column) {
            $updates[$column] = null;
        }
        $sql = 'INSERT INTO ' . $dialect->identifier($table)
            . ' (' . implode(', ', $quoted) . ') VALUES (' . implode(', ', $placeholders) . ') '
            . $dialect->upsertClause(['id'], $updates);
        $this->connection->executeStatement($sql, $row);
    }

    /** @param array<string, mixed> $row */
    private function subscriptionRow(array $row): WebhookSubscription
    {
        return new WebhookSubscription(
            self::text($row['id'] ?? null),
            self::text($row['org_key'] ?? null),
            self::text($row['target_url'] ?? null),
            self::stringList($row['topics_json'] ?? null),
            self::text($row['secret_box'] ?? null),
            self::number($row['status'] ?? null),
            self::number($row['failure_count'] ?? null),
        );
    }

    /** @param array<string, mixed> $row */
    private function deliveryRow(array $row): WebhookDelivery
    {
        $next = self::date($row['next_time'] ?? null) ?? new \DateTimeImmutable('@0');
        $status = $row['response_status'] ?? null;
        return new WebhookDelivery(
            self::text($row['id'] ?? null),
            self::text($row['subscription_id'] ?? null),
            self::text($row['org_key'] ?? null),
            self::text($row['event_id'] ?? null),
            self::text($row['topic'] ?? null),
            self::text($row['payload'] ?? null),
            self::text($row['state'] ?? null),
            self::number($row['attempt_count'] ?? null),
            $next,
            is_numeric($status) ? (int) $status : null,
            self::nullableText($row['error'] ?? null),
        );
    }

    /** @param list<string> $values */
    private static function json(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return [];
        }
        $items = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $items[] = $item;
            }
        }
        return $items;
    }

    private function nullableTime(?\DateTimeImmutable $time): ?string
    {
        return $time === null ? null : $this->timeValue($time);
    }

    private function timeValue(\DateTimeImmutable $time): string
    {
        return $this->dialect()->formatTime($time);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($value, 0, 19), new \DateTimeZone('UTC'));
        return $time instanceof \DateTimeImmutable ? $time : null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function nullableText(mixed $value): ?string
    {
        $text = self::text($value);
        return $text === '' ? null : $text;
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
