<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateClientHelp;
use App\Services\AssociateCodeService;
use App\Services\AssociateIntakeService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-463 (4 Dec 2026): an associate is never stuck watching his client in a list — he sees what is happening
 * and can resend the confirmation e-mail, correct the buyer's e-mail, send a new link and ask NexaCrest.
 * Node twin: associateClientHelpD463.test.js.
 */
final class AssociateClientHelpD463Test extends DbTestCase
{
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createTestUser('Admin');
    }

    private function associate(): array
    {
        $id = AssociateRepository::create(['name' => 'D463 Help ' . bin2hex(random_bytes(3)), 'based_in' => 'abroad', 'currency_code' => 'USD',
            'email' => 'd463h-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active'], $this->admin);
        AssociateCodeService::issue($id, 'H' . strtoupper(bin2hex(random_bytes(3))));
        return AssociateRepository::find($id);
    }

    /** A request sent with his personal code (as the public form does). @return array{0: array, 1: array} [invitation, submission] */
    private function request(array $a, string $company): array
    {
        $pdo = Database::connection();
        $pdo->prepare("INSERT INTO client_intake_submissions (company_legal_name, billing_address, contact_person, email, country_of_destination, status, submitted_at)
            VALUES (:c, '1 Harbour Road', 'Purchase Head', :e, 'Netherlands', 'pending', NOW())")->execute(['c' => $company, 'e' => 'buyer@' . bin2hex(random_bytes(4)) . '.example']);
        $sid = (int) $pdo->lastInsertId();
        AssociateIntakeService::attach($sid, $a, null, $company, 'Netherlands', 'buyer@old.example', true, null, (string) $a['personal_code']);
        $s = AssociateIntakeService::submission($sid);
        return [AssociateInvitationRepository::find((int) $s['associate_invitation_id']), $s];
    }

    public function testHeSeesWhatIsHappeningAndCanResendTheConfirmation(): void
    {
        $a = $this->associate();
        [$inv, $s] = $this->request($a, 'Help Buyer BV ' . bin2hex(random_bytes(2)));
        $st = AssociateClientHelp::state($inv);
        self::assertSame('Request received — NexaCrest is preparing the quotation', $st['label']);
        self::assertSame(['resend', 'email', 'ask'], $st['actions']);

        [$ok, $msg] = AssociateClientHelp::resendConfirmation($a, (int) $inv['id']);
        self::assertFalse($ok);
        self::assertStringContainsString('less than 10 minutes ago', $msg);
        Database::connection()->exec("UPDATE client_intake_submissions SET confirm_sent_at = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE id = {$s['id']}");
        [$ok, $msg] = AssociateClientHelp::resendConfirmation($a, (int) $inv['id']);
        self::assertTrue($ok, $msg);
        self::assertSame(2, (int) AssociateIntakeService::submission((int) $s['id'])['confirm_sent_count']);

        // Another associate cannot act on his entry.
        self::assertFalse(AssociateClientHelp::resendConfirmation($this->associate(), (int) $inv['id'])[0]);

        // Once the buyer clicked, nothing to resend.
        Database::connection()->exec("UPDATE client_intake_submissions SET email_verified_at = NOW() WHERE id = {$s['id']}");
        self::assertSame(['ask'], AssociateClientHelp::state($inv)['actions']);
    }

    public function testHeCorrectsTheBuyersEmailAndStaffThenCheckTheBuyer(): void
    {
        $a = $this->associate();
        [$inv, $s] = $this->request($a, 'Mail Buyer BV ' . bin2hex(random_bytes(2)));
        self::assertFalse(AssociateClientHelp::correctBuyerEmail($a, (int) $inv['id'], 'not-an-email')[0]);
        [$ok] = AssociateClientHelp::correctBuyerEmail($a, (int) $inv['id'], 'Purchase@Right-Buyer.example');
        self::assertTrue($ok);
        $row = AssociateIntakeService::submission((int) $s['id']);
        self::assertSame(['purchase@right-buyer.example', 1], [$row['email'], (int) $row['email_changed_by_associate']]);
        self::assertTrue(AssociateIntakeService::needsStaffCheck($row), 'an e-mail the associate changed: staff confirm the buyer');
        self::assertContains('The associate changed the buyer\'s e-mail — confirm the buyer yourself before accepting.', AssociateIntakeService::reviewInfo($row)['flags']);
        $audit = Database::connection()->query("SELECT old_value, new_value FROM audit_log WHERE action_type = 'ASSOCIATE_CHANGED_BUYER_EMAIL' AND entity_id = {$s['id']}")->fetch();
        self::assertSame('purchase@right-buyer.example', $audit['new_value']);
    }

    public function testHeAsksNexaCrestAndGetsANewLinkForAnExpiredOne(): void
    {
        $a = $this->associate();
        [$inv] = $this->request($a, 'Ask Buyer BV ' . bin2hex(random_bytes(2)));
        self::assertFalse(AssociateClientHelp::ask($a, (int) $inv['id'], 'nonsense', '')[0]);
        for ($n = 1; $n <= 3; $n++) {
            self::assertTrue(AssociateClientHelp::ask($a, (int) $inv['id'], 'remind', 'The buyer is waiting for the price')[0]);
        }
        self::assertStringContainsString('already asked about this client 3 times today', AssociateClientHelp::ask($a, (int) $inv['id'], 'help', '')[1]);
        $msg = (string) Database::connection()->query("SELECT body FROM associate_messages WHERE associate_id = {$a['id']} ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertStringContainsString('Please remind — no reply yet. The buyer is waiting for the price', $msg);

        $link = AssociateInvitationRepository::createLink((int) $a['id'], 'Expired Buyer GmbH', 'Germany');
        self::assertFalse(AssociateClientHelp::newLink($a, (int) $link['id'])[0], 'a usable link needs no new one');
        Database::connection()->exec("UPDATE associate_invitations SET status = 'expired', expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = {$link['id']}");
        $old = AssociateInvitationRepository::find((int) $link['id']);
        self::assertSame('Link expired — not used', AssociateClientHelp::state($old)['label']);
        [$ok, , $url] = AssociateClientHelp::newLink($a, (int) $link['id']);
        self::assertTrue($ok);
        self::assertStringContainsString('/invite/', (string) $url);
        self::assertSame('Expired Buyer GmbH', AssociateInvitationRepository::forAssociate((int) $a['id'])[0]['company_name']);
    }
}
