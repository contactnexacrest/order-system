<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repositories\AssociateDocumentRepository;
use PHPUnit\Framework\TestCase;

/**
 * Owner 4 Dec 2026: an associate based abroad is never offered Indian papers (PAN, Aadhaar, GST, Form 16A) and one based
 * in India is not offered the non-resident papers; the reference placeholder is not Indian; on the associate form the
 * commission level is asked only for a fixed %. Node twin: tests/unit/associateFormsByCountry.test.js.
 */
final class AssociateFormsByCountryTest extends TestCase
{
    public function testAbroadAssociateIsNotOfferedIndianPapers(): void
    {
        $abroad = AssociateDocumentRepository::uploadKinds('abroad');
        foreach (['pan', 'aadhaar', 'gst', 'invoice'] as $never) {
            self::assertNotContains($never, $abroad);
        }
        foreach (['identity', 'address', 'bank_proof', 'agreement', 'tax_residency', 'form_10f', 'no_pe', 'video_kyc', 'other'] as $k) {
            self::assertContains($k, $abroad);
        }
        self::assertNotContains('pan', AssociateDocumentRepository::uploadKinds('abroad', true), 'the staff page too');
        self::assertContains('video_kyc', AssociateDocumentRepository::uploadKinds('abroad', true));
    }

    public function testIndiaAssociateIsNotOfferedNonResidentPapers(): void
    {
        $india = AssociateDocumentRepository::uploadKinds('india');
        foreach (['pan', 'aadhaar', 'gst', 'identity', 'address', 'bank_proof'] as $k) {
            self::assertContains($k, $india);
        }
        foreach (['tax_residency', 'form_10f', 'no_pe'] as $never) {
            self::assertNotContains($never, $india);
        }
    }

    public function testScreensUseNoIndianPlaceholderAndAskTheLevelOnlyForAFixedPercent(): void
    {
        $views = dirname(__DIR__, 2) . '/views/associates/';
        $upload = (string) file_get_contents($views . '_doc_upload_fields.php');
        self::assertStringNotContainsString('Aadhaar digits', $upload);
        self::assertStringContainsString('placeholder="The number on the document, e.g. Z1234567"', $upload);
        $form = (string) file_get_contents($views . 'form.php');
        self::assertStringContainsString('<label data-show-when="commission_mode=fixed">Commission level *', $form);
        self::assertStringNotContainsString('₹5 lakh', $form);
    }
}
