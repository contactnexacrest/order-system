<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Services\AssociateAgreementFill;
use PHPUnit\Framework\TestCase;

/**
 * D-500 (owner 5 Dec 2026, confirm 1 and confirm 2): the agreement wording review. The four agreement templates in the
 * Reference Library carry the new wording; the Addendum is unchanged. Node twin: tests/unit/associateAgreementWordingD500.test.js.
 */
final class AssociateAgreementWordingD500Test extends TestCase
{
    private static function text(string $file): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open(__DIR__ . '/../../../storage/assets/reference_library/' . $file) === true, $file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public function testEveryAgreementCarriesTheNewWording(): void
    {
        foreach (['associate_agreement_template.docx', 'associate_agreement_template_wet.docx', 'associate_agreement_option2_template.docx', 'associate_agreement_option2_template_wet.docx'] as $file) {
            $t = self::text($file);
            foreach (['through a registration link that the Associate created for that Buyer in the Portal', 'whose link for that Buyer the Buyer used',
                      'Earned Commission is paid on the payout day in Schedule A: Commission earned by the cut-off day is paid in that month',
                      'for as long as the Associate still earns Commission on that Client under Clause 13.4 if that is longer',
                      '(for NexaCrest, its Corporate Office)', 'Each page is signed by both Parties.', 'Both Parties sign every page.',
                      'valued in US dollars at the exchange rate at which each Commission was fixed (Clause 7.1)'] as $needle) {
                self::assertStringContainsString($needle, $t, "{$file}: {$needle}");
            }
            foreach (['personal code', 'personal registration link', 'initial', 'Witness', '(equivalent)'] as $gone) {
                self::assertStringNotContainsString($gone, $t, "{$file}: {$gone}");
            }
            $option2 = str_contains($file, 'option2');
            self::assertStringContainsString($option2 ? 'Clauses 1, 4.4, 6 and 7 (for Commission already earned and for Orders under Clause 13.4)' : 'Clauses 1, 6 and 7 (for Commission already earned and for Orders under Clause 13.4)', $t, $file);
            if ($option2) {
                self::assertStringContainsString('counted from the date of the Proforma Invoice of a Client', $t);
                self::assertStringContainsString('"Rate Card" — the commission percentages (the First-Order Rate and the Repeat-Order Rate)', $t);
                self::assertStringContainsString('"Agreement Period" — the period in Schedule A for which this Agreement runs, and each renewal of it.', $t);
            }
        }
    }

    public function testAStandInIsNotAnIdNumber(): void
    {
        foreach (['NOT-AVAILABLE', 'Not available', 'N/A', 'NA', 'none', 'NIL', 'TBD', '-', ' ', '0'] as $v) {
            self::assertTrue(AssociateAgreementFill::isPlaceholder($v), $v);
        }
        foreach (['Z1234567', '1234', 'N12345', 'NA1234567'] as $v) {
            self::assertFalse(AssociateAgreementFill::isPlaceholder($v), $v);
        }
    }
}
