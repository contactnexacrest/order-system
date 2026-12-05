<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateBrandRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\SignatoryRepository;
use App\Services\AssociateAgreementFill;
use App\Services\AssociateAgreementPdf;
use App\Services\AssociateBrands;
use App\Tests\Support\DbTestCase;

/**
 * Owner 5 Dec 2026 ("confirm 1 and confirm 2"): an agreement "with seal and signature images" prints the pictures
 * uploaded in the app — the active company seal (Settings › Documents › Assets) and the default signature and
 * designation seal of the default signatory (the MD) — never pictures kept in the template; it is refused while one
 * is not uploaded. Wet ink is unchanged. Node twin: tests/integration/associateAgreementUploadedImages.test.js.
 */
final class AssociateAgreementUploadedImagesTest extends DbTestCase
{
    /** 4 × 4 test pictures (the same bytes as the Node twin). */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAYAAACp8Z5+AAAAFUlEQVR4nGM8wcDwnwEJMDGgAcICAHVsAc/wTIzAAAAAAElFTkSuQmCC';
    private const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAEAAQDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDxaiiiv1k4T//Z';
    private const WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAADwAQCdASoEAAQAAUAmJaACdLoB+AAETAAA/vBsr/8/M7txf1W/+vR/PR/PR/jhAAA=';

    private int $md;
    private ?int $defaultBefore;
    /** @var list<string> */
    private array $files = [];
    /** @var list<int> */
    private array $assetIds = [];
    /** @var list<int> */
    private array $userAssetIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        AssociateBrands::reset();
        $this->md = $this->createTestUser('Managing Director');
        Database::connection()->exec("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'");
        $this->defaultBefore = SignatoryRepository::globalDefaultSignatoryUserId();
    }

    protected function tearDown(): void
    {
        $pdo = Database::connection();
        foreach ($this->assetIds as $id) {
            $pdo->exec('DELETE FROM assets WHERE id = ' . $id);
        }
        foreach ($this->userAssetIds as $id) {
            $pdo->exec('DELETE FROM user_signature_assets WHERE id = ' . $id);
        }
        if ($this->defaultBefore !== null) {
            $pdo->exec('UPDATE company_default_signatory SET user_id = ' . $this->defaultBefore . ' WHERE id = 1');
        } else {
            $pdo->exec('DELETE FROM company_default_signatory WHERE id = 1');
        }
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function file(string $base64, string $ext): string
    {
        $path = sys_get_temp_dir() . '/agr-img-' . bin2hex(random_bytes(5)) . '.' . $ext;
        file_put_contents($path, base64_decode($base64));
        $this->files[] = $path;
        return $path;
    }

    /** The company seal (newest active "seal" asset) and the signatory's default signature and designation seal. */
    private function upload(string $sealPath, string $sealMime, int $signatory, array $mine): void
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO assets (asset_type, name, server_path, mime_type, is_active, uploaded_by) VALUES ('seal', 'Test company seal', :p, :m, 1, :u)")
            ->execute(['p' => $sealPath, 'm' => $sealMime, 'u' => $this->md]);
        $this->assetIds[] = (int) $pdo->lastInsertId();
        foreach ($mine as $kind => [$path, $mime]) {
            $pdo->prepare("INSERT INTO user_signature_assets (user_id, asset_kind, label, server_path, mime_type, is_default_for_kind, is_active, uploaded_by)
                VALUES (:u, :k, 'Test', :p, :m, 1, 1, :by)")->execute(['u' => $signatory, 'k' => $kind, 'p' => $path, 'm' => $mime, 'by' => $this->md]);
            $this->userAssetIds[] = (int) $pdo->lastInsertId();
        }
    }

    private function signatory(): int
    {
        $pdo = Database::connection();
        $id = $this->createTestUser('Managing Director');
        $pdo->exec('UPDATE users SET is_signatory_eligible = 1 WHERE id = ' . $id);
        $pdo->exec('INSERT INTO company_default_signatory (id, user_id, updated_by) VALUES (1, ' . $id . ', ' . $this->md . ') ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)');
        return $id;
    }

    private function associate(): array
    {
        $tag = bin2hex(random_bytes(3));
        $brand = AssociateBrandRepository::save(null, ['code' => 'im' . $tag, 'name' => 'Stone Division ' . $tag, 'tagline' => AssociateBrands::DEFAULT_TAGLINE,
            'products' => 'Natural Stone', 'website' => 'stone.example.com', 'email' => null, 'status' => 'active'], $this->md);
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email, phone, address, pan, based_in, country, personal_code, brand_id)
            VALUES (:n, 'active', 'ladder', '2027-01-01', :e, '+91-0000000000', 'Demo residence, 2 Demo Street, Pune 411001, India', 'AAAAA0000A', 'india', 'India', :c, :b)")
            ->execute(['n' => 'Images Associate ' . $tag, 'e' => 'img-' . $tag . '@email.com', 'c' => 'I' . strtoupper($tag), 'b' => $brand]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'id.pdf', 10, 'application/pdf')")
            ->execute(['u' => 'id-' . bin2hex(random_bytes(6)) . '.pdf']);
        $pdo->prepare("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (:a, 'identity', :f, 1, 'accepted', 'Z1234567', 'passport')")
            ->execute(['a' => $id, 'f' => (int) $pdo->lastInsertId()]);
        return AssociateRepository::find($id);
    }

    /** @return array<string,string> media part => bytes (the D-501 watermark left out) */
    private static function parts(string $docx): array
    {
        $z = new \ZipArchive();
        $z->open($docx);
        $out = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string) $z->getNameIndex($i);
            if (str_starts_with($n, 'word/media/') && $n !== 'word/media/nx_watermark.png') {
                $out[$n] = (string) $z->getFromName($n);
            }
        }
        foreach (['word/_rels/document.xml.rels', '[Content_Types].xml'] as $n) {
            $out[$n] = (string) $z->getFromName($n);
        }
        $z->close();
        return $out;
    }

    public function testTheUploadedSealAndSignaturePicturesAreTheOnesPrinted(): void
    {
        $who = $this->signatory();
        $seal = $this->file(self::JPEG, 'jpg');
        $sig = $this->file(self::PNG, 'png');
        $mdSeal = $this->file(self::WEBP, 'webp');
        $this->upload($seal, 'image/jpeg', $who, ['signature' => [$sig, 'image/png'], 'designation_seal' => [$mdSeal, 'image/webp']]);

        foreach ([['agreement', $this->associate()], ['addendum', $this->associate()]] as [$kind, $a]) {
            $r = AssociateAgreementFill::build($a, $kind, 'images', ['agreement_no' => 'SC/ASA/2025/014']);
            self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
            $p = self::parts($r['path']);
            $template = self::parts((string) AssociateAgreementFill::templatePath($kind, 1, 'images'));
            self::assertSame($template['word/media/image1.jpg'], $p['word/media/image1.jpg'], 'the logo stays');
            self::assertSame(file_get_contents($seal), $p['word/media/image2.jpg'], 'company seal = the uploaded JPEG, as it is');
            self::assertSame(file_get_contents($sig), $p['word/media/image3.png'], 'MD signature = the uploaded PNG, as it is');
            // The WebP MD seal is turned into PNG (GD) under the same name with .png; the rels and content types follow.
            self::assertArrayNotHasKey('word/media/image4.jpg', $p);
            self::assertArrayHasKey('word/media/image4.png', $p);
            $png = imagecreatefromstring($p['word/media/image4.png']);
            self::assertNotFalse($png);
            self::assertSame([4, 4], [imagesx($png), imagesy($png)]);
            self::assertStringStartsWith("\x89PNG", $p['word/media/image4.png']);
            self::assertStringContainsString('Target="media/image4.png"', $p['word/_rels/document.xml.rels']);
            self::assertStringNotContainsString('media/image4.jpg', $p['word/_rels/document.xml.rels']);
            self::assertStringContainsString('Extension="png"', $p['[Content_Types].xml']);
            self::assertCount(4, array_filter(array_keys($p), static fn (string $n): bool => str_starts_with($n, 'word/media/')));
            // The PDF is made from the filled Word file, so it shows the same pictures.
            $html = AssociateAgreementPdf::htmlFromDocx($r['path']);
            self::assertStringContainsString('data:image/jpeg;base64,' . self::JPEG, $html);
            self::assertStringContainsString('data:image/png;base64,' . self::PNG, $html);
            self::assertStringContainsString('data:image/png;base64,' . base64_encode($p['word/media/image4.png']), $html);
            @unlink($r['path']);
        }
    }

    public function testAJpegSignatureGetsTheJpgExtensionAndItsContentType(): void
    {
        $who = $this->signatory();
        $this->upload($this->file(self::PNG, 'png'), 'image/png', $who, ['signature' => [$this->file(self::JPEG, 'jpg'), 'image/jpeg'], 'designation_seal' => [$this->file(self::JPEG, 'jpg'), 'image/jpeg']]);
        $r = AssociateAgreementFill::build($this->associate(), 'agreement', 'images');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $p = self::parts($r['path']);
        self::assertSame(base64_decode(self::PNG), $p['word/media/image2.png'], 'a PNG company seal: image2.png');
        self::assertSame(base64_decode(self::JPEG), $p['word/media/image3.jpg'], 'a JPEG signature: image3.jpg');
        self::assertSame(base64_decode(self::JPEG), $p['word/media/image4.jpg']);
        self::assertStringContainsString('Target="media/image2.png"', $p['word/_rels/document.xml.rels']);
        self::assertStringContainsString('Target="media/image3.jpg"', $p['word/_rels/document.xml.rels']);
        @unlink($r['path']);
    }

    public function testRefusedWhileAPictureIsNotUploaded(): void
    {
        $this->signatory(); // the default signatory has no signature or designation seal yet
        $this->upload('/nonexistent/company_seal.png', 'image/png', $this->md, []); // the newest company seal's file is gone
        $r = AssociateAgreementFill::build($this->associate(), 'agreement', 'images');
        self::assertSame(['error' => "Upload the company seal, the Managing Director's signature, the Managing Director's designation seal first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them."], $r);

        $who = $this->signatory();
        $this->upload($this->file(self::PNG, 'png'), 'image/png', $who, ['signature' => [$this->file(self::PNG, 'png'), 'image/png']]);
        $r = AssociateAgreementFill::build($this->associate(), 'agreement', 'images');
        self::assertSame("Upload the Managing Director's designation seal first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them.", $r['error'] ?? null);
        self::assertArrayNotHasKey('path', $r);
    }

    public function testWetInkIsUnchangedAndNeedsNoPictures(): void
    {
        $this->signatory(); // no pictures at all
        $r = AssociateAgreementFill::build($this->associate(), 'agreement', 'wet');
        self::assertArrayHasKey('path', $r, json_encode($r) ?: '');
        $p = self::parts($r['path']);
        $template = self::parts((string) AssociateAgreementFill::templatePath('agreement', 1, 'wet'));
        self::assertSame(array_keys(array_filter($template, static fn ($k): bool => str_starts_with($k, 'word/media/'), ARRAY_FILTER_USE_KEY)),
            array_keys(array_filter($p, static fn ($k): bool => str_starts_with($k, 'word/media/'), ARRAY_FILTER_USE_KEY)), 'the same pictures (the logo only)');
        self::assertSame($template['word/media/image1.jpg'], $p['word/media/image1.jpg']);
        @unlink($r['path']);
    }

    public function testTheImagesTemplatesHoldOnlySamplePictures(): void
    {
        $sample = (string) file_get_contents(dirname(__DIR__, 3) . '/storage/assets/signatures/md_signature_default.png');
        foreach (['associate_agreement_template.docx', 'associate_agreement_option2_template.docx', 'associate_agreement_addendum_template.docx'] as $f) {
            $p = self::parts(dirname(__DIR__, 3) . '/storage/assets/reference_library/' . $f);
            foreach (array_keys(AssociateAgreementFill::IMAGE_PARTS) as $part) {
                self::assertArrayHasKey($part, $p, $f);
            }
            self::assertSame($sample, $p['word/media/image3.png'], $f . ': the signature in the template is the sample');
        }
    }
}
