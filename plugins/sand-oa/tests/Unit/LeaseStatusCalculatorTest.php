<?php

declare(strict_types=1);

namespace plugin\sandoa\tests\Unit;

use PHPUnit\Framework\TestCase;
use plugin\sandoa\app\domain\LeaseStatusCalculator;

final class LeaseStatusCalculatorTest extends TestCase
{
    public function testAutomaticStatusByDateWindow(): void
    {
        $calculator = new LeaseStatusCalculator(30);
        $now = new \DateTimeImmutable('2026-12-15');
        $asset = ['id' => 1, 'is_self_use' => false];

        self::assertSame('vacant', $calculator->automatic($asset, [], $now));
        self::assertSame('leased', $calculator->automatic($asset, [
            ['start_date' => '2026-12-01', 'end_date' => '2027-02-01'],
        ], $now));
        self::assertSame('expiring', $calculator->automatic($asset, [
            ['start_date' => '2026-12-01', 'end_date' => '2027-01-10'],
        ], $now));
    }

    public function testSelfUseAndManualOverrideWin(): void
    {
        $calculator = new LeaseStatusCalculator();
        $now = new \DateTimeImmutable('2026-12-15');
        self::assertSame('self_use', $calculator->automatic(['is_self_use' => true], [], $now));
        self::assertSame('maintenance', $calculator->finalStatus(['manual_lease_status' => 'maintenance'], 'vacant'));
        self::assertSame('vacant', $calculator->finalStatus(['manual_lease_status' => null], 'vacant'));
        self::assertSame('orange', $calculator->colorSemantic('expiring'));
    }
}
