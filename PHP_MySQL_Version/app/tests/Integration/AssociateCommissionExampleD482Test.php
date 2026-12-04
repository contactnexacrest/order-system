<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repositories\AssociateRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociateCommissionExample;
use App\Tests\Support\DbTestCase;

/**
 * D-482 (owner 4 Dec 2026: "yes go ahead with example in fold"): "See an example with numbers" — one made-up order,
 * with his own % (Option 2, when he may see %), India / abroad wording, and the payment date from the real settings.
 * Node twin: tests/integration/associateCommissionExampleD482.test.js.
 */
final class AssociateCommissionExampleD482Test extends DbTestCase
{
    private int $md;

    protected function setUp(): void
    {
        parent::setUp();
        $this->md = $this->createTestUser('Managing Director');
        foreach (['rc_first_pct' => '4.00', 'rc_repeat_pct' => '2.50', 'rc_earning_months' => '24', 'associate_tds_pct' => '2.00'] as $k => $v) {
            IncentiveRepository::setSetting($k, $v, $this->md);
        }
    }

    private function associate(array $fields): array
    {
        $fields += ['commission_mode' => 'rate_card', 'access_level' => 'full', 'based_in' => 'india'];
        $id = AssociateRepository::create(['name' => 'D482 Assoc ' . bin2hex(random_bytes(3)), 'based_in' => $fields['based_in'], 'currency_code' => 'INR',
            'email' => 'd482-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active', 'portal_enabled' => 1], $this->md);
        \App\Config\Database::connection()->prepare('UPDATE associates SET commission_mode = :m, access_level = :l, based_in = :b WHERE id = :id')
            ->execute(['m' => $fields['commission_mode'], 'l' => $fields['access_level'], 'b' => $fields['based_in'], 'id' => $id]);
        return AssociateRepository::find($id);
    }

    private const MONTHLY = ['run' => 'monthly', 'last_day' => true, 'day' => 0, 'cutoff_day' => 20, 'due_days' => 0];

    public function testOption2InIndiaWithHisOwnPercent(): void
    {
        $ex = AssociateCommissionExample::build($this->associate(['access_level' => 'full']), self::MONTHLY);
        self::assertSame([
            '**10 Jan:** we send your new client the Proforma Invoice. It is their first order, so your % is fixed at **4%**.',
            '**28 Feb:** the goods are shipped. The Commercial Invoice shows an FOB value of **USD 40,000.00**.',
            'Your commission: 4% × USD 40,000.00 = **USD 1,600.00**.',
            '**15 Mar:** the buyer\'s last payment reaches our bank at an exchange rate of ₹84.00 per USD. Your commission is fixed at **₹1,34,400.00** — this will not change.',
            '**31 Mar:** we pay it in our monthly payment (point 4 above): **₹1,34,400.00 less TDS of 2% (₹2,688.00) = ₹1,31,712.00** to your bank account, by bank transfer. TDS is deducted as the law requires. We pay all bank charges.',
            '**Their next order** earns your repeat %, **2.5%**, worked out the same way — for 24 months from their first order.',
        ], $ex['lines']);
        self::assertSame('Made-up figures, with your own %.', $ex['note']);
    }

    public function testAbroadWithoutTheRightToSeePercentGetsMadeUpPercentAndSwift(): void
    {
        $ex = AssociateCommissionExample::build($this->associate(['access_level' => 'starter', 'based_in' => 'abroad', 'country' => 'Germany']), self::MONTHLY);
        self::assertStringContainsString('fixed at **3%**', $ex['lines'][0]);
        self::assertStringContainsString('we send **₹1,00,800.00 by SWIFT**. Your bank turns it into your currency at its own exchange rate. All charges until the money reaches your bank are ours', $ex['lines'][4]);
        self::assertSame('A payment below the minimum payout abroad is added to your next payment.', end($ex['lines']));
        self::assertSame('Made-up figures and %.', $ex['note']);
    }

    public function testLadderWording(): void
    {
        $ex = AssociateCommissionExample::build($this->associate(['commission_mode' => 'ladder']), self::MONTHLY);
        self::assertStringContainsString('the % of the level you have reached; say **3%**', $ex['lines'][0]);
        self::assertSame('**Your next orders** are worked out the same way, each with the % of your level when its Proforma Invoice is sent.', $ex['lines'][5]);
    }

    public function testThePaymentDateFollowsTheSettings(): void
    {
        $paid = new \DateTimeImmutable('2027-03-15');
        $date = static fn (array $s): string => AssociateCommissionExample::payDate($paid, $s)->format('Y-m-d');
        self::assertSame('2027-03-31', $date(self::MONTHLY), 'by the 20th: this month, last day');
        self::assertSame('2027-04-30', $date(['due_days' => 30] + self::MONTHLY), 'due 14 Apr: April');
        self::assertSame('2027-04-30', $date(['due_days' => 10] + self::MONTHLY), 'due 25 Mar, after the 20th: next month');
        self::assertSame('2027-04-05', $date(['last_day' => false, 'day' => 5, 'cutoff_day' => 0] + self::MONTHLY), 'day 5, no cut-off: the next 5th');
        self::assertSame('2027-03-19', $date(['run' => 'weekly', 'day' => 5] + self::MONTHLY), 'weekly on Friday: the next Friday');
    }
}
