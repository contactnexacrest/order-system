<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateBrandRepository;
use App\Repositories\AssociateDocumentRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociateBrands;
use App\Services\AssociateKyc;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-459 (owner 4 Dec 2026, changes D-252): the signed agreement is not a KYC item. KYC complete → the MD / ED sets the
 * commission and sends the generated agreement to his portal → he downloads it, signs it, uploads it → staff accept it
 * → with KYC complete and bank details verified he becomes Active by himself and his code and links work. Associates
 * already Active stay Active; payouts still need the signed agreement. Node twin: associateAgreementFlowD459.test.js.
 */
final class AssociateAgreementFlowD459Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $md;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__d459-routes-build__';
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
        AssociateBrands::reset();
        $this->md = $this->createTestUser('Managing Director');
        Database::connection()->exec("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'");
        foreach (['associate_default_mode' => 'rate_card', 'rc_first_pct' => '3.00', 'rc_repeat_pct' => '2.00', 'rc_earning_months' => '36', 'rc_agreement_months' => '12'] as $k => $v) {
            IncentiveRepository::setSetting($k, $v, $this->md);
        }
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
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch($method, $path);
        } finally {
            $body = (string) ob_get_clean();
        }
        $all = Flash::pull();
        return ['body' => $body, 'flash' => (end($all) ?: [])['message'] ?? null];
    }

    private function invited(): array
    {
        $tag = bin2hex(random_bytes(3));
        $brand = AssociateBrandRepository::save(null, ['code' => 'fl' . $tag, 'name' => 'Flow Division ' . $tag, 'tagline' => AssociateBrands::DEFAULT_TAGLINE,
            'products' => 'Natural Stone', 'website' => null, 'email' => null, 'status' => 'active'], $this->md);
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associates (name, status, commission_mode, email, phone, address, based_in, country, tax_id, personal_code, brand_id, portal_enabled)
            VALUES (:n, 'invited', 'rate_card', :e, '+49-0000000000', 'Demo Strasse 2, 10115 Berlin, Germany', 'abroad', 'Germany', 'DE123456789', :c, :b, 1)")
            ->execute(['n' => 'D459 Associate ' . $tag, 'e' => 'd459-' . $tag . '@email.com', 'c' => 'F' . strtoupper($tag), 'b' => $brand]);
        return AssociateRepository::find((int) $pdo->lastInsertId());
    }

    /** D-477 (owner 4 Dec 2026): Generate brings the page back (no stuck "Working…"); "download" starts the kept copy by itself, once. */
    public function testGenerateComesBackAndDownloadsTheKeptCopyOnce(): void
    {
        $id = (int) $this->invited()['id'];
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id);
        self::assertStringContainsString('data-agreement-none-to-send', $page['body'], 'nothing to make available yet: the box says what to do');
        $this->completeAssociateKyc($id);
        Database::connection()->exec("DELETE FROM associate_documents WHERE associate_id = {$id} AND kind = 'agreement'");
        Database::connection()->exec("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = {$id} AND kind = 'identity'");
        $r = $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
        self::assertStringContainsString("kept on the associate's page and downloaded (not shown to the associate yet).", (string) $r['flash']); // D-517
        self::assertStringNotContainsString('%PDF', $r['body'], 'no file in the reply: the page comes back');
        $docId = (int) Database::connection()->query("SELECT id FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn();
        $page = $this->call('GET', '/associates/' . $id);
        self::assertStringContainsString('<a href="/associates/' . $id . '/agreement-documents/' . $docId . '/download" data-auto-download>Download</a>', $page['body']);
        self::assertStringContainsString('/agreement-documents/' . $docId . '/make-available', $page['body'], 'staff can check it, then make it available');
        self::assertStringNotContainsString('data-agreement-none-to-send', $page['body']);
        self::assertStringNotContainsString('data-auto-download>', $this->call('GET', '/associates/' . $id)['body'], 'only once');
        self::assertNull(AssociateKyc::agreementSent($id), 'kept, not shown to the associate');
        // D-477: the copy signed by both may be a PDF, a photo or a Word file.
        self::assertSame('pdf,jpg,jpeg,png,doc,docx', Database::connection()->query("SELECT allowed_extensions FROM file_upload_contexts WHERE context_key = 'associate_agreement'")->fetchColumn());
    }

    /** D-517 (owner 6 Dec 2026): no step 4 "Then" — Generate always keeps the copy and downloads it, whatever is posted; the box says "the associate". */
    public function testD517NoStep4GenerateAlwaysDownloadsAndNeutralWording(): void
    {
        $id = (int) $this->invited()['id'];
        $this->completeAssociateKyc($id);
        Database::connection()->exec("DELETE FROM associate_documents WHERE associate_id = {$id} AND kind = 'agreement'");
        Database::connection()->exec("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = {$id} AND kind = 'identity'");
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('data-generate-agreement', $page);
        self::assertStringNotContainsString('name="deliver"', $page, 'step 4 is gone');
        self::assertStringNotContainsString('4. Then', $page);
        // D-518 (owner 6 Dec 2026): the document is a plain line; the numbered steps start at the signature.
        self::assertStringContainsString('<input type="hidden" name="kind" value="agreement">', $page);
        self::assertStringContainsString('<b>Document:</b> Associate Agreement', $page);
        self::assertStringNotContainsString('1. Document', $page);
        self::assertStringContainsString("<legend>1. NexaCrest's signature *</legend>", $page);
        self::assertStringContainsString('<legend>2. File *</legend>', $page);
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/associates/_generate_agreement.php');
        self::assertMatchesRegularExpression('/option\'\] === 1\): \?>\s*<button type="button" class="btn-link" data-set-field="kind" data-set-value="addendum" data-addendum-link>Signed the earlier agreement \(before 2 Dec 2026\)\? Make an Addendum instead<\/button>/', $view, 'the Addendum link is for Option 1 only');
        if (str_contains($page, '(Option 1)')) {
            self::assertStringContainsString('data-addendum-link', $page);
            self::assertStringContainsString('<b>Document:</b> Addendum to the Associate Agreement', $page);
        } else {
            self::assertStringNotContainsString('data-addendum-link', $page);
        }
        self::assertStringContainsString('<th>Associate sees</th>', $page);
        self::assertStringContainsString('(you see every copy; the associate sees only the one marked "yes")', $page);
        self::assertStringNotContainsString('He sees', $page);

        // An old form (or a crafted post) asking for "keep only" is ignored: the copy is kept AND downloads.
        $r = $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'deliver' => 'keep', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
        $doc = Database::connection()->query("SELECT id, agreement_no FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetch();
        self::assertSame('Agreement ' . $doc['agreement_no'] . " made, kept on the associate's page and downloaded (not shown to the associate yet).", $r['flash']);
        self::assertSame((int) $doc['id'], (int) ($_SESSION['agreement_download'][$id] ?? 0), 'deliver=keep still downloads');
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('<a href="/associates/' . $id . '/agreement-documents/' . (int) $doc['id'] . '/download" data-auto-download>Download</a>', $page);
        self::assertStringContainsString('>Make available to the associate</button>', $page);
        self::assertStringNotContainsString('Make available to him', $page);
        self::assertStringContainsString('2 · Made available to the associate', $page);
        self::assertStringContainsString('3 · Signed by the associate', $page);
        self::assertNull(AssociateKyc::agreementSent($id), 'kept, not shown to the associate');
    }

    public function testTheWholeFlowFromKycToActive(): void
    {
        $a = $this->invited();
        $id = (int) $a['id'];
        self::assertNotContains('agreement', array_column(AssociateKyc::requiredItems($a), 'key'), 'not a KYC item');

        // D-475: Generate keeps the copy on the associate's page; "Make available to the associate" is a separate step, only once KYC is complete.
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('data-agreement-copies', $page);
        self::assertStringNotContainsString('value="portal"', $page);
        self::assertStringContainsString('Signed agreement:</b> Not sent yet', $page);
        // KYC complete (no agreement yet), bank details verified.
        $this->completeAssociateKyc($id);
        Database::connection()->exec("DELETE FROM associate_documents WHERE associate_id = {$id} AND kind = 'agreement'");
        Database::connection()->exec("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = {$id} AND kind = 'identity'");
        Database::connection()->exec("INSERT INTO associate_bank_accounts (associate_id, holder_name, account_number_enc, account_last4, bank_name, status) VALUES ({$id}, 'TEST Holder', 'x', '1234', 'TEST Bank', 'verified')");
        $a = AssociateRepository::find($id);
        self::assertTrue(AssociateKyc::complete($a));
        self::assertSame(['Signed agreement'], AssociateKyc::missingForActive($a));
        self::assertContains('Signed agreement', AssociateKyc::missingForPayout($a), 'payouts still need it');
        $r = $this->call('POST', '/associates/' . $id . '/status', ['status' => 'active', 'reason' => 'Trying to activate before the agreement']);
        self::assertSame('Not yet — still needed: Signed agreement.', $r['flash']);

        // Generate keeps it on the associate's page (and downloads it, D-517); "Make available" is refused while any KYC item is open again.
        $r = $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
        self::assertStringContainsString("made, kept on the associate's page and downloaded (not shown to the associate yet).", (string) $r['flash']); // D-517
        $docId = (int) Database::connection()->query("SELECT id FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertNull(AssociateKyc::agreementSent($id), 'kept, not shown to the associate');
        Database::connection()->exec("UPDATE associate_documents SET status = 'received' WHERE associate_id = {$id} AND kind = 'address'");
        $r = $this->call('POST', '/associates/' . $id . '/agreement-documents/' . $docId . '/make-available');
        self::assertSame('Only once the associate\'s ID proof, address proof and details are in (D-459, D-504): Address proof.', $r['flash']);
        Database::connection()->exec("UPDATE associate_documents SET status = 'accepted' WHERE associate_id = {$id} AND kind = 'address'");

        // Made available to him (portal notice + e-mail); the copy signed by both cannot be uploaded before he signs.
        $r = $this->call('POST', '/associates/' . $id . '/agreement-documents/' . $docId . '/make-available');
        self::assertStringContainsString("is now in the associate's portal to sign", (string) $r['flash']);
        self::assertNotNull(AssociateKyc::agreementSent($id));
        self::assertSame('to_sign', AssociateKyc::agreementStatus($a)['status']);
        self::assertSame('ASSOCIATE_AGREEMENT_MADE_AVAILABLE', Database::connection()->query("SELECT action_type FROM audit_log WHERE entity_id = {$id} AND action_type LIKE 'ASSOCIATE_AGREEMENT_%' ORDER BY id DESC LIMIT 1")->fetchColumn());
        self::assertStringContainsString('sign every page', (string) Database::connection()->query("SELECT message FROM associate_events WHERE associate_id = {$id} AND event = 'agreement_to_sign' ORDER BY id DESC LIMIT 1")->fetchColumn());
        $r = $this->call('POST', '/associates/' . $id . '/agreement-signed-by-both');
        self::assertSame("The associate has not uploaded a signed agreement waiting for NexaCrest's signature.", $r['flash']);

        // His portal: download it; the code and link do not work yet.
        $_SESSION = ['_associate_portal_id' => $id];
        $profile = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('data-my-agreement', $profile);
        self::assertStringContainsString('Ready to sign — download it, sign it and upload the signed copy', $profile);
        self::assertStringContainsString('Sign every page, and sign the signature box at the end with the date and place.', $profile);
        self::assertStringContainsString('href="/associate/agreement/to-sign"', $profile);
        $pdf = $this->call('GET', '/associate/agreement/to-sign')['body'];
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('data-code-not-active', $this->call('GET', '/associate/clients')['body']);

        // He uploads the signed copy: the unsigned copy is no longer shown; "Accept" alone does not finish it.
        $pdo = Database::connection();
        $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'sg-" . bin2hex(random_bytes(4)) . ".pdf', 'signed.pdf', 10, 'application/pdf')");
        $doc = AssociateDocumentRepository::add($id, 'agreement', (int) $pdo->lastInsertId(), null, null, true, null);
        self::assertSame('pending', AssociateKyc::agreementStatus(AssociateRepository::find($id))['status']);
        $profile = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('data-agreement-waiting', $profile);
        self::assertStringNotContainsString('href="/associate/agreement/to-sign"', $profile);
        self::assertStringNotContainsString('%PDF', $this->call('GET', '/associate/agreement/to-sign')['body']);
        self::assertStringStartsWith("To accept the associate's signed agreement, sign it for NexaCrest", (string) AssociateKyc::review(AssociateRepository::find($id), $doc, 'accept', '', $this->md));
        self::assertSame('invited', AssociateRepository::find($id)['status']);
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('data-agreement-waiting', $page);
        self::assertStringContainsString('the associate sees it straight away and becomes Active.', $page); // D-478: what each button is for
        self::assertStringContainsString('data-agreement-final-form', $page);

        // NexaCrest uploads the copy signed by both: he becomes Active by himself and sees only that copy.
        $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none2.pdf', 'sb-" . bin2hex(random_bytes(4)) . ".pdf', 'signed-by-both.pdf', 10, 'application/pdf')");
        $finalId = (int) $pdo->lastInsertId();
        self::assertGreaterThan(0, $finalId);
        self::assertNull(AssociateKyc::countersign(AssociateRepository::find($id), $finalId, $this->md));
        $after = AssociateRepository::find($id);
        self::assertSame('active', $after['status']);
        self::assertSame('accepted', AssociateKyc::agreementStatus($after)['status']);
        self::assertSame([], AssociateKyc::missingForPayout($after));
        self::assertSame('active', Database::connection()->query("SELECT new_value FROM audit_log WHERE action_type = 'ASSOCIATE_STATUS_CHANGED' AND entity_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn());
        self::assertSame(1, (int) Database::connection()->query("SELECT COUNT(*) FROM audit_log WHERE action_type = 'ASSOCIATE_AGREEMENT_COUNTERSIGNED' AND entity_id = {$id}")->fetchColumn());
        self::assertStringContainsString('signed by both parties', (string) Database::connection()->query("SELECT message FROM associate_events WHERE associate_id = {$id} AND event = 'agreement_signed_both' ORDER BY id DESC LIMIT 1")->fetchColumn());
        self::assertStringContainsString('your account is now active', (string) Database::connection()->query("SELECT message FROM associate_events WHERE associate_id = {$id} AND event = 'status_changed' ORDER BY id DESC LIMIT 1")->fetchColumn());
        $_SESSION = ['_associate_portal_id' => $id];
        $profile = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('data-agreement-final', $profile);
        self::assertStringContainsString('Download my agreement (signed by both)', $profile);
        self::assertStringNotContainsString('data-code-not-active', $this->call('GET', '/associate/clients')['body']);

        // Staff still see every copy, the final one marked ACTIVE.
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('Signed by both parties</td>', $page);
        self::assertStringContainsString('<span class="active-tag">ACTIVE</span> Final copy', $page);
        self::assertStringContainsString('Replaced by their signed copy', $page);
    }

    /** D-476 (owner 4 Dec 2026: "rename it, yes 1 and 2"): a later agreement round, replacing the copy signed by both, the renamed card. */
    public function testALaterAgreementRoundAndReplacingTheCopySignedByBoth(): void
    {
        $a = $this->invited();
        $id = (int) $a['id'];
        $pdo = Database::connection();
        $this->completeAssociateKyc($id);
        $pdo->exec("DELETE FROM associate_documents WHERE associate_id = {$id} AND kind = 'agreement'");
        $pdo->exec("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = {$id} AND kind = 'identity'");
        $file = static function (string $name) use ($pdo): int {
            $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'd476-" . bin2hex(random_bytes(5)) . ".pdf', '{$name}', 10, 'application/pdf')");
            return (int) $pdo->lastInsertId();
        };
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $round = function () use ($id, $file, $pdo): void {
            $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
            $docId = (int) $pdo->query("SELECT id FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn();
            $r = $this->call('POST', '/associates/' . $id . '/agreement-documents/' . $docId . '/make-available');
            self::assertStringContainsString("is now in the associate's portal to sign", (string) $r['flash']);
            AssociateDocumentRepository::add($id, 'agreement', $file('signed.pdf'), null, null, true, null);
        };
        $round();
        $first = $file('signed-by-both-1.pdf');
        self::assertNull(AssociateKyc::countersign(AssociateRepository::find($id), $first, $this->md));
        self::assertSame('active', AssociateRepository::find($id)['status']);

        // Yes 2: a later agreement starts a new round; he stays Active and payouts are not blocked.
        $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
        $docId = (int) $pdo->query("SELECT id FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn();
        $r = $this->call('POST', '/associates/' . $id . '/agreement-documents/' . $docId . '/make-available');
        self::assertStringContainsString('This is a later agreement: the associate stays Active', (string) $r['flash']);
        $a = AssociateRepository::find($id);
        self::assertSame('to_sign', AssociateKyc::agreementStatus($a)['status']);
        self::assertSame('active', $a['status']);
        self::assertSame([], AssociateKyc::missingForActive($a));
        self::assertNotContains('Signed agreement', AssociateKyc::missingForPayout($a));
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('data-agreement-round', $page);
        self::assertStringContainsString('Current agreement — a later one is being signed', $page);
        $_SESSION = ['_associate_portal_id' => $id];
        $profile = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('href="/associate/agreement/to-sign"', $profile);
        self::assertStringContainsString('data-agreement-current', $profile);
        AssociateDocumentRepository::add($id, 'agreement', $file('signed-2.pdf'), null, null, true, null);
        self::assertSame('pending', AssociateKyc::agreementStatus(AssociateRepository::find($id))['status']);
        $second = $file('signed-by-both-2.pdf');
        self::assertNull(AssociateKyc::countersign(AssociateRepository::find($id), $second, $this->md));
        $a = AssociateRepository::find($id);
        self::assertSame('accepted', AssociateKyc::agreementStatus($a)['status']);
        self::assertSame($second, (int) $a['agreement_file_id']);
        self::assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM associate_agreement_finals WHERE associate_id = {$id}")->fetchColumn());

        // Yes 1: the MD / ED replace a wrong copy signed by both; the old one is kept with the reason.
        self::assertSame('Say why the copy is replaced (10 to 300 characters).', AssociateKyc::replaceFinal($a, $file('x.pdf'), 'short', $this->md));
        $third = $file('signed-by-both-3.pdf');
        self::assertNull(AssociateKyc::replaceFinal($a, $third, 'The scan missed page 7 of the agreement', $this->md));
        self::assertSame($third, (int) AssociateRepository::find($id)['agreement_file_id']);
        self::assertSame('The scan missed page 7 of the agreement', $pdo->query("SELECT replaced_reason FROM associate_agreement_finals WHERE associate_id = {$id} AND file_id = {$second}")->fetchColumn());
        self::assertSame('ASSOCIATE_AGREEMENT_FINAL_REPLACED', $pdo->query("SELECT action_type FROM audit_log WHERE entity_id = {$id} AND action_type LIKE 'ASSOCIATE_AGREEMENT_%' ORDER BY id DESC LIMIT 1")->fetchColumn());
        self::assertStringContainsString('We replaced your copy', (string) $pdo->query("SELECT message FROM associate_events WHERE associate_id = {$id} AND event = 'agreement_signed_both' ORDER BY id DESC LIMIT 1")->fetchColumn());
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('Earlier agreement', $page);
        self::assertStringContainsString('The scan missed page 7 of the agreement', $page);
        self::assertStringContainsString('data-agreement-replace', $page);
        // Rename it: the agreements-register card on the associate page.
        self::assertStringContainsString('Other agreements (e.g. NDA)', $page);
        self::assertStringContainsString('data-other-agreements-help', $page);
        // D-488: his associate agreement is not on that card (only other agreements); the register keeps it, with the renewal note.
        $card = substr($page, (int) strpos($page, 'data-other-agreements-help'));
        self::assertStringNotContainsString('Commission Structure and Associate Agreement', $card);
        self::assertStringContainsString('No other agreement on record.', $card);
        $row = array_values(array_filter(\App\Repositories\AgreementRepository::all(), static fn (array $r): bool => $r['key'] === 'associate:' . $id))[0];
        self::assertStringStartsWith('Renews every 12 months · current period ends ', \App\Repositories\AgreementRepository::expiresText($row));
    }

    /** Owner 5 Dec 2026 (mockup approved): the ACTIVE copy on top, then every other copy newest first, whatever its kind. */
    public function testTheActiveCopyIsOnTopAndTheRestNewestFirst(): void
    {
        $a = $this->invited();
        $id = (int) $a['id'];
        $pdo = Database::connection();
        $this->completeAssociateKyc($id);
        $pdo->exec("DELETE FROM associate_documents WHERE associate_id = {$id} AND kind = 'agreement'");
        $pdo->exec("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = {$id} AND kind = 'identity'");
        $file = static function (string $name) use ($pdo): int {
            $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'd5dec-" . bin2hex(random_bytes(5)) . ".pdf', '{$name}', 10, 'application/pdf')");
            return (int) $pdo->lastInsertId();
        };
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
        $generate = function () use ($id, $pdo): int {
            $this->call('POST', '/associates/' . $id . '/agreement-generate', ['kind' => 'agreement', 'signature' => 'wet', 'format' => 'pdf', 'effective_on' => date('Y-m-d'), 'place' => 'Bengaluru, Karnataka, India']);
            return (int) $pdo->query("SELECT id FROM associate_agreement_documents WHERE associate_id = {$id} ORDER BY id DESC LIMIT 1")->fetchColumn();
        };
        $this->call('POST', '/associates/' . $id . '/agreement-documents/' . $generate() . '/make-available');
        AssociateDocumentRepository::add($id, 'agreement', $file('signed.pdf'), null, null, true, null);
        self::assertNull(AssociateKyc::countersign(AssociateRepository::find($id), $file('signed-by-both.pdf'), $this->md));
        // Everything so far happened yesterday; a new copy is generated today.
        $pdo->exec("UPDATE associate_agreement_documents SET generated_at = generated_at - INTERVAL 1 DAY WHERE associate_id = {$id}");
        $pdo->exec("UPDATE associate_documents SET created_at = created_at - INTERVAL 1 DAY WHERE associate_id = {$id}");
        $pdo->exec("UPDATE associate_agreement_finals SET uploaded_at = uploaded_at - INTERVAL 1 DAY WHERE associate_id = {$id}");
        $generate();

        $a = AssociateRepository::find($id);
        $rows = \App\Services\AssociateAgreementCopies::forStaff($a, AssociateDocumentRepository::forAssociate($id))['rows'];
        self::assertTrue($rows[0]['active']);
        self::assertSame('Signed by both parties', $rows[0]['copy']);
        self::assertSame(['Generated — wet ink, PDF', 'Not made available'], [$rows[1]['copy'], $rows[1]['status']], 'the new copy is row 2');
        self::assertNotNull($rows[1]['make_available']);
        $rest = array_column(array_slice($rows, 1), 'at');
        $sorted = $rest;
        rsort($sorted);
        self::assertSame($sorted, $rest, 'newest first after the ACTIVE copy');
        self::assertCount(1, array_filter($rows, static fn (array $r): bool => $r['active']));
    }

    public function testACodeOfAnAssociateNotActiveYetIsNotApplied(): void
    {
        $a = $this->invited();
        $m = new \ReflectionMethod(\App\Services\AssociateIntakeService::class, 'notActiveReason');
        self::assertSame('the associate is not active yet', $m->invoke(null, $a));
    }

    public function testThePortalSaysWhatHeMustAddForHisAgreement(): void
    {
        // Owner 4 Dec 2026: the associate is told in his portal what the agreement still needs from him (address, phone, ID proof, PAN in India).
        $a = $this->invited();
        Database::connection()->exec('UPDATE associates SET address = NULL WHERE id = ' . (int) $a['id']);
        $a = AssociateRepository::find((int) $a['id']);
        self::assertSame(['Your full address (house / flat no., street, city, postal code, country) — add it under Contact and tax details on this page.',
            'Your ID proof — upload it in the Documents tab (choose "ID document" or "Aadhaar card").'], \App\Services\AssociateAgreementFill::associateToDo($a));
        $_SESSION = ['_associate_portal_id' => (int) $a['id']];
        $page = $this->call('GET', '/associate/profile')['body'];
        self::assertStringContainsString('data-agreement-todo', $page);
        self::assertStringContainsString('Needed for your agreement — please add:', $page);
        self::assertStringContainsString('data-address-needed', $page);
        Database::connection()->exec("UPDATE associates SET address = 'Demo Strasse 2, 10115 Berlin, Germany' WHERE id = " . (int) $a['id']);
        $pdo = Database::connection();
        $pdo->exec("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', 'td-" . bin2hex(random_bytes(4)) . ".pdf', 'id.pdf', 10, 'application/pdf')");
        $pdo->exec("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (" . (int) $a['id'] . ", 'identity', " . (int) $pdo->lastInsertId() . ", 1, 'received', 'Z1234567', 'passport')");
        $page = $this->call('GET', '/associate/profile')['body'];
        self::assertStringNotContainsString('data-agreement-todo', $page);
        self::assertStringNotContainsString('data-address-needed', $page);
    }
}
