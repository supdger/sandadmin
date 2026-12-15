<?php

declare(strict_types=1);

namespace plugin\sandoa\app\domain;

/** 默认房态核算：只读输入，不落库；人工覆盖由 LeaseStatusService 叠加。 */
final class LeaseStatusCalculator
{
    public const STATUSES = ['vacant', 'leased', 'expiring', 'self_use', 'maintenance'];

    public function __construct(private readonly int $expiringDays = 30)
    {
    }

    /**
     * @param array<string, mixed> $asset
     * @param list<array<string, mixed>> $activeContracts 有效合同行，含合同起止日期
     */
    public function automatic(array $asset, array $activeContracts, ?\DateTimeImmutable $now = null): string
    {
        if (($asset['is_self_use'] ?? false) === true || ($asset['is_self_use'] ?? 0) === 1 || ($asset['is_self_use'] ?? '0') === '1') {
            return 'self_use';
        }
        $now ??= new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));
        $today = $now->setTimezone(new \DateTimeZone('Asia/Shanghai'))->setTime(0, 0);
        foreach ($activeContracts as $contract) {
            $start = $this->date($contract['start_date'] ?? null);
            $end = $this->date($contract['end_date'] ?? null);
            if (!$start instanceof \DateTimeImmutable || !$end instanceof \DateTimeImmutable) {
                continue;
            }
            if ($today < $start || $today > $end) {
                continue;
            }
            $days = (int) $today->diff($end)->format('%a');
            return $days <= $this->expiringDays ? 'expiring' : 'leased';
        }

        return 'vacant';
    }

    /** @param array<string, mixed> $asset */
    public function finalStatus(array $asset, string $automatic): string
    {
        $manual = $asset['manual_lease_status'] ?? null;
        if (is_string($manual) && in_array($manual, self::STATUSES, true)) {
            return $manual;
        }

        return $automatic;
    }

    public function colorSemantic(string $status): string
    {
        return match ($status) {
            'leased' => 'blue',
            'expiring' => 'orange',
            'self_use' => 'purple',
            'maintenance' => 'gray',
            default => 'green',
        };
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), new \DateTimeZone('Asia/Shanghai'));

        return $date instanceof \DateTimeImmutable ? $date : null;
    }
}
