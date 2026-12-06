<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateBrandRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociateAgreementFill;
use App\Services\AssociateAgreementPdf;
use App\Services\AssociateBrands;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-451 (3 Dec 2026, confirmed twice): the associate agreement generated with no typing — Agreement or
 * Addendum, wet ink (no seal / signature image in the file at all) or images, Word or PDF; every field filled, nothing made
 * when something is missing, numbered in a series, kept in the register. With D-452 (no highest rate), D-453 (1.1(o), 6.1,
 * cut-off) and D-454 (Option 2 renews automatically). Node twin: tests/integration/associateAgreementGeneratorD451.test.js.
 */
final class AssociateAgreementGeneratorD451Test extends DbTestCase
{
    private int $md;
    /** @var list<array{0: string, 1: int, 2: bool}> */
    private array $uploaded = [];

    protected function setUp(): void
    {
        parent::setUp();
        AssociateBrands::reset();
        $this->md = $this->createTestUser('Managing Director');
        Database::connection()->exec("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'"); // a real-looking CIN (the seeded one is refused)
        foreach (['associate_default_mode' => 'rate_card', 'rc_first_pct' => '3.00', 'rc_repeat_pct' => '2.00', 'rc_earning_months' => '36', 'rc_agreement_months' => '12', 'rc_max_pct' => '5.00'] as $k => $v) {
            IncentiveRepository::setSetting($k, $v, $this->md);
        }
        $this->uploaded = self::uploadSampleImages($this->md);
    }

    /** The sample pictures uploaded for this test are removed again, so no other test sees them. */
    protected function tearDown(): void
    {
        $pdo = Database::connection();
        foreach ($this->uploaded as [$table, $id, $defaultSet]) {
            $pdo->exec("DELETE FROM {$table} WHERE id = {$id}");
            if ($defaultSet) {
                $pdo->exec('DELETE FROM company_default_signatory WHERE id = 1');
            }
        }
        parent::tearDown();
    }

    /**
     * Owner 5 Dec 2026: "with seal and signature images" prints the pictures uploaded in the app. The test database's seeded
     * rows point at an unresolved storage path, so the sample pictures are uploaded here: the company seal and the default
     * signatory's signature and designation seal.
     *
     * @return list<array{0: string, 1: int, 2: bool}> table, id, whether the default signatory row was added
     */
    private static function uploadSampleImages(int $by): array
    {
        $pdo = Database::connection();
        $base = rtrim(\App\Config\Env::storageBasePath(), '/') . '/assets/';
        $out = [];
        $pdo->prepare("INSERT INTO assets (asset_type, name, server_path, mime_type, is_active, uploaded_by) VALUES ('seal', 'Sample company seal', :p, 'image/png', 1, :u)")
            ->execute(['p' => $base . 'seals/company_seal.png', 'u' => $by]);
        $out[] = ['assets', (int) $pdo->lastInsertId(), false];
        $signatory = \App\Repositories\SignatoryRepository::globalDefaultSignatoryUserId();
        $added = false;
        if ($signatory === null) {
            $signatory = $by;
            $added = true;
            $pdo->exec('INSERT INTO company_default_signatory (id, user_id, updated_by) VALUES (1, ' . $by . ', ' . $by . ')');
        }
        foreach (['signature' => 'signatures/md_signature_default.png', 'designation_seal' => 'designation_seals/md_director_seal.png'] as $kind => $file) {
            $pdo->prepare("INSERT INTO user_signature_assets (user_id, asset_kind, label, server_path, mime_type, is_default_for_kind, is_active, uploaded_by)
                VALUES (:u, :k, 'Sample', :p, 'image/png', 1, 1, :by)")->execute(['u' => $signatory, 'k' => $kind, 'p' => $base . $file, 'by' => $by]);
            $out[] = ['user_signature_assets', (int) $pdo->lastInsertId(), $added];
            $added = false;
        }
        return $out;
    }

    private function associate(string $mode, bool $complete = true): array
    {
        $tag = bin2hex(random_bytes(3));
        $brand = AssociateBrandRepository::save(null, ['code' => 'st' . $tag, 'name' => 'Stone Division ' . $tag, 'tagline' => AssociateBrands::DEFAULT_TAGLINE,
            'products' => 'Natural Stone', 'website' => $complete ? 'stone.example.com' : null, 'email' => null, 'status' => 'active'], $this->md);
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email, phone, address, pan, based_in, country, personal_code, brand_id)
            VALUES (:n, 'active', :m, '2027-01-01', :e, '+91-0000000000', :ad, 'AAAAA0000A', 'india', 'India', :c, :b)")
            ->execute(['n' => 'D451 Associate ' . $tag, 'm' => $mode, 'e' => 'd451-' . $tag . '@email.com', 'ad' => $complete ? 'Demo residence, 2 Demo Street, Pune 411001, India' : null,
                'c' => 'D' . strtoupper($tag), 'b' => $brand]);
        $id = (int) $pdo->lastInsertId();
        if ($complete) {
            $pdo->prepare("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'id.pdf', 10, 'application/pdf')")
                ->execute(['u' => 'id-' . bin2hex(random_bytes(6)) . '.pdf']);
            $pdo->prepare("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (:a, 'identity', :f, 1, 'accepted', 'Z1234567', 'passport')")
                ->execute(['a' => $id, 'f' => (int) $pdo->lastInsertId()]);
        }
        return AssociateRepository::find($id);
    }

    private static function text(string $docx, string $part = 'word/document.xml'): string
    {
        $z = new \ZipArchive();
        $z->open($docx);
        $x = (string) $z->getFromName($part);
        $z->close();
        return html_entity_decode((string) preg_replace('/<[^>]+>/', '', $x), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function media(string $docx): array
    {
        $z = new \ZipArchive();
        $z->open($docx);
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            if (str_starts_with((string) $z->getNameIndex($i), 'word/media/') && $z->getNameIndex($i) !== 'word/media/nx_watermark.png') { // D-501: the watermark is counted on its own
                $out[] = $z->getNameIndex($i);
            }
        }
        $z->close();
        return $out;
    }

    public function testNothingIsMadeWhenSomethingIsMissingAndTheListSaysWhere(): void
    {
        $a = $this->associate('rate_card', false);
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet');
        self::assertArrayHasKey('missing', $r);
        $all = implode(' | ', $r['missing']);
        self::assertStringNotContainsString('website', $all, 'the brand website is optional (owner 4 Dec 2026)');
        self::assertStringContainsString("The associate's address", $all);
        self::assertStringContainsString("The associate's ID proof", $all);
        // The seeded placeholder CIN is refused too.
        Database::connection()->exec("UPDATE company_settings SET setting_value = 'U00000KA0000PTC000000' WHERE setting_key = 'cin'");
        self::assertStringContainsString('CIN — Settings › Company', implode(' | ', AssociateAgreementFill::build($a, 'agreement', 'wet')['missing'] ?? []));
    }

    public function testOption2WetInkEveryFieldFilledNoSealImageNoInternalSettings(): void
    {
        $a = $this->associate('rate_card');
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet', ['place' => 'Bengaluru, Karnataka, India']);
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertDoesNotMatchRegularExpression('/\[[^\]]{1,80}\]/', $t, 'no placeholder left');
        self::assertStringContainsString((string) $a['name'], $t);
        self::assertStringContainsString('Passport — Z1234567', $t);
        self::assertStringContainsString('First-Order Rate3%', $t);
        self::assertStringContainsString('Repeat-Order Rate2%', $t);
        self::assertStringContainsString('Earning Period36 months', $t);
        self::assertStringContainsString('renews for the same period on the same Rate Card', $t);
        self::assertStringContainsString('"Commission-Eligible Order"', $t);
        self::assertStringContainsString('(Company seal)', $t);
        self::assertStringContainsString('NexaCrest signs by its authorised signatory\'s ink signature and affixes its company seal.', $t);
        foreach (['Highest Commission Rate', 'Minimum Order Value', 'Example (for illustration only)', 'Counting Order', 'rc_max'] as $never) {
            self::assertStringNotContainsString($never, $t);
        }
        self::assertCount(1, self::media($r['path']), 'wet ink: only the logo — no seal or signature image in the file at all');
        // Owner 4 Dec 2026 (confirmed twice): no template instructions or red "*" marks; values in normal weight.
        foreach (['Yellow fields', 'Fields marked', 'are mandatory'] as $never) {
            self::assertStringNotContainsString($never, $t);
        }
        $z = new \ZipArchive();
        $z->open($r['path']);
        $xml = (string) $z->getFromName('word/document.xml');
        $z->close();
        self::assertStringNotContainsString('C0392B', $xml, 'no red marks');
        self::assertMatchesRegularExpression('#<w:r><w:rPr><w:rFonts[^>]*/><w:sz w:val="18"/><w:szCs w:val="18"/><w:color w:val="000000"/></w:rPr><w:t xml:space="preserve">Demo residence#', $xml, 'the address is not bold');
        self::assertMatchesRegularExpression('#ST[0-9A-F]{6}/ASA/\d{4}/001#', self::text($r['path'], 'word/footer1.xml'), 'the number is in the footer');
        @unlink($r['path']);
    }

    public function testWithoutABrandWebsiteTheHeaderLineEndsAfterTheBrandLine(): void
    {
        $a = $this->associate('rate_card');
        Database::connection()->exec('UPDATE associate_brands SET website = NULL WHERE id = ' . (int) $a['brand_id']);
        AssociateBrands::reset();
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertStringContainsString('a division of NexaCrest International Private Limited', $t);
        self::assertStringNotContainsString('Private Limited · ', $t);
        @unlink($r['path']);
    }

    public function testOption1WithImagesFillsHisLadderAndTermsAndThePdfSaysTheSame(): void
    {
        $a = $this->associate('ladder');
        $r = AssociateAgreementFill::build($a, 'agreement', 'images');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertDoesNotMatchRegularExpression('/\[[^\]]{1,80}\]/', $t);
        self::assertStringContainsString('Counting Orders 1', $t);
        self::assertStringNotContainsString('Highest Commission Rate', $t);
        self::assertCount(4, self::media($r['path']), 'logo, company seal, signature, Director seal');
        $html = AssociateAgreementPdf::htmlFromDocx($r['path']);
        self::assertStringContainsString(htmlspecialchars((string) $a['name']), $html);
        self::assertStringContainsString('data:image/', $html);
        $pdf = \App\Services\DocumentGenerationService::renderStandalonePdf($html, AssociateAgreementFill::pdfReference('agreement', $r['number']));
        self::assertStringStartsWith('%PDF', $pdf);
        @unlink($r['path']);
    }

    public function testTheAddendumIsForOption1OnlyAndUsesHisSignedAgreement(): void
    {
        $a2 = $this->associate('rate_card');
        self::assertArrayHasKey('error', AssociateAgreementFill::build($a2, 'addendum', 'wet'));
        $a1 = $this->associate('ladder');
        $missing = AssociateAgreementFill::build($a1, 'addendum', 'wet');
        self::assertStringContainsString('The number of the agreement he signed', implode(' | ', $missing['missing'] ?? []));
        $r = AssociateAgreementFill::build($a1, 'addendum', 'wet', ['agreement_no' => 'SC/ASA/2025/014']);
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertStringContainsString('SC/ASA/2025/014', $t);
        self::assertStringContainsString('1 January 2027', $t, 'AGREEMENT DATED: his signed date');
        self::assertStringContainsString('"Commission-Eligible Order"', $t);
        @unlink($r['path']);
    }

    public function testTheNumberIsNextInTheSeriesAndKeptForTheSameAssociate(): void
    {
        $a = $this->associate('rate_card');
        $b = $this->associate('rate_card');
        $ra = AssociateAgreementFill::build($a, 'agreement', 'wet');
        AssociateAgreementFill::record($a, 'agreement', 'wet', 'pdf', $ra['number'], $ra['effective_on'], $this->md);
        self::assertSame($ra['number'], AssociateAgreementFill::build($a, 'agreement', 'wet')['number'], 'generated again: the same number');
        $prefix = substr($ra['number'], 0, strrpos($ra['number'], '/'));
        Database::connection()->prepare('UPDATE associates SET brand_id = :b WHERE id = :id')->execute(['b' => (int) $a['brand_id'], 'id' => (int) $b['id']]);
        $b = AssociateRepository::find((int) $b['id']);
        self::assertSame($prefix . '/002', AssociateAgreementFill::build($b, 'agreement', 'wet')['number']);
    }

    public function testAnAssociateAbroadGetsTaxIdInsteadOfPanAndGstin(): void
    {
        // Owner 4 Dec 2026 (confirmed twice): abroad, "Tax ID" (his tax ID or "None given"), no GSTIN line, "for GST in India".
        $a = $this->associate('rate_card');
        Database::connection()->exec("UPDATE associates SET based_in = 'abroad', country = 'Germany', pan = NULL, tax_id = 'DE123456789' WHERE id = " . (int) $a['id']);
        $a = AssociateRepository::find((int) $a['id']);
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertStringContainsString('Tax ID: DE123456789', $t);
        self::assertStringNotContainsString('PAN (if resident in India)', $t);
        self::assertStringNotContainsString('GSTIN (if registered)', $t);
        self::assertStringContainsString('resident in Germany and is not registered for GST in India;', $t);
        // Owner 4 Dec 2026 (confirmed twice): Clause 7.5 — the signed Agreement apart from KYC; video KYC recorded or live.
        self::assertStringContainsString('No Commission is paid until this Agreement, signed by the Associate, has been accepted by NexaCrest and the Associate\'s KYC is complete', $t);
        self::assertStringContainsString('bank proof and a video KYC (recorded by the Associate or on a live call), and also PAN', $t);
        self::assertStringNotContainsString('a live video KYC call', $t);
        // D-474 (owner 4 Dec 2026, confirmed twice): Clause 7.4 in the words of D-470 — "exchange rate", no SHA option.
        self::assertStringContainsString("NexaCrest sends the fixed Rupee amount by SWIFT. The Associate's bank converts it into the Associate's currency at its own exchange rate. All bank charges until the money reaches the Associate's bank are NexaCrest's; the Associate's own bank's charges for receiving and converting it are the Associate's.", $t);
        self::assertStringNotContainsString('unless it notifies otherwise', $t);
        // D-476 (owner 4 Dec 2026, confirmed twice): the footer on every page asks for signatures, not initials.
        self::assertStringEndsWith('Signature — NexaCrest: ________   Associate: ________', \App\Services\AssociateAgreementFill::pdfReference('agreement', 'X/1'));
        foreach (['associate_agreement_template.docx', 'associate_agreement_addendum_template_wet.docx'] as $__f) {
            $__z = new \ZipArchive();
            self::assertTrue($__z->open(dirname(__DIR__, 3) . '/storage/assets/reference_library/' . $__f) === true);
            self::assertStringContainsString('Signature — NexaCrest', (string) $__z->getFromName('word/footer1.xml'));
            self::assertStringNotContainsString('Initials', (string) $__z->getFromName('word/footer1.xml'));
            $__z->close();
        }
        @unlink($r['path']);
        Database::connection()->exec('UPDATE associates SET tax_id = NULL WHERE id = ' . (int) $a['id']);
        $r = AssociateAgreementFill::build(AssociateRepository::find((int) $a['id']), 'agreement', 'images');
        self::assertStringContainsString('Tax ID: None given', self::text($r['path']));
        @unlink($r['path']);
        // India is unchanged.
        $in = AssociateAgreementFill::build($this->associate('rate_card'), 'agreement', 'wet');
        $ti = self::text($in['path']);
        self::assertStringContainsString('PAN (if resident in India): AAAAA0000A', $ti);
        self::assertStringContainsString('GSTIN (if registered): Not registered', $ti);
        self::assertStringContainsString('is not registered for GST;', $ti);
        @unlink($in['path']);
    }

    /** D-501 (owner 5 Dec 2026, confirmed twice): the Final watermark of Settings › Watermarks on every page, Word and PDF. */
    public function testTheAgreementCarriesTheFinalWatermarkInWordAndPdf(): void
    {
        $wm = \App\Services\DocumentGenerationService::finalWatermark();
        self::assertTrue($wm['enabled']);
        foreach (['images', 'wet'] as $signature) {
            $r = AssociateAgreementFill::build($this->associate('rate_card'), 'agreement', $signature);
            self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
            $z = new \ZipArchive();
            $z->open($r['path']);
            self::assertNotFalse($z->getFromName('word/media/nx_watermark.png'), $signature);
            self::assertStringContainsString('<v:imagedata r:id="rId1"', (string) $z->getFromName('word/header_nx_watermark.xml'));
            self::assertStringContainsString('Target="header_nx_watermark.xml"', (string) $z->getFromName('word/_rels/document.xml.rels'));
            self::assertStringContainsString('/word/header_nx_watermark.xml', (string) $z->getFromName('[Content_Types].xml'));
            self::assertSame(1, substr_count((string) $z->getFromName('word/document.xml'), '<w:headerReference w:type="default" r:id="rIdNxWatermark"/>'));
            $z->close();
            $html = AssociateAgreementPdf::htmlFromDocx($r['path'], $wm);
            self::assertStringContainsString('<div class="watermark-text"><table><tr><td>' . htmlspecialchars((string) $wm['text']) . '</td></tr></table></div>', $html);
            $pdf = \App\Services\DocumentGenerationService::renderStandalonePdf($html, 'SC/ASA/2026/999', $wm);
            self::assertStringStartsWith('%PDF', $pdf);
            if (($out = getenv('D501_OUT')) !== false && $out !== '') {
                copy($r['path'], $out . '/agreement-' . $signature . '.docx');
                file_put_contents($out . '/agreement-' . $signature . '.pdf', $pdf);
            }
            @unlink($r['path']);
        }
        // Switched off in Settings › Watermarks: nothing is added.
        $html = AssociateAgreementPdf::htmlFromDocx(AssociateAgreementFill::build($this->associate('rate_card'), 'agreement', 'wet')['path'], ['enabled' => false]);
        self::assertStringNotContainsString('watermark-text', $html);
    }

    /**
     * D-502 (owner 5 Dec 2026, confirmed twice; changes D-500): a document on file without its number — or with a stand-in such
     * as "NOT-AVAILABLE" — is printed "<document> — copy provided, number not available"; only a missing document is refused.
     */
    public function testADocumentWithoutItsNumberIsPrintedAsCopyProvided(): void
    {
        $a = $this->associate('rate_card');
        $pdo = Database::connection();
        $pdo->prepare("UPDATE associate_documents SET reference = 'NOT-AVAILABLE', id_doc_type = 'national_id' WHERE associate_id = :a AND kind = 'identity'")->execute(['a' => (int) $a['id']]);
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        self::assertStringContainsString('National ID card — copy provided, number not available', self::text($r['path']));
        @unlink($r['path']);
        $pdo->prepare("UPDATE associate_documents SET reference = NULL WHERE associate_id = :a AND kind = 'identity'")->execute(['a' => (int) $a['id']]);
        $r = AssociateAgreementFill::build($a, 'agreement', 'wet');
        self::assertStringContainsString('National ID card — copy provided, number not available', self::text($r['path']), 'left empty');
        @unlink($r['path']);
        // India: a PAN card and a GST certificate on file without their numbers.
        $pdo->prepare("UPDATE associates SET pan = NULL, gstin = NULL WHERE id = :a")->execute(['a' => (int) $a['id']]);
        foreach (['pan', 'gst'] as $kind) {
            $pdo->prepare("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status) SELECT :a, :k, file_id, 1, 'accepted' FROM associate_documents WHERE associate_id = :a2 AND kind = 'identity' LIMIT 1")
                ->execute(['a' => (int) $a['id'], 'k' => $kind, 'a2' => (int) $a['id']]);
        }
        $r = AssociateAgreementFill::build(AssociateRepository::find((int) $a['id']), 'agreement', 'wet');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $t = self::text($r['path']);
        self::assertStringContainsString('PAN card — copy provided, number not available', $t);
        self::assertStringContainsString('GST certificate — copy provided, number not available', $t);
        self::assertStringContainsString('is registered for GST', $t);
        @unlink($r['path']);
        // Only a missing document is refused.
        $pdo->prepare("DELETE FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar', 'pan')")->execute(['a' => (int) $a['id']]);
        $r = AssociateAgreementFill::build(AssociateRepository::find((int) $a['id']), 'agreement', 'wet');
        self::assertContains("The associate's ID proof — KYC documents on this page", $r['missing'] ?? []);
        self::assertContains("The associate's PAN — KYC documents on this page", $r['missing'] ?? []);
    }
}
