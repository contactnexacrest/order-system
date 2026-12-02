<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Services\AssociateAgreementFill;
use PHPUnit\Framework\TestCase;

/**
 * Owner decision D-445 (2 Dec 2026): the filled Associate Agreement / Addendum. The yellow run of a Schedule A row or of
 * a placeholder gets the associate's value and loses its highlight; everything else stays as it is.
 * Node twin: tests/unit/associateAgreementFillD445.test.js.
 */
final class AssociateAgreementFillD445Test extends TestCase
{
    private const HL = '<w:r><w:rPr><w:b/><w:highlight w:val="yellow"/></w:rPr><w:t xml:space="preserve">';

    public function testRowAndPlaceholderAreFilledAndUnhighlighted(): void
    {
        $xml = '<w:tr><w:tc><w:p><w:r><w:t xml:space="preserve">The Associate\'s ladder</w:t></w:r></w:p></w:tc><w:tc><w:p>' . self::HL . '[2% — 1 to 5]</w:t></w:r></w:p></w:tc></w:tr>'
            . '<w:tr><w:tc><w:p><w:r><w:t xml:space="preserve">Highest Commission Rate</w:t></w:r></w:p></w:tc><w:tc><w:p>' . self::HL . '[10%]</w:t></w:r></w:p></w:tc></w:tr>'
            . '<w:p>' . self::HL . '[Associate e-mail]</w:t></w:r></w:p><w:p>' . self::HL . '[DD Month YYYY]</w:t></w:r></w:p>';
        $out = AssociateAgreementFill::fillXml($xml, ['rows' => ["The Associate's ladder" => '5% — Counting Orders 1 to 10;  10% — 11 onward', 'Highest Commission Rate' => '10%'],
            'texts' => ['[Associate e-mail]' => 'a&b@email.com']]);
        self::assertStringContainsString('<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">5% — Counting Orders 1 to 10;  10% — 11 onward</w:t></w:r>', $out);
        self::assertStringContainsString('<w:t xml:space="preserve">10%</w:t>', $out);
        self::assertStringContainsString('<w:t xml:space="preserve">a&amp;b@email.com</w:t>', $out);
        self::assertSame(1, substr_count($out, '<w:highlight w:val="yellow"/>'), 'only [DD Month YYYY] stays yellow');
        self::assertStringContainsString('[DD Month YYYY]', $out);
    }

    public function testTheTemplatesCarryTheConfirmedWording(): void
    {
        $g = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/legal/associate_agreement/build_associate_agreement.py');
        foreach (["('c', '6.3A', '**Keeping the top rate.**", "('c', '13.3A',", "the Commission on that line is never less than zero", "('Highest Commission Rate', '[[10%]]'",
                  "('Minimum Order Value', '[[₹13,00,000]]", "the Associate shall state the true destination", '--addendum'] as $needle) {
            self::assertStringContainsString($needle, $g);
        }
        self::assertStringNotContainsString('No Commission is payable on that line, even when approved', $g);
        foreach (['associate_agreement_template.docx', 'associate_agreement_addendum_template.docx'] as $f) {
            self::assertFileExists(dirname(__DIR__, 3) . '/storage/assets/reference_library/' . $f);
        }
    }
}
