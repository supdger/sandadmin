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
 * 表结构见 server/database/migrations/candidates/open-platform-security.md。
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
    public function dueDeliveries(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'subscription_id', 'org_key', 'event_id', 'topic', 'payload', 'state', 'attempt_count', 'next_time', 'response_status', 'error')
            ->from('sand_open_webhook_delivery')
            ->where('state = :state')->andWhere('next_time <= :now')
            ->setParameter('state', 'pending')
            ->setParameter('now', $this->timeValue($now))
            ->addOrderBy('next_time', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->executeQuery()->iterateAssociative();
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->deliveryRow($row);
        }
        return $items;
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
