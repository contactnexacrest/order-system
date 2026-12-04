<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AssociatePortalRepository;

/**
 * D-471 (owner 4 Dec 2026: "approve buyer mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-buyer-portal 1–4): the buyer portal's "Waiting for you" list, the
 * five-step progress track, the "Next:" line and the "Latest from us" list.
 * It only reads what the buyer could already see; it never adds information (D-106, D-127,
 * D-133, D-206 decide what is shown). Node twin: services/clientPortalView.js.
 */
final class ClientPortalView
{
    /** The buyer's five steps (the labels of AssociatePortalRepository::stageLabel, D-330). */
    public const STEPS = ['Quotation', 'Order confirmed', 'In production', 'Shipping', 'Shipped'];

    /**
     * One class per step for the track: 'd' done, 'c' current, '' not yet. Empty for a
     * cancelled order or one that did not go ahead (no track then).
     * @return list<string>
     */
    public static function track(array $order): array
    {
        $label = AssociatePortalRepository::stageLabel($order);
        $at = array_search($label, self::STEPS, true);
        if ($at === false) {
            return [];
        }
        $out = [];
        foreach (self::STEPS as $i => $_) {
            $out[] = $label === 'Shipped' ? 'd' : ($i < $at ? 'd' : ($i === $at ? 'c' : ''));
        }
        return $out;
    }

    /**
     * What the buyer has to do on one order, in the order they should do it.
     * @param array<string,mixed>|null $ocAck   order_oc_acknowledgments row (or null)
     * @param list<array<string,mixed>> $paymentReports
     * @return list<array{key:string,title:string,detail:string,button:string,tab:string}>
     */
    public static function waiting(array $order, ?array $ocAck, int $poFiles, bool $advanceCleared, ?string $paymentRefusal, array $paymentReports, ?array $feedback): array
    {
        $status = (string) ($order['status'] ?? '');
        if (in_array($status, ['cancelled', 'lost'], true)) {
            return [];
        }
        $out = [];
        if ($ocAck !== null && ($ocAck['acknowledged_at'] ?? null) === null) {
            $out[] = ['key' => 'confirm', 'title' => 'Confirm your order', 'detail' => 'Check the Order Confirmation and press "Yes, this is correct — please go ahead".', 'button' => 'Confirm', 'tab' => 'confirm-order'];
        }
        if (!$advanceCleared && $poFiles === 0) {
            $out[] = ['key' => 'po', 'title' => 'Upload your signed purchase order', 'detail' => 'A scan or PDF of your signed purchase order, with your PO number.', 'button' => 'Upload', 'tab' => 'purchase-order'];
        }
        $advanceTold = array_filter($paymentReports, static fn (array $r): bool => ($r['payment_type'] ?? '') === 'advance') !== [];
        if ($paymentRefusal === null && !$advanceCleared && !$advanceTold) {
            $out[] = ['key' => 'payment', 'title' => 'Tell us about your advance payment', 'detail' => 'When you have paid the advance in the Proforma Invoice, tell us the bank reference.', 'button' => 'Report payment', 'tab' => 'payments'];
        }
        if (in_array($status, ['shipped_docs_sent', 'complete'], true) && $feedback === null) {
            $out[] = ['key' => 'review', 'title' => 'Tell us how we did', 'detail' => 'Your review of this order — it takes a minute.', 'button' => 'Leave a review', 'tab' => 'feedback'];
        }
        return $out;
    }

    /** The one "Next:" line at the top of an order. */
    public static function nextLine(array $order, array $waiting): string
    {
        $keys = array_column($waiting, 'key');
        if (in_array('confirm', $keys, true)) {
            return 'Please check the Order Confirmation and confirm your order.';
        }
        if (in_array('po', $keys, true) && in_array('payment', $keys, true)) {
            return 'Upload your signed purchase order and pay the advance. Production starts when your advance reaches us.';
        }
        if (in_array('po', $keys, true)) {
            return 'Upload your signed purchase order.';
        }
        if (in_array('payment', $keys, true)) {
            return 'Pay the advance and tell us. Production starts when your advance reaches us.';
        }
        return match (AssociatePortalRepository::stageLabel($order)) {
            'Quotation' => 'We are preparing your order. We will send you the documents here.',
            'Order confirmed' => 'Nothing to do for you now. We will tell you when production starts.',
            'In production' => 'Your goods are being made. We will tell you when they are ready to ship.',
            'Shipping' => 'Your goods are on the way to shipment. The shipping documents will appear under Documents.',
            'Shipped' => in_array('review', $keys, true) ? 'Your order has shipped. Tell us how we did.' : 'Your order has shipped. Thank you.',
            'Cancelled' => 'This order was cancelled.',
            default => 'This order did not go ahead.',
        };
    }

    /** "Waiting for you: confirm, PO, payment" — or '' when nothing waits. */
    public static function waitingChip(array $waiting): string
    {
        if ($waiting === []) {
            return '';
        }
        $words = ['confirm' => 'confirm', 'po' => 'PO', 'payment' => 'payment', 'review' => 'review'];
        return 'Waiting for you: ' . implode(', ', array_map(static fn (array $w): string => $words[$w['key']] ?? $w['key'], $waiting));
    }

    /** "Black Galaxy Granite Slabs, 420 SQM" (+ "and 2 more"). @param list<array<string,mixed>> $products */
    public static function productLine(array $products): string
    {
        if ($products === []) {
            return '';
        }
        $p = $products[0];
        $qty = self::qty($p['quantity'] ?? 0);
        $line = trim((string) ($p['description'] ?? '')) . ((float) ($p['quantity'] ?? 0) != 0.0 ? ', ' . $qty . ' ' . trim((string) ($p['unit'] ?? '')) : '');
        return trim($line) . (count($products) > 1 ? ' and ' . (count($products) - 1) . ' more' : '');
    }

    /** 50.000 → "50", 1250.5 → "1,250.5". */
    public static function qty($quantity): string
    {
        return rtrim(rtrim(number_format((float) $quantity, 3, '.', ','), '0'), '.');
    }

    /** The buyer's PO number, or null when none was given ("NIL" means none). */
    public static function poNumber(array $order): ?string
    {
        $v = trim((string) ($order['buyers_po_ref'] ?? ''));
        return $v === '' || strtoupper($v) === 'NIL' ? null : $v;
    }

    /**
     * "Latest from us": customer-facing documents (only when downloads are shown) and our
     * messages, newest first.
     * @param list<array{order:array<string,mixed>,documents:list<array<string,mixed>>,comments:list<array<string,mixed>>}> $perOrder
     * @return list<array{when:string,text:string,url:string,link:string}>
     */
    public static function latest(array $perOrder, bool $downloadsHidden, int $limit = 5): array
    {
        $items = [];
        foreach ($perOrder as $o) {
            $ref = (string) ($o['order']['order_reference'] ?? '');
            $id = (int) $o['order']['id'];
            if (!$downloadsHidden) {
                foreach ($o['documents'] as $d) {
                    $items[] = ['when' => (string) $d['generated_at'], 'text' => $d['document_type_name'] . ' ready — ' . $ref, 'url' => '/client/documents/' . (int) $d['id'] . '/download', 'link' => 'Download'];
                }
            }
            foreach ($o['comments'] as $c) {
                if (($c['author_type'] ?? '') !== 'staff') {
                    continue;
                }
                $body = trim((string) ($c['body'] ?? ''));
                $items[] = ['when' => (string) $c['created_at'], 'text' => 'Message from NexaCrest on ' . $ref . ($body !== '' ? ': "' . mb_strimwidth($body, 0, 70, '…') . '"' : ''), 'url' => '/client/orders/' . $id . '#order-updates', 'link' => 'Read'];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['when'], $a['when']));
        return array_slice($items, 0, $limit);
    }
}
