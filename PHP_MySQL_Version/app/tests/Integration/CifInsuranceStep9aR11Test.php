<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\OrderController;
use App\Helpers\Flash;
use App\Repositories\LogisticsPartnerRepository;
use App\Repositories\OrderFreightRepository;
use App\Services\StageGateService;
use App\Tests\Support\DbTestCase;

/**
 * QA Round 11, R11-N03 and R11-N17 (= R10-N02), D-402 / D-405: on a CIF order Step 9a refuses an empty insurance
 * (the Freight Debit Note bills it to the buyer), keeps a typed 0 (as Node), and the box starts with the order's
 * calculated insurance. Node twin: cifInsuranceStep9aR11.test.js.
 */
final class CifInsuranceStep9aR11Test extends DbTestCase
{
    private int $orderId;
    private int $partnerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orderId = $this->createTestOrder($this->createTestClient(), 'CIF');
        for ($stage = 1; $stage <= 5; $stage++) {
            StageGateService::passAndUnlockNext($this->orderId, $stage, null);
        }
        $_SESSION = ['_auth_user_id' => $this->createTestUser('Admin')];
        $this->partnerId = LogisticsPartnerRepository::create(['partner_name' => 'R11 Forwarder', 'service_type' => 'freight_forwarder'], (int) $_SESSION['_auth_user_id']);
        Flash::pull();
    }

    private function save(string $insurance): array
    {
        $_POST = ['confirmed_freight_rate' => '950', 'insurance_amount' => $insurance, 'freight_forwarder_partner_id' => (string) $this->partnerId];
        ob_start();
        (new OrderController())->saveFreightTerms(['id' => (string) $this->orderId]);
        ob_end_clean();
        $flash = Flash::pull();
        return end($flash) ?: ['type' => '', 'message' => ''];
    }

    public function testEmptyInsuranceIsRefusedOnCif(): void
    {
        $r = $this->save('  ');
        self::assertSame('error', $r['type']);
        self::assertStringContainsString('Enter the insurance amount for this CIF order (0 if there is no insurance)', $r['message']);
        self::assertNull(OrderFreightRepository::find($this->orderId));
    }

    public function testATypedZeroIsKept(): void
    {
        self::assertSame('success', $this->save('0')['type']);
        $f = OrderFreightRepository::find($this->orderId);
        self::assertNotNull($f['insurance_amount']);
        self::assertSame(0.0, (float) $f['insurance_amount']);
    }

    public function testTheFormIsPrefilledWithTheCalculatedInsurance(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/views/orders/show.php');
        self::assertStringContainsString('name="insurance_amount" required', $src);
        self::assertStringContainsString("value=\"<?= htmlspecialchars((string) (\$order['indicative_insurance_amount'] ?? '')) ?>\"", $src);
    }
}
