<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\PriceRequestController;
use App\Repositories\PricingRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ProductSupplierRepository;
use App\Repositories\SpecRepository;
use App\Services\OrderLinePricing;
use App\Services\ProductSpecs;
use App\Tests\Support\DbTestCase;

/**
 * Found by the test run of 3 Dec 2026 (e2e 08): the New Order form asked for the line's quote without a
 * destination, so every new order was offered the Standard price; once saved the order took the client's
 * country (e.g. the Netherlands, Premium) and the line was below the lowest price. The quote for a new order
 * now uses the form's Country of destination, else the client's, and the chosen payment terms (D-441, D-443).
 * Node twin: tests/integration/newOrderMarketQuote.test.js.
 */
final class NewOrderMarketQuoteTest extends DbTestCase
{
    private int $md;
    private int $product;
    private int $client;
    private string $spec;

    protected function setUp(): void
    {
        parent::setUp();
        $_GET = [];
        $_SESSION = [];
        $this->md = $this->createTestUser('Managing Director');
        $_SESSION['_auth_user_id'] = $this->md;
        $this->product = ProductRepository::create(['name' => 'Market Quote Granite ' . bin2hex(random_bytes(3)), 'specifications' => 'Granite', 'hs_code' => '68022390', 'reference_unit' => 'SQM'], $this->md);
        PricingRepository::saveProductOverrides($this->product, ['pricing_margin_pct' => null, 'pricing_other_cost_mode' => 'pct', 'pricing_other_cost_value' => '0',
            'pricing_incentive_mode' => null, 'pricing_incentive_value' => null, 'pricing_buffer_pct' => null]);
        SpecRepository::setProductFields($this->product, null, 'slab,tile', null);
        $s = ProductSupplierRepository::create(['product_id' => $this->product, 'supplier_name' => 'Market Quote Quarry', 'location' => 'Test location', 'contact_person' => null,
            'contact_phone' => null, 'contact_email' => null, 'fob_source' => 'direct', 'fob_value' => 3280.0, 'factory_cost' => null, 'transportation_cost' => null,
            'packing_cost' => null, 'loading_cost' => null, 'cha_cost' => null, 'is_primary' => 1, 'notes' => null], $this->md);
        PricingRepository::setSupplierDates($s, date('Y-m-d'), null);
        $sel = [];
        foreach (ProductSpecs::offered(ProductRepository::find($this->product)) as $spec) {
            foreach ($spec['options'] as $o) {
                if (in_array($o['name'], ['Standard', 'Natural Polish'], true) && in_array($spec['name'], ['Grade / quality', 'Surface finish'], true)) {
                    $sel[(int) $spec['id']] = (int) $o['id'];
                }
            }
        }
        $this->spec = (string) json_encode($sel);
        $this->client = $this->createTestClient();
        Database::connection()->prepare("UPDATE clients SET country_of_destination = 'Netherlands', associate_id = NULL WHERE id = :id")->execute(['id' => $this->client]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_SESSION = [];
        parent::tearDown();
    }

    /** @return array<string, mixed> the JSON answer of GET /pricing/line-quote */
    private function ask(array $query): array
    {
        $_GET = ['product_id' => (string) $this->product, 'spec' => $this->spec] + $query;
        ob_start();
        (new PriceRequestController())->lineQuote([]);
        return json_decode((string) ob_get_clean(), true);
    }

    /** The service's own quote for a new order with that destination and those terms. */
    private function expected(?string $country, array $terms = []): array
    {
        $ctx = OrderLinePricing::context(['client_id' => $this->client, 'currency_code' => 'USD', 'country_of_destination' => $country] + $terms);
        return OrderLinePricing::lineQuote(ProductRepository::find($this->product), $ctx, OrderLinePricing::selectionInput($this->spec) ?? [], null, \App\Services\LineUnits::readSize([])[0], null, true);
    }

    private function preset(string $method, string $balance): int
    {
        return (int) Database::connection()->query('SELECT id FROM payment_presets WHERE payment_method = ' . Database::connection()->quote($method)
            . ' AND balance_trigger_option = ' . Database::connection()->quote($balance) . ' AND is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
    }

    public function testTheClientsCountryGivesThePremiumPriceOnTheNewOrderForm(): void
    {
        $standard = $this->ask([]);
        $premium = $this->ask(['client_id' => (string) $this->client]);
        self::assertTrue($standard['ok'] && $premium['ok']);
        self::assertSame($this->expected('Netherlands')['quote'], $premium['quote']);
        self::assertSame($this->expected('Netherlands')['floor'], $premium['floor']);
        self::assertGreaterThan($standard['quote'], $premium['quote'], 'Premium (+10 %) is above Standard');
    }

    public function testTheOrdersOwnCountryWinsAndAnUnknownCountryFallsBackToTheClients(): void
    {
        $gulf = $this->ask(['client_id' => (string) $this->client, 'country_of_destination' => 'United Arab Emirates']);
        self::assertSame($this->expected('United Arab Emirates')['quote'], $gulf['quote']);
        $unknown = $this->ask(['client_id' => (string) $this->client, 'country_of_destination' => 'Atlantis']);
        self::assertSame($this->expected('Netherlands')['quote'], $unknown['quote']);
    }

    public function testValuePricesNeedSecurePaymentTermsAsOnTheSavedOrder(): void
    {
        $lc = $this->preset('LC', 'B_AGAINST_BL');
        $postBl = $this->preset('CASH_ADVANCE', 'B_AGAINST_BL');
        $onLc = $this->ask(['client_id' => (string) $this->client, 'country_of_destination' => 'Pakistan', 'payment_preset_id' => (string) $lc]);
        $open = $this->ask(['client_id' => (string) $this->client, 'country_of_destination' => 'Pakistan', 'payment_preset_id' => (string) $postBl]);
        self::assertSame($this->expected('Pakistan', ['payment_method' => 'LC', 'balance_trigger_option' => 'B_AGAINST_BL'])['quote'], $onLc['quote']);
        self::assertSame($this->expected(null)['quote'], $open['quote'], 'D-443: without secure terms the Standard price');
        self::assertLessThan($open['quote'], $onLc['quote'], 'Value is below Standard');
    }
}
