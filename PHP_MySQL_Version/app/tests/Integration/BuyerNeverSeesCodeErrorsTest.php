<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateCodeService;
use App\Services\AssociateIntakeService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision 4 Nov 2026 (A6): a buyer never sees an error caused by an
 * associate code or link. Whatever is wrong with it, the buyer carries on
 * as a direct buyer, and staff see on the intake review what was given and
 * why it was not applied. Node twin: buyerNeverSeesCodeErrors.test.js.
 */
final class BuyerNeverSeesCodeErrorsTest extends DbTestCase
{
    private int $admin;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createTestUser('Admin');
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
    }

    private function associate(array $fields = []): array
    {
        $id = AssociateRepository::create($fields + ['name' => 'A6 Assoc ' . $this->tag . bin2hex(random_bytes(2)), 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'a6-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active'], $this->admin);
        AssociateCodeService::issue($id, 'Q' . $this->tag);
        return AssociateRepository::find($id);
    }

    /** @return array{associate: ?array, note: ?string, error: ?string} */
    private function intro(?string $code, ?string $token = null): array
    {
        return AssociateIntakeService::introducer($code, $token);
    }

    public function testEveryBadCodeOrLinkIsIgnoredSilentlyWithAReasonForStaff(): void
    {
        $a = $this->associate();
        // D-479 (owner 4 Dec 2026): a personal code registers nobody — any code, right or wrong, is simply ignored.
        foreach ([(string) $a['personal_code'], 'NXA-MISTYPED-ZZ'] as $code) {
            self::assertSame(['associate' => null, 'invitation' => null, 'error' => null, 'note' => null], $this->intro($code), $code);
        }
        $cases = [];
        // Suspended and ended associates: their link is not applied.
        $s = $this->associate(['status' => 'suspended']);
        $cases['suspended'] = [$this->intro(null, AssociateInvitationRepository::createLink((int) $s['id'], 'A6 Susp Buyer', 'Netherlands')['token']), 'the associate is suspended'];
        $e = $this->associate(['status' => 'ended']);
        $cases['ended'] = [$this->intro(null, AssociateInvitationRepository::createLink((int) $e['id'], 'A6 Ended Buyer', 'Netherlands')['token']), 'the associate is ended'];
        // Links: unknown token, expired link.
        $cases['bad link'] = [$this->intro(null, 'not-a-real-token-' . $this->tag), 'the link is not valid'];
        $inv = AssociateInvitationRepository::createLink((int) $a['id'], 'A6 Link Buyer', 'Netherlands');
        Database::connection()->prepare('UPDATE associate_invitations SET expires_at = NOW() - INTERVAL 1 DAY WHERE id = :id')->execute(['id' => $inv['id']]);
        $cases['expired link'] = [$this->intro(null, $inv['token']), 'the link expired or was already used'];

        foreach ($cases as $name => [$r, $reason]) {
            self::assertNull($r['associate'], "{$name}: not applied");
            self::assertNull($r['error'], "{$name}: the buyer sees no error");
            self::assertStringContainsString("given but not applied: {$reason}.", (string) $r['note'], $name);
        }

        // A link of an active associate works, with no note.
        $ok = $this->intro(null, AssociateInvitationRepository::createLink((int) $a['id'], 'A6 Good Buyer', 'Netherlands')['token']);
        self::assertSame([(int) $a['id'], null, null], [(int) $ok['associate']['id'], $ok['note'], $ok['error']]);
    }

    public function testStaffSeeTheNoteOnTheIntakeReview(): void
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO client_intake_submissions (company_legal_name, billing_address, contact_person, email, country_of_destination, status, associate_note)
                       VALUES ('A6 Review Buyer', '1 Harbour Road', 'Purchase Head', 'buyer@a6.example', 'Netherlands', 'pending', :n)")
            ->execute(['n' => 'Associate code NXA-OLD-7K given but not applied: no associate has this code.']);
        $s = AssociateIntakeService::submission((int) $pdo->lastInsertId());
        $info = AssociateIntakeService::reviewInfo($s);
        self::assertNull($info['associate']);
        self::assertContains('Associate code NXA-OLD-7K given but not applied: no associate has this code.', $info['flags']);
    }
}
