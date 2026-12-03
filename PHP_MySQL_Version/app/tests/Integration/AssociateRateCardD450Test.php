<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociateCommission;
use App\Services\AssociateRateCard;
use App\Services\AssociateService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decisions D-450 and D-454 (3 Dec 2026): associate commission Option 2, the per-client rate card — first order /
 * repeat orders, earning period from the first order, a rate card per agreement copied onto each client at registration,
 * automatic renewal with two notices, change / remove a client, termination for cause.
 * Node twin: tests/integration/associateRateCardD450.test.js.
 */
final class AssociateRateCardD450Test extends DbTestCase
{
    private int $md;

    protected function setUp(): void
    {
        parent::setUp();
        $this->md = $this->createTestUser('Managing Director');
        foreach (['associate_default_mode' => 'rate_card', 'rc_first_pct' => '3.00', 'rc_repeat_pct' => '2.00', 'rc_earning_months' => '36',
            'rc_agreement_months' => '12', 'rc_max_pct' => '5.00', 'rc_min_order_inr' => '0'] as $k => $v) {
            IncentiveRepository::setSetting($k, $v, $this->md);
        }
    }

    private function associate(string $start = '2027-01-01'): array
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email) VALUES (:n, 'active', 'rate_card', :d, :e)")
            ->execute(['n' => 'D450 Associate ' . bin2hex(random_bytes(3)), 'd' => $start, 'e' => 'd450-' . bin2hex(random_bytes(4)) . '@email.com']);
        return AssociateRepository::find((int) $pdo->lastInsertId());
    }

    private function client(array $a, string $registeredOn): int
    {
        $c = $this->createTestClient();
        AssociateService::linkClient($c, (int) $a['id'], 'manual', null, $registeredOn, $this->md);
        return $c;
    }

    private function order(int $clientId, string $piDate = ''): array
    {
        $id = $this->createTestOrder($clientId);
        if ($piDate !== '') {
            Database::connection()->prepare('UPDATE orders SET associate_level_fixed_at = :d WHERE id = :id')->execute(['d' => $piDate . ' 10:00:00', 'id' => $id]);
        }
        return Database::connection()->query('SELECT * FROM orders WHERE id = ' . $id)->fetch();
    }

    public function testNewAssociatesGetOption2AndTheFirstAgreementTheCompanyCard(): void
    {
        self::assertSame('rate_card', AssociateRateCard::defaultMode(null));
        $a = $this->associate('2027-01-01');
        $p = AssociateRateCard::ensurePeriods($a, '2027-03-01');
        self::assertCount(1, $p);
        self::assertSame(['2027-01-01', '2027-12-31', 3.0, 2.0, 36], [$p[0]['starts_on'], $p[0]['ends_on'], (float) $p[0]['first_pct'], (float) $p[0]['repeat_pct'], (int) $p[0]['earning_months']]);
    }

    public function testAnEndedAgreementRenewsOnTheSameRates(): void
    {
        $a = $this->associate('2027-01-01');
        $p = AssociateRateCard::ensurePeriods($a, '2029-02-01');
        self::assertCount(3, $p);
        self::assertSame(['2029-01-01', '2029-12-31', 'auto', 3.0], [$p[2]['starts_on'], $p[2]['ends_on'], $p[2]['source'], (float) $p[2]['first_pct']]);
    }

    public function testFirstOrderThenRepeatOrdersUntilTheEarningPeriodEnds(): void
    {
        $a = $this->associate('2027-01-01');
        $c = $this->client($a, '2027-02-14');
        $first = $this->order($c, '2027-04-02');
        self::assertSame(['first', 3.0], [AssociateRateCard::rateForOrder($a, $first, '2027-04-02')['kind'], AssociateRateCard::rateForOrder($a, $first, '2027-04-02')['pct']]);
        AssociateRateCard::recordAtPi($a, $first, '2027-04-02');
        $rates = AssociateRateCard::clientRates($c);
        self::assertSame(['2027-04-02', '2030-04-01'], [$rates['first_order_on'], $rates['earns_until']]);
        $repeat = $this->order($c, '2028-05-10');
        self::assertSame(['repeat', 2.0], [AssociateRateCard::rateForOrder($a, $repeat, '2028-05-10')['kind'], AssociateRateCard::rateForOrder($a, $repeat, '2028-05-10')['pct']]);
        $late = $this->order($c, '2030-04-02');
        self::assertNull(AssociateRateCard::rateForOrder($a, $late, '2030-04-02')['pct'], 'no commission after the earning period');
        self::assertSame(2.0, AssociateRateCard::rateForOrder($a, $late, '2030-04-01')['pct'], 'the last day still earns');
    }

    public function testAClientKeepsTheRatesOfTheAgreementHeWasRegisteredUnder(): void
    {
        $a = $this->associate('2027-01-01');
        $early = $this->client($a, '2027-03-01');
        self::assertNull(AssociateRateCard::setNextPeriod($a, '2028-01-01', 12, 4.0, 3.0, 36, 'Renewal agreed in the yearly review', $this->md));
        $late = $this->client($a, '2028-02-01');
        self::assertSame([3.0, 2.0], [(float) AssociateRateCard::clientRates($early)['first_pct'], (float) AssociateRateCard::clientRates($early)['repeat_pct']]);
        self::assertSame([4.0, 3.0], [(float) AssociateRateCard::clientRates($late)['first_pct'], (float) AssociateRateCard::clientRates($late)['repeat_pct']]);
        // Changing the current agreement later does not touch clients already registered under it.
        self::assertNull(AssociateRateCard::setNextPeriod($a, '2028-01-01', 12, 5.0, 4.0, 36, 'Rates raised for new clients only', $this->md));
        self::assertSame(4.0, (float) AssociateRateCard::clientRates($late)['first_pct']);
    }

    public function testACancelledFirstOrderLetsTheNextOrderBeTheFirst(): void
    {
        $a = $this->associate('2027-01-01');
        $c = $this->client($a, '2027-02-01');
        $first = $this->order($c, '2027-03-01');
        AssociateRateCard::recordAtPi($a, $first, '2027-03-01');
        Database::connection()->exec("UPDATE orders SET status = 'cancelled' WHERE id = " . (int) $first['id']);
        $next = $this->order($c, '2027-06-01');
        self::assertSame('first', AssociateRateCard::rateForOrder($a, $next, '2027-06-01')['kind']);
        AssociateRateCard::recordAtPi($a, $next, '2027-06-01');
        self::assertSame('2030-05-31', AssociateRateCard::clientRates($c)['earns_until']);
    }

    public function testRatesAreCheckedAndNeverAboveTheHighest(): void
    {
        self::assertNull(AssociateRateCard::validateCard('3', '2.5', '36', '12'));
        self::assertStringContainsString('0 to 5%', (string) AssociateRateCard::validateCard('5.5', '2', '36', '12'));
        self::assertNotNull(AssociateRateCard::validateCard('3.123', '2', '36', '12'));
        self::assertNotNull(AssociateRateCard::validateCard('abc', '2', '36', '12'));
        self::assertNotNull(AssociateRateCard::validateCard('3', '2', '121', '12'));
        self::assertNotNull(AssociateRateCard::validateCard('3', '2', '36', '61'));
    }

    public function testChangingOrRemovingAClientNeedsAReasonAndTellsTheAssociate(): void
    {
        $a = $this->associate('2027-01-01');
        $c = $this->client($a, '2027-02-01');
        self::assertStringContainsString('reason', (string) AssociateRateCard::changeClient($c, 'change', '4', '3', '', 'short', $this->md));
        self::assertNull(AssociateRateCard::changeClient($c, 'change', '4', '3', '', 'Agreed higher rates for this buyer', $this->md));
        self::assertSame(4.0, (float) AssociateRateCard::clientRates($c)['first_pct']);
        self::assertNull(AssociateRateCard::changeClient($c, 'remove', '', '', '', 'Buyer confirmed the associate was not involved', $this->md));
        $o = $this->order($c, '2027-05-01');
        self::assertNull(AssociateRateCard::rateForOrder($a, $o, '2027-05-01')['pct']);
        $events = Database::connection()->query('SELECT event FROM associate_events WHERE associate_id = ' . (int) $a['id'])->fetchAll(\PDO::FETCH_COLUMN);
        self::assertContains('client_rates_changed', $events);
        self::assertContains('client_removed', $events);
        self::assertSame(1, (int) Database::connection()->query("SELECT COUNT(*) FROM audit_log WHERE action_type = 'ASSOCIATE_CLIENT_REMOVED' AND entity_id = {$c}")->fetchColumn());
    }

    public function testEndedForCauseStopsAllCommissionFromThatDay(): void
    {
        $a = $this->associate('2027-01-01');
        $c = $this->client($a, '2027-02-01');
        Database::connection()->exec("UPDATE associates SET ended_for_cause_on = '2027-08-01' WHERE id = " . (int) $a['id']);
        $a = AssociateRepository::find((int) $a['id']);
        self::assertSame(3.0, AssociateRateCard::rateForOrder($a, $this->order($c, '2027-07-31'), '2027-07-31')['pct']);
        self::assertNull(AssociateRateCard::rateForOrder($a, $this->order($c, '2027-08-01'), '2027-08-01')['pct']);
    }

    public function testTheCommissionFlowUsesTheRateCard(): void
    {
        $a = $this->associate(date('Y-m-d', strtotime('-2 months')));
        $c = $this->client($a, date('Y-m-d', strtotime('-1 month')));
        $id = (int) $this->order($c)['id'];
        [$level] = AssociateCommission::levelForAssociate($a, $id);
        self::assertSame(['pct', 3.0], [$level['kind'], (float) $level['value']]);
        self::assertSame(0.0, \App\Services\AssociateRules::minOrderInr((int) $a['id']), 'Option 2: no minimum order by default');
        self::assertSame('Option 2 — per-client rate card', AssociateCommission::ruleProgress($a)['rule']);
    }

    public function testRenewalNoticesOneMonthBeforeAndOnTheRenewalDay(): void
    {
        $a = $this->associate('2027-01-01');
        $mine = fn (): int => (int) Database::connection()->query('SELECT COUNT(*) FROM associate_events WHERE associate_id = ' . (int) $a['id'])->fetchColumn();
        AssociateRateCard::runDaily('2027-11-29');
        self::assertSame(0, $mine(), 'more than a month before the end: nothing yet');
        AssociateRateCard::runDaily('2027-12-05');
        self::assertSame(1, $mine());
        AssociateRateCard::runDaily('2027-12-06');
        self::assertSame(1, $mine(), 'sent once');
        AssociateRateCard::runDaily('2028-01-01');
        self::assertSame(2, $mine(), 'renewed: the associate is told his rates');
        $texts = Database::connection()->query('SELECT message FROM associate_events WHERE associate_id = ' . (int) $a['id'] . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertStringContainsString('Your agreement renews on 01 Jan 2028. All your clients keep their rates and earning periods.', $texts[0]);
        self::assertStringContainsString('Your agreement has been renewed until 31 Dec 2028.', $texts[1]);
        self::assertStringContainsString('3% on the first order, 2% on repeat orders, for 36 months', $texts[1]);
    }

    public function testABrandSetsItsOwnDefaults(): void
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associate_brands (name, code, tagline) VALUES (:n, :c, 'a division of NexaCrest International Private Limited')")->execute(['n' => 'D450 Brand ' . bin2hex(random_bytes(2)), 'c' => 'b' . random_int(1000, 9999)]);
        $brand = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO associate_brand_settings (brand_id, setting_key, setting_value) VALUES (:b, 'rc_first_pct', '4.00'), (:b2, 'default_mode', 'ladder')")
            ->execute(['b' => $brand, 'b2' => $brand]);
        \App\Services\AssociateBrands::reset();
        self::assertSame('ladder', AssociateRateCard::defaultMode($brand));
        $a = $this->associate('2027-01-01');
        $pdo->exec('UPDATE associates SET brand_id = ' . $brand . ' WHERE id = ' . (int) $a['id']);
        $a = AssociateRepository::find((int) $a['id']);
        self::assertSame(4.0, AssociateRateCard::defaultCard($a)['first_pct']);
        self::assertSame(2.0, AssociateRateCard::defaultCard($a)['repeat_pct'], 'not set by the brand: the company value');
    }
}
