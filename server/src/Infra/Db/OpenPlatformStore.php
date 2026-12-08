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
        $changed = $this->connection->update('sand_open_api_key', $data, ['id' => $key->id]);
        if ($changed === 0) {
            $this->connection->insert('sand_open_api_key', ['id' => $key->id, 'create_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))] + $data);
        }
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
        $changed = $this->connection->update('sand_open_webhook_subscription', $data, ['id' => $subscription->id]);
        if ($changed === 0) {
            $this->connection->insert('sand_open_webhook_subscription', ['id' => $subscription->id, 'create_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))] + $data);
        }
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

    public function saveDelivery(WebhookDelivery $delivery): void
    {
        $data = [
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
        $changed = $this->connection->update('sand_open_webhook_delivery', $data, ['id' => $delivery->id]);
        if ($changed === 0) {
            $this->connection->insert('sand_open_webhook_delivery', ['id' => $delivery->id, 'create_time' => $this->timeValue(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))] + $data);
        }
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
