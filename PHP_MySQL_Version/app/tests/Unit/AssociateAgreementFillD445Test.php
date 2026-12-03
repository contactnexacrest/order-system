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

    public function testPlaceholdersAreFilledAndUnhighlighted(): void
    {
        $xml = '<w:p>' . self::HL . '[2% — 1 to 5]</w:t></w:r></w:p><w:p>' . self::HL . '[Associate e-mail]</w:t></w:r></w:p><w:p>' . self::HL . '[DD Month YYYY]</w:t></w:r></w:p>';
        $out = AssociateAgreementFill::fillXml($xml, ['[2% — 1 to 5]' => '5% — Counting Orders 1 to 10;  10% — 11 onward', '[Associate e-mail]' => 'a&b@email.com']);
        self::assertStringContainsString('<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">5% — Counting Orders 1 to 10;  10% — 11 onward</w:t></w:r>', $out);
        self::assertStringContainsString('<w:t xml:space="preserve">a&amp;b@email.com</w:t>', $out);
        self::assertSame(1, substr_count($out, '<w:highlight w:val="yellow"/>'), 'only [DD Month YYYY] stays yellow');
        self::assertSame(['[DD Month YYYY]'], AssociateAgreementFill::leftovers($out));
    }

    public function testTheTemplatesCarryTheConfirmedWording(): void
    {
        $g = (string) file_get_contents(dirname(__DIR__, 4) . '/docs/legal/associate_agreement/build_associate_agreement.py');
        foreach (["('c', '6.3A', '**Keeping the top rate.**", "('c', '13.3A',", "the Commission on that line is never less than zero",
                  "('Minimum Order Value', '[[₹13,00,000]]", "the Associate shall state the true destination", '--addendum', '--option2', '--wet',
                  '"Commission-Eligible Order"', 'renews for the same period on the same Rate Card'] as $needle) {
            self::assertStringContainsString($needle, $g);
        }
        // D-452 (3 Dec 2026): the highest commission rate is internal — never in the agreement.
        self::assertStringNotContainsString("('Highest Commission Rate'", $g);
        self::assertStringNotContainsString('No rate exceeds the Highest Commission Rate', $g);
        self::assertStringNotContainsString('No Commission is payable on that line, even when approved', $g);
        foreach (AssociateAgreementFill::FILES as $byOption) {
            foreach ($byOption as $bySig) {
                foreach ($bySig as $f) {
                    self::assertFileExists(dirname(__DIR__, 3) . '/storage/assets/reference_library/' . $f);
                }
            }
        }
    }
}
