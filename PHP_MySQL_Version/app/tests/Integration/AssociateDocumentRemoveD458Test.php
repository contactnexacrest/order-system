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
use App\Tests\Support\DbTestCase;

/**
 * D-458 (owner 4 Dec 2026): an associate removes his own upload while it is still Pending; once NexaCrest has accepted or
 * rejected it, or NexaCrest uploaded it, it stays. The file is kept and the Audit Log records the removal.
 * Node twin: associateDocumentRemoveD458.test.js.
 */
final class AssociateDocumentRemoveD458Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $staff;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__d458-routes-build__';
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
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        parent::tearDown();
    }

    /** @return array{body: string, flash: ?string} */
    private function call(string $method, string $path, array $post = []): array
    {
        Flash::pull();
        $_POST = $method === 'POST' ? $post + ['_csrf' => Csrf::token()] : [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        http_response_code(200);
        ob_start();
        try {
            self::router()->dispatch($method, $path);
        } finally {
            $body = (string) ob_get_clean();
        }
        $all = Flash::pull();
        return ['body' => $body, 'flash' => (end($all) ?: [])['message'] ?? null];
    }

    private function doc(int $associateId, string $kind, bool $byAssociate): int
    {
        $pdo = Database::connection();
        $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'rm-" . bin2hex(random_bytes(5)) . ".pdf', 'x.pdf', 10, 'application/pdf')");
        return AssociateDocumentRepository::add($associateId, $kind, (int) $pdo->lastInsertId(), null, null, $byAssociate, $byAssociate ? null : $this->staff);
    }

    public function testHeRemovesHisOwnPendingUploadOnly(): void
    {
        $id = AssociateRepository::create(['name' => 'D458 Associate ' . bin2hex(random_bytes(3)), 'based_in' => 'abroad', 'currency_code' => 'USD',
            'email' => 'd458-' . bin2hex(random_bytes(4)) . '@email.com', 'status' => 'active', 'portal_enabled' => 1], $this->staff);
        Database::connection()->exec("UPDATE associates SET portal_enabled = 1 WHERE id = {$id}");
        \App\Services\AssociateCodeService::issue($id, 'R' . strtoupper(bin2hex(random_bytes(3))));
        $pending = $this->doc($id, 'address', true);
        $checked = $this->doc($id, 'bank_proof', true);
        $ours = $this->doc($id, 'agreement', false);
        $other = AssociateRepository::create(['name' => 'D458 Other ' . bin2hex(random_bytes(3)), 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'd458o-' . bin2hex(random_bytes(4)) . '@email.com', 'status' => 'active', 'portal_enabled' => 1], $this->staff);
        $notHis = $this->doc($other, 'address', true);
        self::assertNull(AssociateKyc::review(AssociateRepository::find($id), $checked, 'accept', '', $this->staff));

        $_SESSION = ['_associate_portal_id' => $id];
        $page = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('action="/associate/documents/' . $pending . '/remove"', $page);
        self::assertStringNotContainsString('/associate/documents/' . $checked . '/remove', $page, 'accepted: stays');
        self::assertStringNotContainsString('/associate/documents/' . $ours . '/remove', $page, 'uploaded by NexaCrest: stays');
        self::assertStringContainsString('data-confirm="Remove this Address proof?', $page);

        foreach ([$checked, $ours, $notHis] as $refused) {
            $r = $this->call('POST', '/associate/documents/' . $refused . '/remove');
            self::assertStringContainsString('Only a document you uploaded that NexaCrest has not checked yet', (string) $r['flash']);
        }
        self::assertSame('received', AssociateDocumentRepository::find($notHis)['status']);

        $r = $this->call('POST', '/associate/documents/' . $pending . '/remove');
        self::assertSame('Address proof removed.', $r['flash']);
        $row = AssociateDocumentRepository::find($pending);
        self::assertSame('removed', $row['status'], 'the row and its file are kept');
        self::assertNotNull($row['removed_at']);
        self::assertNotContains($pending, array_map('intval', array_column(AssociateDocumentRepository::forAssociate($id), 'id')), 'no longer listed (portal and staff)');
        $audit = Database::connection()->query("SELECT new_value, reason FROM audit_log WHERE action_type = 'ASSOCIATE_DOCUMENT_REMOVED' AND entity_id = {$pending}")->fetch();
        self::assertSame('removed', $audit['new_value']);
        self::assertStringContainsString('Address proof', (string) $audit['reason']);
        self::assertSame('Document not found.', AssociateKyc::review(AssociateRepository::find($id), $pending, 'accept', '', $this->staff), 'staff cannot accept a removed one');
        $this->call('GET', '/associate/documents/' . $pending);
        self::assertSame(404, http_response_code());
    }

    public function testStaffCorrectADocumentNumberButNotBankOrPayment(): void
    {
        // Owner 4 Dec 2026: staff add or correct a document's number (and the ID type) — e.g. an ID uploaded without its number — but not bank or payment papers.
        $id = AssociateRepository::create(['name' => 'D458 Ref ' . bin2hex(random_bytes(3)), 'based_in' => 'abroad', 'currency_code' => 'USD',
            'email' => 'd458r-' . bin2hex(random_bytes(4)) . '@email.com', 'status' => 'invited', 'portal_enabled' => 1], $this->staff);
        $idDoc = $this->doc($id, 'identity', true);
        $bank = $this->doc($id, 'bank_proof', true);
        $a = AssociateRepository::find($id);
        self::assertSame('ID document — copy provided, number not available', \App\Services\AssociateAgreementFill::idDocument($id), 'D-502: on file without a number');
        self::assertTrue(\App\Services\AssociateAgreementFill::hasIdUpload($id), 'owner 4 Dec 2026: uploaded without a number');
        self::assertSame([], array_values(array_filter(\App\Services\AssociateAgreementFill::associateToDo($a), static fn (string $t): bool => str_contains($t, 'ID proof'))), 'the associate is not asked again — NexaCrest adds the number');
        self::assertStringStartsWith('Choose the type of ID document', (string) AssociateKyc::correctReference($a, $idDoc, 'Z1234567', '', $this->staff));
        self::assertNull(AssociateKyc::correctReference($a, $idDoc, 'z1234567', 'passport', $this->staff));
        self::assertSame('Passport — Z1234567', \App\Services\AssociateAgreementFill::idDocument($id));
        self::assertSame('Nothing changed.', AssociateKyc::correctReference($a, $idDoc, 'Z1234567', 'passport', $this->staff));
        self::assertSame('The number of a bank or payment document cannot be changed here.', AssociateKyc::correctReference($a, $bank, '1234', '', $this->staff));
        $audit = Database::connection()->query("SELECT old_value, new_value FROM audit_log WHERE action_type = 'ASSOCIATE_DOCUMENT_REFERENCE_CHANGED' AND entity_id = {$idDoc}")->fetch();
        self::assertSame(['', 'passport Z1234567'], [(string) $audit['old_value'], $audit['new_value']]);

        // The staff page offers "Add number" / "Edit" on the ID, not on the bank proof; the route saves it.
        Database::connection()->exec("UPDATE users SET is_super_admin = 1 WHERE id = {$this->staff}");
        $_SESSION = ['_auth_user_id' => $this->staff, '_session_version' => \App\Services\AuthService::sessionVersion() ?? 0];
        \App\Services\PermissionService::resetCache();
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('action="/associates/' . $id . '/documents/' . $idDoc . '/reference"', $page);
        self::assertStringNotContainsString('/documents/' . $bank . '/reference', $page);
        $r = $this->call('POST', '/associates/' . $id . '/documents/' . $idDoc . '/reference', ['reference' => 'AB-12/345', 'id_doc_type' => 'national_id']);
        self::assertSame('Document number saved.', $r['flash']);
        self::assertSame('National ID card — AB-12/345', \App\Services\AssociateAgreementFill::idDocument($id));
    }
}
