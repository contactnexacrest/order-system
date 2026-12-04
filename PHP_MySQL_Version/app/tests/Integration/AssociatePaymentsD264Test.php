<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\AssociateAdminController;
use App\Repositories\AssociatePortalRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociateCommission;
use App\Services\AssociatePayoutService;
use App\Services\IncentiveService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-264 (7 Nov 2026): the associate's commission is fixed by itself when the
 * buyer has paid in full — in rupees at the rate of ALL the buyer's payments — and never
 * changes; the order currency is the figure associates see (rupees only for India, once
 * fixed); India is paid in INR, abroad in USD/EUR/GBP; OUR charges by default; small amounts
 * abroad carry to the next run; paying records what it really cost (a company cost, never the
 * order's). Worked example of the mockups: advance USD 5,000 credited ₹4,15,500.00, balance
 * USD 12,857.14 credited ₹10,74,678.33 → ₹83.45; 7% → USD 1,250.00 = ₹104,312.50.
 * Node twin: tests/integration/associatePaymentsD264.test.js (same figures, same wording).
 */
final class AssociatePaymentsD264Test extends DbTestCase
{
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $_POST = [];
        $this->admin = $this->createTestUser('Admin');
        $_SESSION = ['_auth_user_id' => $this->admin];
        PermissionService::resetCache();
        foreach (['associate_commission_due_days' => '30', 'associate_claim_hold' => '1', 'associate_payout_run' => 'monthly', 'associate_payout_day' => '5',
            'associate_counting_threshold_inr' => '500000', 'associate_abroad_charges' => 'OUR', 'associate_abroad_min_payout_usd' => '100'] as $k => $v) {
            IncentiveRepository::setSetting($k, $v, $this->admin);
        }
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_SESSION = [];
        parent::tearDown();
    }

    /** @return array{0:int,1:int} associate id, client id */
    private function associate(string $basedIn = 'india', string $currency = 'INR'): array
    {
        $pdo = Database::connection();
        $level = (int) $pdo->query("SELECT id FROM commission_levels WHERE name = 'Level 3'")->fetchColumn();
        $pdo->prepare("INSERT INTO associates (name, status, commission_mode, commission_level_id, based_in, currency_code) VALUES (:n, 'active', 'fixed', :l, :b, :c)")
            ->execute(['n' => 'Demo Associate ' . bin2hex(random_bytes(3)), 'l' => $level, 'b' => $basedIn, 'c' => $currency]);
        $a = (int) $pdo->lastInsertId();
        $client = $this->createTestClient();
        $pdo->prepare("UPDATE clients SET associate_id = :a, associate_registered_on = '2026-09-01' WHERE id = :c")->execute(['a' => $a, 'c' => $client]);
        return [$a, $client];
    }

    /** The mockup order: one goods line USD 17,857.14; advance and balance receipts; balance cleared on $cleared (null = not yet). */
    private function order(int $client, ?string $cleared = '2026-11-12', bool $balanceRupees = true): int
    {
        $pdo = Database::connection();
        $orderId = $this->createTestOrder($client, 'FOB', 'Standard — New Buyer', 'USD');
        $pdo->prepare("INSERT INTO order_products (order_id, line_no, description, quantity, unit, unit_price, fob_value, line_type) VALUES (:o, 1, 'Granite', 100, 'CBM', 178.5714, 17857.14, 'goods')")
            ->execute(['o' => $orderId]);
        $pdo->prepare('INSERT IGNORE INTO order_payment_status (order_id) VALUES (:o)')->execute(['o' => $orderId]);
        $pdo->prepare('UPDATE order_payment_status SET advance_amount = 5000.00, advance_cleared_at = :ac, balance_amount = 12857.14, balance_cleared_at = :bc WHERE order_id = :o')
            ->execute(['ac' => '2026-10-15 10:00:00', 'bc' => $cleared === null ? null : $cleared . ' 11:00:00', 'o' => $orderId]);
        $pdo->prepare("INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, inr_credited, bank_reference) VALUES (:o, 'advance', 5000.00, '2026-10-15', 83.10, 415500.00, 'FIRC2610150003')")
            ->execute(['o' => $orderId]);
        $pdo->prepare("INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, inr_credited, bank_reference) VALUES (:o, 'balance', 12857.14, '2026-11-12', 83.59, :i, 'FIRC2611120007')")
            ->execute(['o' => $orderId, 'i' => $balanceRupees ? 1074678.33 : null]);
        return $orderId;
    }

    private function payout(int $orderId): ?array
    {
        $stmt = Database::connection()->prepare("SELECT * FROM incentive_payouts WHERE order_id = :o AND payee_kind = 'associate' AND clawback_of_payout_id IS NULL");
        $stmt->execute(['o' => $orderId]);
        return $stmt->fetch() ?: null;
    }

    private function lastNotice(int $associateId): string
    {
        $stmt = Database::connection()->prepare('SELECT message FROM associate_events WHERE associate_id = :a ORDER BY id DESC LIMIT 1');
        $stmt->execute(['a' => $associateId]);
        return (string) $stmt->fetchColumn();
    }

    public function testFixedAutomaticallyAtFullPaymentAtTheRateOfAllBuyerPayments(): void
    {
        [$a, $client] = $this->associate();
        $orderId = $this->order($client);
        self::assertTrue(AssociatePayoutService::autoFix($orderId));
        $p = $this->payout($orderId);
        self::assertSame(['1250.00', '104312.50', '83.450000', '2026-12-12', '2027-01-05', 'due'], [$p['amount_fc'], $p['amount_inr'], $p['fixed_rate'], $p['due_on'], $p['payout_run_on'], $p['status']]);
        $row = IncentiveRepository::forOrder($orderId);
        self::assertNotEmpty($row['associate_fixed_at']);
        self::assertNull($row['locked_at'], 'the team incentive keeps the MD lock (D-245)');
        $entry = IncentiveRepository::costEntries($orderId)['associate'];
        self::assertSame(104312.50, round((float) $entry['amount_inr'], 2));
        self::assertStringEndsWith('; fixed on ' . \App\Helpers\Dates::short(date('Y-m-d')) . ' at ₹83.45 per USD', (string) $entry['description']);
        $order = \App\Repositories\OrderRepository::find($orderId);
        self::assertSame('Your client ' . $order['company_legal_name'] . ' has paid order ' . $order['order_reference'] . ' in full. Your commission is ₹104,312.50 (USD 1,250.00: 7% of the invoice value of the goods, at an exchange rate of ₹83.45 per USD — the exchange rate of the buyer\'s payment). This amount will not change, even if the exchange rate changes. It is due on 12 Dec 2026. We will pay it on 05 Jan 2027 into your checked bank account by bank transfer, after deducting tax (TDS) as the law requires. Please upload your invoice for this commission under "My commission". We pay all bank charges.',
            $this->lastNotice($a));

        // Once only; and the MD's later team lock adds the team's part without a second associate payout.
        self::assertFalse(AssociatePayoutService::autoFix($orderId));
        self::assertNull(IncentiveService::lockIfReady($orderId, $this->admin));
        self::assertSame(1, (int) Database::connection()->query("SELECT COUNT(*) FROM incentive_payouts WHERE order_id = {$orderId} AND payee_kind = 'associate'")->fetchColumn());
        self::assertSame('104312.50', $this->payout($orderId)['amount_inr']);
        // Unlocking the team incentive keeps the associate's fixed commission.
        self::assertNull(IncentiveService::unlock($orderId, $this->admin, 'Team shares were wrong, fixing them'));
        self::assertNotNull($this->payout($orderId));
        self::assertNotEmpty(IncentiveRepository::forOrder($orderId)['associate_fixed_at']);
    }

    public function testNotFixedWhileTheRupeesOfAReceiptAreMissingThenTheDailyJobFixesIt(): void
    {
        [, $client] = $this->associate();
        $orderId = $this->order($client, '2026-11-12', false);
        self::assertFalse(AssociatePayoutService::autoFix($orderId), 'the rate is not known until every receipt\'s rupees are recorded');
        Database::connection()->prepare("UPDATE order_payment_receipts SET inr_credited = 1074678.33 WHERE order_id = :o AND leg = 'balance'")->execute(['o' => $orderId]);
        self::assertGreaterThanOrEqual(1, AssociatePayoutService::daily('2026-11-13')['fixed']);
        self::assertSame('104312.50', $this->payout($orderId)['amount_inr']);
        self::assertFalse(AssociatePayoutService::autoFix($this->order($client, null)), 'not before the buyer has paid in full');
    }

    public function testDisplayWordingIndiaAndAbroad(): void
    {
        self::assertSame('We will pay you ₹104,312.50 (exchange rate ₹83.45 per USD, set on 12 Nov 2026; this will not change)', AssociatePayoutService::fixedRupeeLine(104312.50, 83.45, 'USD', '2026-11-12 10:00:00'));
        self::assertSame('How we set your commission — it does not change later', AssociatePayoutService::howFixedBox(['based_in' => 'india'])['title']);
        self::assertSame('Your commission is a percentage of the value of the goods (FOB), in the order\'s currency. When the buyer has paid in full, we fix it in Indian rupees at the exchange rate of the buyer\'s payment — it does not change after that. We pay you that rupee amount. We pay all bank charges.', // D-470
            AssociatePayoutService::howFixedBox(['based_in' => 'india'])['text']);
        // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.4): abroad too, fixed in rupees and sent; his bank converts it.
        self::assertSame('Your commission is a percentage of the value of the goods (FOB), in the order\'s currency. When the buyer has paid in full, we fix it in Indian rupees at the exchange rate of the buyer\'s payment — it does not change after that. We send you that rupee amount; your bank turns it into your currency at its own exchange rate. All charges until the money reaches your bank are ours; your own bank\'s charges for receiving and converting it are yours.',
            AssociatePayoutService::howFixedBox(['based_in' => 'abroad', 'currency_code' => 'USD'])['text']);
        // D-470: SHA removed — a stored SHA setting is ignored; always OUR.
        IncentiveRepository::setSetting('associate_abroad_charges', 'SHA', $this->admin);
        self::assertSame('OUR', \App\Services\AssociateCommission::settings()['abroad_charges']);
        IncentiveRepository::setSetting('associate_abroad_charges', 'OUR', $this->admin);

        // Abroad (D-469): the notice gives the fixed rupees, the order-currency amount and the rate; paid by SWIFT, his bank converts it.
        [$a, $client] = $this->associate('abroad', 'USD');
        $orderId = $this->order($client);
        self::assertTrue(AssociatePayoutService::autoFix($orderId));
        $msg = $this->lastNotice($a);
        self::assertStringContainsString('Your commission is ₹104,312.50 (USD 1,250.00: 7% of the invoice value of the goods, at an exchange rate of ₹', $msg);
        self::assertStringContainsString('the exchange rate of the buyer\'s payment). This amount will not change, even if the exchange rate changes. It is due on 12 Dec 2026. We will pay it on 05 Jan 2027 into your checked bank account by SWIFT, after deducting any tax (TDS) the law requires; your bank turns it into your currency at its own exchange rate. Please upload your invoice for this commission under "My commission". All charges until the money reaches your bank are ours; your own bank\'s charges for receiving and converting it are yours.', $msg);

        // Portal totals: the order currency.
        $t = AssociatePortalRepository::totals($a, 24, '2027-01-01');
        self::assertSame('USD 1,250.00', AssociatePortalRepository::fcText($t['fc']['waiting']));
        self::assertSame('USD 0.00', AssociatePortalRepository::fcText($t['fc']['paid']));
        $p = $this->payout($orderId);
        // D-292 (owner 11 Nov 2026): the associate's status wording.
        self::assertSame('Earned — to be paid on 05 Jan 2027', AssociatePortalRepository::payoutLabel($p, false, '', '2026-11-20'));
        self::assertSame('Earned — to be paid on 05 Jan 2027', AssociatePortalRepository::payoutLabel($p, false, '', '2026-12-20'));
    }

    public function testEveryAssociateIsPaidInRupees(): void
    {
        // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4): India and abroad are both saved as INR, whatever is posted.
        foreach ([['india', 'USD'], ['abroad', 'EUR']] as [$basedIn, $posted]) {
            $_POST = ['name' => 'D264 Paid In ' . $basedIn, 'based_in' => $basedIn, 'country' => 'India', 'phone' => '+91-0000000000', 'address' => 'Demo residence, 2 Demo Street, Pune 411001, India', 'currency_code' => $posted, 'commission_mode' => 'ladder', 'email' => 'd264-' . $basedIn . '-' . bin2hex(random_bytes(3)) . '@email.com'];
            $_SESSION['_csrf_token'] = 't';
            (new AssociateAdminController())->save([]);
            $stmt = Database::connection()->prepare('SELECT currency_code FROM associates WHERE email = :e');
            $stmt->execute(['e' => $_POST['email']]);
            self::assertSame('INR', $stmt->fetchColumn(), $basedIn);
        }
        self::assertSame('INR', AssociatePayoutService::payCurrency(['based_in' => 'abroad', 'currency_code' => 'USD']));
    }

    public function testAbroadThePaymentIsTheFixedRupeesAndOnlyTheChargesAreACost(): void
    {
        // D-469: abroad too, the fixed rupees are sent by SWIFT — no exchange difference, only the transfer charges.
        [$a, $client] = $this->associate('abroad', 'USD');
        $orderId = $this->order($client);
        AssociatePayoutService::autoFix($orderId);
        $p = $this->payout($orderId);
        Database::connection()->prepare("UPDATE incentive_payouts SET status = 'paid', paid_on = '2026-12-05', paid_inr = 104312.50, tds_inr = 0, paid_reference = 'FT2612050001' WHERE id = :id")->execute(['id' => $p['id']]);
        AssociatePayoutService::recordPaymentCosts((int) $p['id'], 105125.00, 1850.00);
        $p = $this->payout($orderId);
        self::assertSame([null, '1850.00', '1850.00'], [$p['bank_debited_inr'], $p['bank_charges_inr'], $p['payout_difference_inr']]);
        $order = \App\Repositories\OrderRepository::find($orderId);
        self::assertSame('Associate commission payout — ' . $order['order_reference'] . ' — ' . AssociateRepository::find($a)['name'] . ' — ₹104,312.50 paid, SWIFT ref FT2612050001; transfer charges ₹1,850.00',
            AssociatePayoutService::payoutCostDescription($p));
        self::assertSame(104312.50, round((float) IncentiveRepository::costEntries($orderId)['associate']['amount_inr'], 2), 'the order keeps the fixed commission');

        // India: the bank charges only, never deducted.
        self::assertSame(15.00, AssociatePayoutService::payoutDifference(['amount_inr' => 104312.50, 'tds_inr' => 2086.25], null, 15.00, true));
    }

    public function testThePaymentAdviceAbroadIsInRupeesAndSaysTheBankConvertsIt(): void
    {
        // D-469 (owner 4 Dec 2026, confirmed twice): the Commission Payment Advice of an associate abroad shows the rupees sent.
        [$a, $client] = $this->associate('abroad', 'USD');
        $orderId = $this->order($client);
        AssociatePayoutService::autoFix($orderId);
        $p = $this->payout($orderId);
        Database::connection()->prepare("UPDATE incentive_payouts SET status = 'paid', paid_on = '2027-01-05', paid_inr = 104312.50, tds_inr = 0, paid_reference = 'FT2701050001' WHERE id = :id")->execute(['id' => $p['id']]);
        $adviceId = \App\Services\AssociatePaymentAdvice::afterPaid([(int) $p['id']], $this->admin)[0];
        $ctx = json_decode((string) Database::connection()->query('SELECT context_json FROM associate_payment_advices WHERE id = ' . (int) $adviceId)->fetchColumn(), true);
        self::assertSame(['INR', '₹1,04,312.50', '₹1,04,312.50', 'Bank transfer (SWIFT)'], [$ctx['currency'], $ctx['total_gross'], $ctx['total_paid'], $ctx['paid_via']]);
        self::assertSame('PAID: ₹1,04,312.50 was transferred to your bank account on 05 Jan 2027 (bank ref FT2701050001). Your bank converts it into your currency.', $ctx['headline']);

        // A payment sent abroad in USD before D-469 (rupees debited recorded) keeps its currency.
        $ctx2 = \App\Services\AssociatePaymentAdvice::context([array_merge($this->payout($orderId), ['bank_debited_inr' => '105125.00', 'order_reference' => 'X', 'client_id' => $client, 'order_currency' => 'USD', 'associate_rate_pct' => null])], 'N', 0, null);
        self::assertSame('USD', $ctx2['currency']);
        self::assertStringNotContainsString('Your bank converts it', $ctx2['headline']);
    }

    public function testTheTransferChargesAreACostOfTheOrdersSplitByCommission(): void
    {
        // D-470 (owner 4 Dec 2026, confirmed twice): one bank transfer pays two orders; its ₹1,850 charges go on the orders.
        [$a, $client] = $this->associate('abroad', 'USD');
        $o1 = $this->order($client);
        $o2 = $this->order($client);
        AssociatePayoutService::autoFix($o1);
        AssociatePayoutService::autoFix($o2);
        $p1 = $this->payout($o1);
        $p2 = $this->payout($o2);
        foreach ([$p1, $p2] as $p) {
            Database::connection()->prepare("UPDATE incentive_payouts SET status = 'paid', paid_on = '2027-01-05', paid_inr = amount_inr, tds_inr = 0, paid_reference = 'FT2701050009', paid_by = :u WHERE id = :id")
                ->execute(['u' => $this->admin, 'id' => $p['id']]);
        }
        AssociatePayoutService::recordPaymentCosts((int) $p1['id'], null, 1850.00);
        AssociatePayoutService::recordPaymentCosts((int) $p2['id'], null, null);
        $rows = Database::connection()->query("SELECT order_id, category, description, amount_inr, paid_from FROM order_cost_entries WHERE order_id IN ({$o1}, {$o2}) AND category = 'bank_charges' ORDER BY order_id")->fetchAll();
        $name = AssociateRepository::find($a)['name'];
        self::assertSame([
            [$o1, 'bank_charges', "Associate commission — transfer charges (SWIFT ref FT2701050009) — {$name}", '925.00', 'company_account'],
            [$o2, 'bank_charges', "Associate commission — transfer charges (SWIFT ref FT2701050009) — {$name}", '925.00', 'company_account'],
        ], array_map(static fn (array $r): array => [(int) $r['order_id'], $r['category'], $r['description'], $r['amount_inr'], $r['paid_from']], $rows));
        // Recording it again does not double it.
        AssociatePayoutService::recordPaymentCosts((int) $p1['id'], null, 1850.00);
        self::assertSame('1850.00', (string) Database::connection()->query("SELECT SUM(amount_inr) FROM order_cost_entries WHERE order_id IN ({$o1}, {$o2}) AND category = 'bank_charges'")->fetchColumn());
        // Never sent to Zoho as an expense: Zoho keeps the one payout-cost journal.
        self::assertNotContains('bank_charges', \App\Repositories\OrderCostEntryRepository::ZOHO_CATEGORIES);
        // Section 4 of the advice (D-470): abroad says who pays which charges; India keeps "NexaCrest pays all bank charges".
        $ctx = \App\Services\AssociatePaymentAdvice::context([array_merge($this->payout($o1), ['order_reference' => 'X', 'client_id' => $client, 'order_currency' => 'USD', 'associate_rate_pct' => null])], 'N', 0, null);
        self::assertSame('Each commission is your % of the value of the goods (FOB) of the order, fixed in Indian rupees when the buyer paid the order in full, at the exchange rate of the buyer\'s payment. It does not change later. All charges until the money reaches your bank are ours; your own bank\'s charges for receiving and converting it are yours.', $ctx['how_text']);
        self::assertStringEndsWith('It does not change later. NexaCrest pays all bank charges.', \App\Services\AssociatePaymentAdvice::HOW_TEXT_INDIA);
    }

    public function testClaimHoldsAndReleasesAndASettlementRecomputesAtTheSameFixedRate(): void
    {
        [$a, $client] = $this->associate();
        $orderId = $this->order($client);
        AssociatePayoutService::autoFix($orderId);
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO order_complaints (order_id, client_id, description, status, created_at) VALUES (:o, :c, 'Two slabs cracked', 'open', '2026-11-20 10:00:00')")->execute(['o' => $orderId, 'c' => $client]);
        self::assertSame(1, AssociatePayoutService::daily('2026-11-21')['held']);
        self::assertSame(['held', AssociatePayoutService::CLAIM_HOLD_REASON], [$this->payout($orderId)['status'], $this->payout($orderId)['hold_reason']]);

        // The claim is settled with an agreed USD 357.14 off the goods: 7% of USD 17,500.00 = USD 1,225.00 at the same ₹83.45.
        $pdo->prepare("INSERT INTO order_payment_shortfalls (order_id, leg, expected_amount, received_amount, shortfall_amount, treatment, reason, approved_by, settlement_kind)
                       VALUES (:o, 'balance', 12857.14, 12500.00, 357.14, 'written_off', 'Claim settled for two cracked slabs', :u, 'claim_settled')")->execute(['o' => $orderId, 'u' => $this->admin]);
        $pdo->prepare("UPDATE order_complaints SET status = 'resolved', resolved_at = NOW() WHERE order_id = :o")->execute(['o' => $orderId]);
        $out = AssociatePayoutService::daily('2026-11-25');
        self::assertSame([1, 1], [$out['recomputed'], $out['released']]);
        $p = $this->payout($orderId);
        self::assertSame(['1225.00', '102226.25', '83.450000', 'due'], [$p['amount_fc'], $p['amount_inr'], $p['fixed_rate'], $p['status']]);
        self::assertSame(102226.25, round((float) IncentiveRepository::costEntries($orderId)['associate']['amount_inr'], 2));
        $order = \App\Repositories\OrderRepository::find($orderId);
        self::assertStringContainsString('Order ' . $order['order_reference'] . ': after an agreed discount or a settled buyer claim, your commission is now USD 1,225.00 = ₹102,226.25, at the same fixed rate of ₹83.45 per USD.',
            implode("\n", Database::connection()->query("SELECT message FROM associate_events WHERE associate_id = {$a}")->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testTheMdChangesAFixedCommissionWithAReasonAtTheSameRate(): void
    {
        [$a, $client] = $this->associate();
        $orderId = $this->order($client);
        AssociatePayoutService::autoFix($orderId);
        $md = \App\Repositories\UserRepository::findById($this->admin) ?? ['id' => $this->admin];
        self::assertSame('Say why the commission is changed (10 to 500 characters).', AssociatePayoutService::changeCommission($orderId, '1000', 'short', $md));
        self::assertNull(AssociatePayoutService::changeCommission($orderId, '1000', 'Agreed with the associate after the late claim', $md));
        $p = $this->payout($orderId);
        self::assertSame(['1000.00', '83450.00'], [$p['amount_fc'], $p['amount_inr']]);
        $c = AssociateCommission::forOrder($orderId);
        self::assertSame([1000.0, 83450.0, true], [$c['amount_fc'], $c['amount_inr'], $c['override']]);
        self::assertSame(1, (int) Database::connection()->query("SELECT COUNT(*) FROM audit_log WHERE action_type = 'ASSOCIATE_COMMISSION_CHANGED' AND entity_id = " . (int) $p['id'])->fetchColumn());
        Database::connection()->prepare("UPDATE incentive_payouts SET status = 'paid', paid_on = '2027-01-05', paid_inr = 81781.00 WHERE id = :id")->execute(['id' => $p['id']]);
        self::assertSame('This commission is already paid, so it can no longer be changed.', AssociatePayoutService::changeCommission($orderId, '900', 'Second thoughts after the payment', $md));
    }

    public function testSmallAmountsAbroadCarryToTheNextRun(): void
    {
        [, $client] = $this->associate('abroad', 'USD');
        $orderId = $this->order($client);
        AssociatePayoutService::autoFix($orderId);
        $p = $this->payout($orderId);
        Database::connection()->prepare("UPDATE incentive_payouts SET amount_fc = 60.00, amount_inr = 5007.00, payout_run_on = '2027-01-05' WHERE id = :id")->execute(['id' => $p['id']]);
        self::assertGreaterThanOrEqual(1, AssociatePayoutService::carrySmallAbroad('2027-01-05'), 'this payout at least (the shared test database may hold others on that run)');
        $p = $this->payout($orderId);
        self::assertSame(['2027-02-05', '2027-02', 'Carried to the next payout run: the amount due is below the USD 100 minimum for a transfer abroad.'], [$p['payout_run_on'], $p['incentive_month'], $p['note']]);
    }
}
