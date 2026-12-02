<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Services\AssociateTopRate;
use PHPUnit\Framework\TestCase;

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate — the year-by-year rule as pure dates.
 * Company ladder 2 / 5 / 7 / 10 % → steps 0..3, top = 3; own ladder 5 / 10 % → top = 1. Target 4 new clients a year.
 * Node twin: tests/unit/associateTopRateD442.test.js.
 */
final class AssociateTopRateD442Test extends TestCase
{
    private const REACHED = '2027-01-14';

    public function testFourNewClientsKeepTheTopRate(): void
    {
        $s = AssociateTopRate::simulate(3, self::REACHED, ['2027-02-01', '2027-05-01', '2027-08-01', '2027-12-01'], 4, '2028-02-01');
        self::assertSame([3, '2028-01-14', null], [$s['band'], $s['year_start'], $s['ended_on']]);
        self::assertSame('4 new clients — rate kept', end($s['events'])['text']);
    }

    public function testAShortYearIsOneStepDownAndAnotherShortYearAnother(): void
    {
        $s = AssociateTopRate::simulate(3, self::REACHED, ['2027-02-01', '2027-05-01', '2027-08-01', '2028-03-01', '2028-09-01'], 4, '2029-01-20');
        self::assertSame([1, '2029-01-14'], [$s['band'], $s['year_start']], '10 → 7 (3 clients), then 7 → 5 (2 clients)');
        self::assertSame(['reached the top rate', '3 new clients — down one step', '2 new clients — down one step'], array_column($s['events'], 'text'));
    }

    public function testReachingTheTargetAgainDuringTheYearIsOneStepUpStraightAway(): void
    {
        $dates = ['2027-02-01', '2027-05-01', '2027-08-01', '2028-02-01', '2028-03-01', '2028-04-01', '2028-06-10'];
        $s = AssociateTopRate::simulate(3, self::REACHED, $dates, 4, '2028-07-01');
        self::assertSame([3, '2028-06-10'], [$s['band'], $s['year_start']], 'down to 7 on 14 Jan 2028, back to 10 on 10 Jun 2028; the year starts again');
        self::assertSame('4 new clients — up one step', end($s['events'])['text']);
    }

    public function testNoNewClientIsTheLowestStepAndAnotherSuchYearEndsTheAgreement(): void
    {
        $s = AssociateTopRate::simulate(3, self::REACHED, [], 4, '2028-02-01');
        self::assertSame([0, null], [$s['band'], $s['ended_on']], 'no new client: straight to 2%');
        $s = AssociateTopRate::simulate(3, self::REACHED, [], 4, '2029-02-01');
        self::assertSame('2029-01-14', $s['ended_on']);
    }

    public function testAtTheLowestStepAShortYearKeepsTheLowestStep(): void
    {
        $s = AssociateTopRate::simulate(3, self::REACHED, ['2028-03-01'], 4, '2029-02-01');
        self::assertSame([0, null], [$s['band'], $s['ended_on']]);
        self::assertSame('1 new client — stays at the lowest step', end($s['events'])['text']);
    }

    public function testAnOwnLadderOfTwoStepsFollowsTheSameRule(): void
    {
        $s = AssociateTopRate::simulate(1, self::REACHED, ['2027-02-01', '2027-05-01', '2027-08-01'], 4, '2028-02-01');
        self::assertSame(0, $s['band'], '5 / 10 %: a short year takes him from 10 % to 5 %, the lowest step');
    }
}
