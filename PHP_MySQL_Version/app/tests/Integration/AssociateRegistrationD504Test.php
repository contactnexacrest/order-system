<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateDocumentRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateKyc;
use App\Services\AssociatePortalView;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-504 (owner 5 Dec 2026: light start, "A"; "at the time of registration only we should ask for ID and address proof";
 * registration mockups approved): to start = his address, (India) his PAN, ID proof and address proof — then the
 * agreement; video KYC, PAN card, GST certificate and bank proof are needed only before his first payout.
 * The file upload itself is exercised in the Node twin (tests/integration/associateRegistrationD504.test.js) — PHP's
 * move_uploaded_file() cannot be faked in a CLI test.
 */
final class AssociateRegistrationD504Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $staff;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__associate-d504-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::router();
        $this->staff = $this->createTestUser('Admin');
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_FILES = [];
        parent::tearDown();
    }

    private function call(string $method, string $path, array $post = []): string
    {
        $_GET = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        $_POST = $post + ($method === 'POST' ? ['_csrf' => Csrf::token()] : []);
        $_FILES = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch($method, (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $body = (string) ob_get_clean();
        }
        return $body;
    }

    private function invited(string $basedIn = 'india'): array
    {
        $id = AssociateRepository::create(['name' => 'D504 Assoc ' . bin2hex(random_bytes(3)), 'based_in' => $basedIn, 'currency_code' => 'INR',
            'country' => $basedIn === 'india' ? 'India' : 'Netherlands', 'email' => 'd504-' . bin2hex(random_bytes(4)) . '@assoc.test', 'phone' => '+91-0000000000', 'status' => 'invited'], $this->staff);
        Database::connection()->exec("UPDATE associates SET portal_enabled = 1 WHERE id = {$id}");
        $_SESSION = ['_associate_portal_id' => $id];
        return AssociateRepository::find($id);
    }

    private function addDoc(int $id, string $kind, string $status = 'pending', ?string $ref = null): void
    {
        Database::connection()->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'd504-" . bin2hex(random_bytes(5)) . ".pdf', 'p.pdf', 10, 'application/pdf')");
        $fileId = (int) Database::connection()->lastInsertId();
        AssociateDocumentRepository::add($id, $kind, $fileId, null, $ref, true, null, $kind === 'identity' ? 'passport' : null);
        if ($status !== 'pending') {
            Database::connection()->exec("UPDATE associate_documents SET status = '{$status}' WHERE associate_id = {$id} AND kind = '{$kind}'");
        }
    }

    public function testTheRegistrationPageAsksForDetailsIdProofAndAddressProof(): void
    {
        $a = $this->invited();
        self::assertTrue(AssociateKyc::needsRegistration($a));
        $html = $this->call('GET', '/associate/registration');
        foreach (['<h1>Finish your registration</h1>', 'name="phone"', 'name="address"', 'name="pan"', 'name="gstin"', 'name="id_kind"', 'name="id_doc_type"',
            'name="id_reference"', 'name="id_file"', 'name="address_file"', 'data-required-unless-ticked="id_shows_address"', 'name="id_shows_address"',
            'Send for checking', 'Save and finish later', 'formnovalidate', 'before your first payment'] as $needle) {
            self::assertStringContainsString($needle, $html, $needle);
        }
        self::assertStringNotContainsString('name="tax_id"', $html, 'India: PAN and GSTIN, no Tax ID');
        $abroad = $this->invited('abroad');
        $html = $this->call('GET', '/associate/registration');
        self::assertStringContainsString('name="tax_id"', $html);
        self::assertStringNotContainsString('name="pan"', $html);
        self::assertStringNotContainsString('name="id_kind"', $html, 'abroad: an ID document, no Aadhaar choice');
        self::assertStringNotContainsString('Aadhaar', $html, 'abroad: no Aadhaar hint either');
        self::assertStringContainsString('Your bank details and a short video KYC come later', $html);
        unset($abroad);
    }

    public function testSaveAndFinishLaterKeepsTheDetailsAndSendForCheckingNeedsTheProofs(): void
    {
        $a = $this->invited();
        $this->call('POST', '/associate/registration', ['later' => '1', 'phone' => '+91-0000000000', 'address' => '12 Demo Street, City 000000, India', 'pan' => 'abcde1234f']);
        $a = AssociateRepository::find((int) $a['id']);
        self::assertSame(['12 Demo Street, City 000000, India', 'ABCDE1234F'], [$a['address'], $a['pan']]);
        self::assertSame(1, $_SESSION['associate_registration_later'] ?? null);
        self::assertSame('Saved — you can finish your registration any time from Home.', Flash::pull()[0]['message'] ?? null);

        $this->call('POST', '/associate/registration', ['phone' => '+91-0000000000', 'address' => '12 Demo Street, City 000000, India']);
        self::assertSame('Upload your ID proof.', Flash::pull()[0]['message'] ?? null);
        $this->addDoc((int) $a['id'], 'aadhaar', 'pending', 'XXXX XXXX 1234');
        $this->call('POST', '/associate/registration', ['phone' => '+91-0000000000', 'address' => '12 Demo Street, City 000000, India']);
        self::assertSame('Upload your address proof, or tick "My ID proof also shows my address".', Flash::pull()[0]['message'] ?? null);
        self::assertTrue(AssociateKyc::needsRegistration(AssociateRepository::find((int) $a['id'])));
        $this->addDoc((int) $a['id'], 'address');
        self::assertFalse(AssociateKyc::needsRegistration(AssociateRepository::find((int) $a['id'])), 'sent: both proofs on file, being checked');
        $html = $this->call('GET', '/associate/registration');
        self::assertStringContainsString('data-reg-id-on-file', $html);
        self::assertStringContainsString('data-reg-address-on-file', $html);
        self::assertStringContainsString('data-registration-sent', $html);
    }

    public function testTheAgreementWaitsOnlyForTheStartItemsAndPayoutsForTheRest(): void
    {
        $a = $this->invited();
        $id = (int) $a['id'];
        Database::connection()->prepare("UPDATE associates SET address = '12 Demo Street, City 000000, India', pan = 'ABCDE1234F' WHERE id = :id")->execute(['id' => $id]);
        $this->addDoc($id, 'aadhaar', 'accepted', 'XXXX XXXX 1234');
        self::assertSame(['Address proof'], AssociateKyc::missingToStart(AssociateRepository::find($id)));
        self::assertFalse(AssociateKyc::complete(AssociateRepository::find($id)));
        $this->addDoc($id, 'address', 'accepted');
        $a = AssociateRepository::find($id);
        self::assertSame([], AssociateKyc::missingToStart($a));
        self::assertTrue(AssociateKyc::complete($a), 'the agreement can be made available — no video KYC or PAN card needed yet');
        self::assertSame(['PAN card', AssociateKyc::VIDEO_LABEL], AssociateKyc::missingBeforePayout($a));
        self::assertContains(AssociateKyc::VIDEO_LABEL, AssociateKyc::missingForPayout($a), 'payouts still wait for the video KYC');
        self::assertContains('PAN card', AssociateKyc::missingForPayout($a));
        self::assertSame([AssociateKyc::AGREEMENT_LABEL], AssociateKyc::missingForActive($a), 'Active once the agreement is signed by both');
        $steps = AssociatePortalView::steps($a);
        self::assertSame(['details', 'documents', 'agreement', 'payout'], array_column($steps['items'], 'key'));
        self::assertSame([true, true, false, false], array_column($steps['items'], 'done'));
        self::assertStringContainsString('video KYC', $steps['items'][3]['detail']);
    }

    public function testHomeSendsANewAssociateToRegistrationUnlessHeChoseToLookAround(): void
    {
        $a = $this->invited();
        $body = $this->call('GET', '/associate');
        self::assertSame('', trim($body), 'redirected to the registration page');
        $this->call('GET', '/associate/registration?later=1');
        self::assertSame(1, $_SESSION['associate_registration_later'] ?? null);
        self::assertStringContainsString('Finish your registration', $this->call('GET', '/associate'), 'Home, with the to-do to finish it');
        unset($a);
    }
}
