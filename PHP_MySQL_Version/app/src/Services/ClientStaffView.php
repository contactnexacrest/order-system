<?php

declare(strict_types=1);

namespace App\Services;

/**
 * D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-staff-order-client/staff-2/3): the summary at the top of the staff client
 * page — five key facts (red when something needs action) and the "Needs attention" list. Reads only
 * what the page already shows; changes no rule. Node twin: services/clientStaffView.js.
 */
final class ClientStaffView
{
    /** Open order value by currency: active and disputed orders, from their product lines. @param list<array<string,mixed>> $orders @return array<string,float> */
    public static function openValues(array $orders): array
    {
        $out = [];
        foreach ($orders as $o) {
            if (!in_array((string) $o['status'], ['active', 'disputed'], true)) {
                continue;
            }
            $cur = (string) ($o['currency_code'] ?? '');
            $out[$cur] = round(($out[$cur] ?? 0.0) + (float) \App\Repositories\OrderProductRepository::totalFobValue((int) $o['id']), 2);
        }
        ksort($out);
        return $out;
    }

    /** "USD 1,250.00 + EUR 90.00", or '' when none. @param array<string,float> $values */
    public static function money(array $values): string
    {
        $parts = [];
        foreach ($values as $cur => $amt) {
            if ($amt > 0) {
                $parts[] = trim($cur . ' ' . number_format($amt, 2));
            }
        }
        return implode(' + ', $parts);
    }

    /**
     * @param list<array<string,mixed>> $orders
     * @param array<string,mixed>|null $ecgc ComplianceTrackingService::ecgcPosition() or null when not shown to this person
     * @param array<string,mixed>|null $login client_logins row
     * @param int|null $agreements number of agreements, null when not shown to this person
     * @return array{facts: list<array{k:string,v:string,s:string,alert?:bool,tab?:string}>, attention: list<array{text:string,button:string,tab:string}>}
     */
    public static function summary(array $orders, bool $money, ?array $ecgc, ?array $login, ?int $agreements): array
    {
        $active = count(array_filter($orders, static fn (array $o): bool => in_array((string) $o['status'], ['active', 'disputed'], true)));
        $shipped = count(array_filter($orders, static fn (array $o): bool => in_array((string) $o['status'], ['shipped_docs_sent', 'complete'], true)));
        $facts = [['k' => 'Orders', 'v' => (string) count($orders), 's' => $active . ' active · ' . $shipped . ' shipped', 'tab' => 'client-orders']];
        if ($money) {
            $open = self::money(self::openValues($orders));
            $facts[] = ['k' => 'Open order value', 'v' => $open !== '' ? $open : 'None', 's' => 'active orders', 'tab' => 'client-orders'];
        }
        $attention = [];
        if ($ecgc !== null) {
            $openOrders = (int) ($ecgc['open_orders'] ?? 0);
            if ($ecgc['limit'] === null) {
                $facts[] = ['k' => 'ECGC credit limit', 'v' => 'Not recorded', 's' => $openOrders > 0 ? 'open orders not covered' : 'no open orders', 'alert' => $openOrders > 0, 'tab' => 'ecgc'];
                if ($openOrders > 0) {
                    $attention[] = ['text' => 'No ECGC credit limit recorded — ' . $openOrders . ' open order' . ($openOrders === 1 ? '' : 's') . ' not covered', 'button' => 'Record limit', 'tab' => 'ecgc'];
                }
            } else {
                $facts[] = ['k' => 'ECGC credit limit', 'v' => $money ? trim((string) $ecgc['currency'] . ' ' . number_format((float) $ecgc['limit'], 2)) : 'Recorded',
                    's' => $ecgc['warning'] !== null ? 'open orders above the limit' : (!empty($ecgc['valid_to']) ? 'valid until ' . \App\Helpers\Dates::short((string) $ecgc['valid_to']) : 'recorded'),
                    'alert' => $ecgc['warning'] !== null, 'tab' => 'ecgc'];
                if ($ecgc['warning'] !== null) {
                    $attention[] = ['text' => $money ? (string) $ecgc['warning'] : 'Open orders are above (or outside) the ECGC-approved limit — check with Finance.', 'button' => 'Open', 'tab' => 'ecgc'];
                }
            }
        }
        if ($login === null) {
            $facts[] = ['k' => 'Portal login', 'v' => 'Not created yet', 's' => 'made when the first advance clears', 'tab' => 'client-portal'];
        } else {
            $facts[] = ['k' => 'Portal login', 'v' => (int) $login['is_active'] === 1 ? 'Active' : 'Switched off',
                's' => !empty($login['last_login_at']) ? 'last login ' . \App\Helpers\Dates::short(substr((string) $login['last_login_at'], 0, 10)) : 'never logged in', 'tab' => 'client-portal'];
        }
        if ($agreements !== null) {
            $facts[] = ['k' => 'Agreements', 'v' => $agreements === 0 ? 'None' : (string) $agreements, 's' => $agreements === 0 ? 'add one if signed' : 'on record', 'tab' => 'client-documents'];
        }
        return ['facts' => $facts, 'attention' => $attention];
    }
}
