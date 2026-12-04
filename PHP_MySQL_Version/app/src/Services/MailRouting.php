<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\CompanySettingsRepository;

/**
 * Owner decision D-496 (4 Dec 2026: "we are sending all emails from one email id, client may reply to any mail and that
 * email might be distributed to everyone … must be future proof"; "the email, from and reply to should get configured
 * automatically"). Every e-mail to a buyer or supplier is sent FROM its department's mailbox, with Reply-To that mailbox
 * and a copy only to that mailbox — chosen by what the e-mail is about, never by the person sending it:
 *   Quotation, Buyer PO, PI, OC, amendments, buyer links and messages      → Sales      (mailbox_sales)
 *   Commercial Invoice, Final Debit Note, payment follow-ups, receipts     → Accounts   (mailbox_accounts)
 *   Supplier PO and supplier links                                         → Purchase   (mailbox_purchase)
 *   Shipment readiness, BL copy, BL instructions, COO / shipping sheets    → Logistics  (mailbox_logistics)
 * A department e-mail never goes to the company-wide copy list ("CC on every e-mail"). With a mailbox not set, the mail
 * goes from the main address with the main Reply-To (as before D-496) and no copy. Login codes and password e-mails are
 * untouched. A new document type routes itself through DOC_DEPARTMENT; one not listed there gets no department.
 * Node twin: services/mailRouting.js.
 */
final class MailRouting
{
    public const DEPARTMENTS = ['sales' => 'Sales', 'accounts' => 'Accounts & Finance', 'purchase' => 'Procurement', 'logistics' => 'Logistics'];

    /** Document type code => department whose mailbox sends it. */
    public const DOC_DEPARTMENT = [
        'QT' => 'sales', 'BUYERPO' => 'sales', 'PI' => 'sales', 'OC' => 'sales', 'AMD' => 'sales',
        'CI' => 'accounts', 'FDN' => 'accounts', 'CHECKLIST_2_FINANCE' => 'accounts',
        'SUPPO' => 'purchase',
        'BLI' => 'logistics', 'COOPREP' => 'logistics', 'ESI' => 'logistics',
    ];

    /** Follow-up template => department (EmailPolicy::TEMPLATE_KINDS). */
    public const TEMPLATE_DEPARTMENT = [
        'payment_followup' => 'accounts', 'balance_receipt_confirmation' => 'accounts',
        'shipment_readiness' => 'logistics', 'bl_copy_sent' => 'logistics',
    ];

    /** E-mail kind (EmailPolicy::KINDS) => department, when no document or template says otherwise. */
    public const KIND_DEPARTMENT = [
        'buyer_documents' => 'sales', 'buyer_links' => 'sales', 'buyer_messages' => 'sales',
        'buyer_followups' => 'accounts', 'supplier_links' => 'purchase',
    ];

    /** The department an e-mail belongs to, or null (staff, associate and security e-mails). */
    public static function department(?string $kind, ?string $docType = null, ?string $template = null): ?string
    {
        if ($docType !== null && $docType !== '') {
            return self::DOC_DEPARTMENT[$docType] ?? null;
        }
        if ($template !== null && isset(self::TEMPLATE_DEPARTMENT[$template])) {
            return self::TEMPLATE_DEPARTMENT[$template];
        }
        return $kind !== null ? (self::KIND_DEPARTMENT[$kind] ?? null) : null;
    }

    /** The department's mailbox ('' = not set). */
    public static function mailbox(string $department): string
    {
        $v = trim((string) (CompanySettingsRepository::get('mailbox_' . $department) ?? ''));
        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
    }

    /**
     * From, Reply-To and copy for one e-mail. 'department' null = not a department e-mail: the caller keeps today's
     * defaults (main From, main Reply-To, company copy list).
     *
     * @return array{department: ?string, from: ?string, reply_to: ?string, cc: list<string>}
     */
    public static function route(?string $kind, ?string $docType = null, ?string $template = null, string $to = ''): array
    {
        $dept = self::department($kind, $docType, $template);
        if ($dept === null) {
            return ['department' => null, 'from' => null, 'reply_to' => null, 'cc' => []];
        }
        $box = self::mailbox($dept);
        if ($box === '') {
            return ['department' => $dept, 'from' => null, 'reply_to' => null, 'cc' => []];
        }
        return ['department' => $dept, 'from' => $box, 'reply_to' => $box, 'cc' => strcasecmp($box, $to) === 0 ? [] : [$box]];
    }
}
