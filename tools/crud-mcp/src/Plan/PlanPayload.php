<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Plan;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 冻结 DTO 无法扩展时随计划传递的规范化负载。
 */
final readonly class PlanPayload
{
    private const string PREFIX = 'crud-plan-v1:';

    /**
     * @param list<string> $missingFields
     */
    public static function encode(NormalizedSpec $spec, string $mode, int $sequence, array $missingFields): string
    {
        $payload = [
            'version' => 1,
            'mode' => $mode,
            'sequence' => $sequence,
            'missing_fields' => $missingFields,
            'spec' => $spec->toArray(),
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, '无法序列化计划负载', []);
        }

        return self::PREFIX . $json;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(string $reason): ?array
    {
        if (!str_starts_with($reason, self::PREFIX)) {
            return null;
        }
        $json = substr($reason, strlen(self::PREFIX));
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || ($decoded['version'] ?? null) !== 1 || !isset($decoded['spec']) || !is_array($decoded['spec'])) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '计划负载损坏或版本不受支持',
                ['reason_prefix' => self::PREFIX],
            );
        }

        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
