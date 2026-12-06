<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateDocumentRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateStaffView;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-468 (owner 4 Dec 2026: "build staff associate page now"; mockups docs/mockups/2026-12-04-associate-page):
 * the staff associate page — "Next step to make him Active", five key facts, "Waiting for you", and tabs
 * (Overview · KYC & documents · Commission & agreement · Clients & links · Orders & payouts · Bank ·
 * Portal & access · Messages & history). Node twin: associateStaffPageD468.test.js.
 */
final class AssociateStaffPageD468Test extends DbTestCase
{
    private static ?Router $router = null;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__associate-d468-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        parent::tearDown();
    }

    public function testShortLabels(): void
    {
        self::assertSame('ID proof', AssociateStaffView::shortLabel('ID proof (Aadhaar card, passport or other ID document)'));
        self::assertSame(['check it', 'make it available', 'sign it for NexaCrest'], AssociateStaffView::STAFF_ACTIONS); // D-475
    }

    public function testTheStaffPageHasTheNextStepFactsWaitingAndTabs(): void
    {
        self::router();
        $staff = $this->createTestUser('Admin');
        Database::connection()->exec("UPDATE users SET is_super_admin = 1 WHERE id = {$staff}");
        $id = AssociateRepository::create(['name' => 'D468 Assoc ' . bin2hex(random_bytes(2)), 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'd468-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'invited'], $staff);
        AssociateDocumentRepository::add($id, 'pan', $this->createTestFile(), null, 'ABCDE1234F', true, null);

        $_SESSION = ['_auth_user_id' => $staff, '_session_version' => AuthService::sessionVersion() ?? 0];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = "/associates/{$id}";
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch('GET', "/associates/{$id}");
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<b>Next step to make the associate Active:</b>', $html);
        self::assertStringContainsString('PAN card — <a href="#documents">check it</a>', $html, 'a document to check is a link');
        self::assertStringContainsString('Address proof — <span class="muted">waiting for the associate</span>', $html, 'waiting for the associate is not a link');
        self::assertStringContainsString('data-key-facts', $html);
        self::assertStringContainsString('<span class="v">0 of 4 accepted</span><span class="s">1 waiting for you</span>', $html);
        self::assertStringContainsString('1 document uploaded — not checked yet', $html);
        self::assertStringContainsString('href="#change-status">Change status</a>', $html);
        foreach (['tab-overview', 'tab-kyc', 'tab-commission', 'tab-clients', 'tab-orders', 'tab-bank', 'tab-portal', 'tab-history'] as $panel) {
            self::assertStringContainsString('id="' . $panel . '" data-page-tab-panel', $html, $panel);
        }
        self::assertStringContainsString('KYC &amp; documents <span class="portal-count">1</span>', $html);
        self::assertStringContainsString('id="change-status"', $html);
    }
}
