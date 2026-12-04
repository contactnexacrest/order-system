<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repositories\CompanySettingsRepository;
use App\Services\MailRouting;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-496 (4 Dec 2026): every buyer / supplier e-mail goes FROM its department's mailbox, with Reply-To
 * that mailbox and a copy only to it — chosen automatically by what the e-mail is about; never the company copy list.
 * Node twin: tests/integration/mailRoutingD496.test.js.
 */
final class MailRoutingD496Test extends DbTestCase
{
    private const BOXES = ['sales' => 'sales@email.com', 'accounts' => 'accounts@email.com', 'purchase' => 'purchase@email.com', 'logistics' => 'logistics@email.com'];

    protected function tearDown(): void
    {
        foreach (array_keys(self::BOXES) as $d) {
            CompanySettingsRepository::set('mailbox_' . $d, '');
        }
        parent::tearDown();
    }

    public function testEachEmailFindsItsDepartment(): void
    {
        self::assertSame('sales', MailRouting::department('buyer_documents', 'QT'));
        self::assertSame('sales', MailRouting::department('buyer_documents', 'PI'));
        self::assertSame('accounts', MailRouting::department('buyer_documents', 'CI'), 'a buyer invoice goes from Accounts');
        self::assertSame('accounts', MailRouting::department('buyer_documents', 'FDN'));
        self::assertSame('accounts', MailRouting::department('buyer_followups', null, 'payment_followup'));
        self::assertSame('logistics', MailRouting::department('buyer_followups', null, 'bl_copy_sent'));
        self::assertSame('purchase', MailRouting::department('supplier_links'));
        self::assertSame('sales', MailRouting::department('buyer_links'));
        self::assertNull(MailRouting::department('staff_approvals'), 'staff e-mails keep the defaults');
        self::assertNull(MailRouting::department('login_code'));
        self::assertNull(MailRouting::department('buyer_documents', 'NEWTYPE'), 'an unknown document type gets no department');
    }

    public function testFromReplyToAndCopyComeFromTheMailbox(): void
    {
        self::assertSame(['department' => 'accounts', 'from' => null, 'reply_to' => null, 'cc' => []],
            MailRouting::route('buyer_documents', 'CI', null, 'buyer@example.com'), 'no mailbox set: main address, and no company copy');
        foreach (self::BOXES as $d => $box) {
            CompanySettingsRepository::set('mailbox_' . $d, $box);
        }
        self::assertSame(['department' => 'accounts', 'from' => 'accounts@email.com', 'reply_to' => 'accounts@email.com', 'cc' => ['accounts@email.com']],
            MailRouting::route('buyer_documents', 'CI', null, 'buyer@example.com'));
        self::assertSame('sales@email.com', MailRouting::route('buyer_documents', 'OC', null, 'buyer@example.com')['from']);
        self::assertSame('purchase@email.com', MailRouting::route('supplier_links', null, null, 'supplier@example.com')['reply_to']);
        self::assertSame('logistics@email.com', MailRouting::route('buyer_followups', null, 'shipment_readiness', 'buyer@example.com')['from']);
        self::assertSame([], MailRouting::route('buyer_documents', 'QT', null, 'sales@email.com')['cc'], 'never a copy to the address it is sent to');
        self::assertNull(MailRouting::route('staff_approvals', null, null, 'md@email.com')['department']);
        CompanySettingsRepository::set('mailbox_sales', 'not an e-mail');
        self::assertNull(MailRouting::route('buyer_documents', 'QT', null, 'buyer@example.com')['from'], 'an invalid address is ignored');
    }
}
