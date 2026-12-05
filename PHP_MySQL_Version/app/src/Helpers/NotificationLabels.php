<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * App audit 5 Dec 2026 (owner "approve all", mockup a01): the Notifications page shows each notification's
 * kind in plain words ("New quotation request") instead of its code ("client_intake_submitted").
 * One entry for every notification type the app creates; a code not listed is read out in words.
 * Node twin: helpers/notificationLabels.js (same wording).
 */
final class NotificationLabels
{
    public const LABELS = [
        'agreement_expiry' => 'Agreement ending soon',
        'amendment_pending_md_approval' => 'Amendment waiting for MD approval',
        'associate_agreement_renewed' => 'Associate agreement renewed',
        'associate_agreement_review' => 'Associate rates to review before renewal',
        'associate_bank_change' => 'Associate bank details to check',
        'associate_client_help' => 'Associate asked for help with a client',
        'associate_document_uploaded' => 'Associate uploaded a document',
        'associate_message' => 'Message from an associate',
        'associate_rate_changed' => 'Associate commission rate changed',
        'associate_registration' => 'New associate registration',
        'associate_tds_26q' => 'Associate TDS return (26Q) due',
        'associate_tds_deposit' => 'Associate TDS to deposit',
        'backup_code_used' => 'Backup sign-in code used',
        'balance_overdue' => 'Balance payment overdue',
        'bank_change_refused' => 'Bank details change refused',
        'benefit_claim_deadline' => 'Export benefit claim deadline',
        'buyer_details_change_decided' => 'Buyer details change decided',
        'buyer_details_change_requested' => 'Buyer details change to approve',
        'buyer_details_refreshed' => 'Buyer details updated on a draft order',
        'buyer_oc_acknowledged' => 'Buyer acknowledged the order confirmation',
        'buyer_po_uploaded_by_client' => 'Buyer uploaded their signed PO',
        'client_intake_submitted' => 'New quotation request',
        'client_intake_updated' => 'Quotation request updated',
        'client_payment_reported' => 'Buyer reported a payment',
        'complaint_raised' => 'Complaint raised',
        'complaint_reply_from_client' => 'Buyer replied to a complaint',
        'destination_changed' => 'Destination changed',
        'dispute_overdue' => 'Dispute reply overdue',
        'dispute_raised' => 'Dispute raised',
        'document_review_assigned' => 'Document to review',
        'ebrc_missing_monthly' => 'eBRC / FIRC still missing',
        'ecgc_declaration_due' => 'ECGC declaration due',
        'ecgc_declaration_overdue' => 'ECGC declaration overdue',
        'ecgc_policy_expiring' => 'ECGC policy ending soon',
        'email_send_cancelled' => 'E-mail send cancelled',
        'email_send_failed' => 'E-mail could not be sent',
        'email_send_pending_approval' => 'E-mail waiting for your approval',
        'email_send_rejected' => 'E-mail send rejected',
        'fdn_overdue' => 'Freight payment overdue',
        'fx_rate_approval' => 'Exchange rate waiting for approval',
        'incentive_lock_reminder' => 'Team incentives ready to lock',
        'inspection_failed' => 'Inspection failed',
        'lc_expiry_soon' => 'Letter of credit ending soon',
        'lc_last_shipment_soon' => 'Letter of credit: last shipment date soon',
        'lc_presentation_soon' => 'Letter of credit: documents due soon',
        'line_price_approval' => 'Line price waiting for approval',
        'line_price_refused' => 'Line price refused',
        'lut_escalation' => 'LUT ending soon (escalated)',
        'lut_expiry' => 'LUT ending soon',
        'merchant_trade_rbi' => 'Merchant trade: RBI deadline',
        'order_assigned' => 'Order assigned to you',
        'order_cancellation_approved' => 'Order cancellation approved',
        'order_cancellation_rejected' => 'Order cancellation refused',
        'order_cancellation_requested' => 'Order cancellation to approve',
        'order_comment_from_client' => 'New message from the buyer',
        'order_department_owner' => 'Order handed to you for your department',
        'order_feedback_submitted' => 'Buyer feedback received',
        'payment_terms_approval_needed' => 'Payment terms waiting for approval',
        'pi_expired' => 'Proforma Invoice expired',
        'pi_intake_submitted' => 'PI-stage details received',
        'pre_shipment_inspection_reminder' => 'Pre-shipment inspection reminder',
        'price_request' => 'Associate price request',
        'prospect_expiry_reminder' => 'Prospect quotation expiring soon',
        'purchase_above_limit' => 'Purchase above the limit',
        'purchase_renegotiate' => 'Purchase to renegotiate',
        'quotation_expired' => 'Quotation expired',
        'rcmc_escalation' => 'RCMC ending soon (escalated)',
        'rcmc_expiry' => 'RCMC ending soon',
        'reorder_request_submitted' => 'Reorder request received',
        'review_assigned' => 'Document to review',
        'review_rejected' => 'Document review rejected',
        'sales_target_behind' => 'Sales target behind',
        'sales_target_no_owner' => 'Sales target with no owner',
        'sales_target_review' => 'Sales targets to review',
        'short_payment_approval' => 'Short payment waiting for approval',
        'supplier_po_ack_uploaded_by_supplier' => 'Supplier acknowledged the PO',
        'zoho_sync_failed' => 'Zoho sync failed',
    ];

    public static function label(?string $type): string
    {
        $type = trim((string) $type);
        if ($type === '') {
            return 'Notice';
        }
        return self::LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }
}
