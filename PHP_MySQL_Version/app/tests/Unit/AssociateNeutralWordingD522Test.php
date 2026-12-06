<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * D-522 (owner 6 Dec 2026, "approve and go ahead"): neutral wording on the remaining associate screens — "the
 * associate" / "they" / "their" instead of "he" / "his" / "him". Text only. Node twin: associateNeutralWordingD522.test.js.
 * The two held lines of the agreement-fill check ("The number / date of the agreement he signed") are not part of it.
 */
final class AssociateNeutralWordingD522Test extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>}> file => [new texts, old texts] */
    public static function files(): array
    {
        return [
            'staff associate page' => ['views/associates/show.php', [
                'Next step to make the associate Active:', 'To start — needed before the agreement',
                'The associate normally records the video themselves and uploads it in their portal',
                "— the associate's reference, printed on their agreement.",
                'the associate invites each buyer with a link for that buyer (their portal, My clients → Invite a client). To give them a client already on file',
            ], ['make him Active', 'before his agreement', 'video himself', 'his reference, printed on his agreement', 'To give him a client']],
            'summary bar' => ['src/Services/AssociateStaffView.php', ["'waiting for the associate'"], ["'waiting for him'"]],
            'buyer links' => ['views/associates/_buyer_links.php', [
                'with the same status the associate sees', '(it is their link — the buyer becomes their client)',
                'the associate gets a portal notice', '&#9888; The associate asked:', 'It stops working at once; the associate is told.',
            ], ['same status he sees', 'it is his link', 'he gets a portal notice', 'He asked:', 'he is told.']],
            'link messages' => ['src/Services/AssociateStaffLinks.php', ['The associate is told in their portal.'], ['He is told in his portal.']],
            'controller messages' => ['src/Controllers/AssociateAdminController.php', [
                'Client removed from the associate. The associate has been told.', "'New clients a year to keep the top rate'",
                'the e-mail (their portal login)', ' — it is needed for their agreement.',
                "Keep the associate's full address (house / flat no., street, city, postal code, country) — it is needed for their agreement.",
                "Enter the associate's full address (house / flat no., street, city, postal code, country), or leave it empty for them to complete.",
                "'Current agreement ('",
            ], ['He has been told.', "'New clients a year to keep his top rate'", 'his portal login', 'for his agreement', 'Keep his full address', 'Enter his full address', 'His current agreement']],
            'rate card' => ['views/associates/_rate_card.php', [
                "Commission on a client's repeat orders (%)",
                'Each client keeps the rates of the agreement under which they were registered, for the months set from their first order.',
            ], ['Commission on his repeat orders', 'under which he was registered']],
            'rate card service' => ['src/Services/AssociateRateCard.php', ["'not their client'"], ["'not his client'"]],
            'commission rule' => ['views/associates/commission_rule.php', [
                'another on their repeat orders', "Option 2 — the associate's rates", "Commission on a client's repeat orders (%)",
                'Length of the agreement (months)', 'New clients a year to keep the top rate',
                'It counts from the day the associate reaches the top rate of their ladder: a year with fewer new clients moves them down one step of the ladder, a year with none to its lowest step; reaching the number again moves them up one step.',
            ], ['his repeat orders', 'Option 2 — his rates', 'Length of his agreement', '<label>New clients a year to keep his top rate', 'day he reaches']],
            'add / edit associate' => ['views/associates/form.php', [
                'converts it into their currency.', '(if you know it — the associate completes it at registration)',
                'the clients the associate introduces', 'and on their repeat orders)',
            ], ['into his currency', 'he completes it', 'clients he introduces', 'on his repeat orders']],
            'commission settings' => ['views/associates/ladder.php', [
                'brought them in.', "the associate's clients still earn commission until their months run out.",
                'Remind the associate before their year ends (months)', 'three months before their year ends', '<td>keeps their rate</td>',
                'down one step of their ladder (10 → 7 → 5 → 2); at the lowest step they stay',
                "the associate's own bank's charges for receiving and converting it are theirs.",
            ], ['brought him in', 'his clients still', 'before his year ends', 'keeps his rate', 'he stays', 'are his.', 'within his months', 'top rate of his ladder']],
            'video KYC checklist' => ['src/Services/AssociateKyc.php', [
                "the associate's face matches the photo on the ID proof", 'they say the code shown with the upload and the date',
            ], ['his face matches', 'he says the code', 'uploaded his signed agreement']],
            'portal help note' => ['views/associate_portal/_client_help_actions.php', ['so we can reach the buyer,'], ['reach him', 'he did not get']],
            'portal home' => ['views/associate_portal/home.php', ["on that client's repeat orders, for <b>", "from the client's first order.</p>"], ['on his repeat orders', 'from his first order']],
        ];
    }

    /** @dataProvider files */
    public function testTheNewWordingIsUsedAndTheOldIsGone(string $file, array $new, array $old): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        foreach ($new as $text) {
            self::assertStringContainsString($text, $src, $file);
        }
        foreach ($old as $text) {
            self::assertStringNotContainsString($text, $src, $file);
        }
    }

    public function testTheTwoHeldAgreementLinesAreUnchanged(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Services/AssociateAgreementFill.php');
        self::assertStringContainsString('The number of the agreement he signed', $src);
        self::assertStringContainsString('The date of the agreement he signed', $src);
    }
}
