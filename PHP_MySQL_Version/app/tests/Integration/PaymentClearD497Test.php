<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Services\MakerCheckerGuard;
use App\Services\PartPaymentService;
use App\Services\PermissionService;
use App\Services\SelfApprovalRules;
use App\Tests\Support\DbTestCase;

/**
 * D-497 (4 Dec 2026, owner: "Finance only, sales doesn't need buyers payment" and
 * "A, MD/ED can be the second person"): buyer payments are Finance only, and the
 * person who recorded a buyer payment does not also clear it — a second Accounts /
 * Finance person, or the MD or ED, clears it. Admin › Self-approval rules
 * (payment_clear, default MD and ED as every D-221 rule) decides who may clear their own.
 *
 * The test database ticks Admin for payment_clear (DbTestCase) so older tests that
 * record and clear as one Admin keep working; this test removes that row and checks
 * the real rule, then puts it back.
 */
final class PaymentClearD497Test extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Database::connection()->exec("DELETE sar FROM self_approval_rules sar JOIN roles r ON r.id = sar.role_id WHERE sar.rule_key = 'payment_clear' AND r.name = 'Admin'");
    }

    protected function tearDown(): void
    {
        Database::connection()->exec("INSERT INTO self_approval_rules (rule_key, role_id) SELECT 'payment_clear', r.id FROM roles r WHERE r.name = 'Admin'
            AND NOT EXISTS (SELECT 1 FROM self_approval_rules x WHERE x.rule_key = 'payment_clear' AND x.role_id = r.id)");
        PermissionService::resetCache();
        parent::tearDown();
    }

    /** @return array{id:int, role_id:?int} */
    private function user(int $id): array
    {
        $stmt = Database::connection()->prepare('SELECT id, role_id FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return ['id' => (int) $row['id'], 'role_id' => $row['role_id'] !== null ? (int) $row['role_id'] : null];
    }

    /** An order whose advance was received in full, recorded by $recorder. */
    private function advanceRecordedBy(int $recorder): int
    {
        $orderId = $this->createTestOrder($this->createTestClient());
        Database::connection()->prepare("INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, inr_credited, bank_reference, recorded_by)
            VALUES (:o, 'advance', 1000, '2026-12-01', 90, 90000, :ref, :u)")->execute(['o' => $orderId, 'ref' => 'UTR-D497-' . $orderId, 'u' => $recorder]);
        return $orderId;
    }

    public function testTheOneWhoRecordedDoesNotClearASecondFinancePersonDoes(): void
    {
        $accounts = $this->createTestUser('Accounts Executive');
        $orderId = $this->advanceRecordedBy($accounts);

        self::assertSame(['error' => PartPaymentService::SAME_PERSON], PartPaymentService::clearCheck($orderId, 'advance', null, $this->user($accounts), ''));
        self::assertSame('You recorded this payment yourself — another person must clear it: a second Accounts / Finance person, or the MD or ED (D-076).', PartPaymentService::SAME_PERSON);

        self::assertSame(['short' => null], PartPaymentService::clearCheck($orderId, 'advance', null, $this->user($this->createTestUser('Accounts Executive')), ''), 'a second Accounts person');
        self::assertSame(['short' => null], PartPaymentService::clearCheck($orderId, 'advance', null, $this->user($this->createTestUser('Finance Manager')), ''), 'a Finance Manager');
        self::assertSame(['short' => null], PartPaymentService::clearCheck($orderId, 'advance', null, $this->user($this->createTestUser('Managing Director')), ''), 'the MD');
        self::assertSame(['short' => null], PartPaymentService::clearCheck($orderId, 'advance', null, $this->user($this->createTestUser('Executive Director')), ''), 'the ED');
    }

    public function testTheMdAndEdMayClearWhatTheyRecordedByDefaultOthersOnlyWhenTicked(): void
    {
        self::assertArrayHasKey('payment_clear', SelfApprovalRules::RULES);
        self::assertSame(['Executive Director', 'Managing Director'], (static function (array $n): array { sort($n); return $n; })(SelfApprovalRules::roleNames('payment_clear')));

        foreach (['Managing Director', 'Executive Director'] as $role) {
            $boss = $this->createTestUser($role);
            self::assertSame(['short' => null], PartPaymentService::clearCheck($this->advanceRecordedBy($boss), 'advance', null, $this->user($boss), ''), $role);
        }
        foreach (['Finance Manager', 'Admin'] as $role) {
            $u = $this->createTestUser($role);
            self::assertFalse(MakerCheckerGuard::selfApprovalAllowed('payment_clear', $u), $role);
            self::assertSame(['error' => PartPaymentService::SAME_PERSON], PartPaymentService::clearCheck($this->advanceRecordedBy($u), 'advance', null, $this->user($u), ''), $role);
        }
    }

    public function testBuyerPaymentsAreFinanceOnly(): void
    {
        foreach (['Export Executive', 'Sales/Export Manager', 'Sales Director'] as $role) {
            $u = $this->createTestUser($role);
            $user = $this->user($u);
            foreach (['view_buyer_payments', 'manage_payments', 'clear_payments'] as $key) {
                self::assertFalse(PermissionService::can($u, $user['role_id'], $key), "{$role}: {$key}");
                PermissionService::resetCache();
            }
            self::assertTrue(PermissionService::can($u, $user['role_id'], 'view_selling_prices'), "{$role} keeps the selling prices");
            PermissionService::resetCache();
        }
        foreach (['Accounts Executive', 'Finance Manager'] as $role) {
            $u = $this->createTestUser($role);
            $user = $this->user($u);
            foreach (['view_buyer_payments', 'manage_payments', 'clear_payments'] as $key) {
                self::assertTrue(PermissionService::can($u, $user['role_id'], $key), "{$role}: {$key}");
                PermissionService::resetCache();
            }
        }
    }
}
