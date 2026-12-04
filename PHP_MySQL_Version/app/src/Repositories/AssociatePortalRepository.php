<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;
use App\Services\AssociateCommission;
use App\Services\IncentiveService;

/**
 * Owner decision 1 Nov 2026 (AS-2 … AS-4): what the associate portal shows —
 * only the associate's own clients and their orders: order reference, a short
 * product description, the product FOB value, the stage in plain words,
 * whether the buyer has paid in full (no amounts), and the commission.
 * Never unit prices, costs, profit, suppliers, documents or buyer payment
 * amounts.
 */
final class AssociatePortalRepository
{
    /** Plain-word stage, as a buyer would see it. */
    public static function stageLabel(array $order): string
    {
        $status = (string) $order['status'];
        if ($status === 'cancelled') {
            return 'Cancelled';
        }
        if ($status === 'lost') {
            return 'Did not go ahead';
        }
        if (in_array($status, ['shipped_docs_sent', 'complete'], true)) {
            return 'Shipped';
        }
        // stages_master: 1 quotation · 2 buyer PO · 3 PI · 4 OC/production · 5 supplier PO · 6 freight · 7 BL · 8 commercial invoice · 9 closure
        $n = (int) ($order['current_stage_number'] ?? 1);
        return match (true) {
            $n <= 1 => 'Quotation',
            $n <= 3 => 'Order confirmed',
            $n <= 5 => 'In production',
            $n <= 8 => 'Shipping',
            default => 'Shipped',
        };
    }

    /** @return list<array<string,mixed>> the associate's clients with first order and the 10-day window */
    public static function clients(int $associateId): array
    {
        $out = [];
        foreach (AssociateRepository::clients($associateId) as $c) {
            $stmt = Database::connection()->prepare("SELECT MIN(DATE(created_at)) FROM orders WHERE client_id = :c AND status NOT IN ('cancelled','lost')");
            $stmt->execute(['c' => $c['id']]);
            $c['first_order_on'] = $stmt->fetchColumn() ?: null;
            $c['came_via'] = self::cameVia($c);
            $ord = Database::connection()->prepare("SELECT id, order_reference FROM orders WHERE client_id = :c AND status NOT IN ('cancelled','lost') AND is_test_data = 0 ORDER BY id");
            $ord->execute(['c' => $c['id']]);
            $__rows = $ord->fetchAll();
            $c['order_refs'] = array_map(static fn (array $r): string => (string) $r['order_reference'], $__rows);
            $c['order_ids'] = array_map(static fn (array $r): int => (int) $r['id'], $__rows); // D-467: each order is a link
            $out[] = $c;
        }
        return $out;
    }

    /** D-254: how a client came to the associate — which code, a buyer registration link, or linked by NexaCrest. */
    public static function cameVia(array $client): string
    {
        $source = (string) ($client['associate_source'] ?? '');
        $inv = !empty($client['associate_invitation_id']) ? AssociateInvitationRepository::find((int) $client['associate_invitation_id']) : null;
        if ($source === 'code' || ($inv['kind'] ?? '') === 'personal_code') {
            return !empty($inv['code_used']) ? 'Code ' . $inv['code_used'] : 'Personal code';
        }
        if ($source === 'link' || ($inv['kind'] ?? '') === 'client_link') {
            return 'Buyer registration link';
        }
        return ['staff' => 'Linked by NexaCrest', 'md_change' => 'Changed by NexaCrest'][$source] ?? ($source !== '' ? $source : '—');
    }

    /** @return list<array<string,mixed>> every order of the associate's clients, newest first */
    public static function orders(int $associateId, ?int $orderId = null): array
    {
        $sql = 'SELECT o.id, o.order_reference, o.status, o.created_at, o.client_id, sm.stage_number AS current_stage_number, o.buyer_po_received_on, o.associate_rate_pct, o.associate_rate_source,
                       c.company_legal_name, o.currency_code, oi.locked_at, oi.fully_paid_on, oi.associate_id AS paid_associate_id, oi.associate_amount_fc,
                       oi.associate_rate_pct AS locked_rate, oi.associate_mode, oi.incentive_month, oi.associate_fixed_at
                  FROM orders o JOIN clients c ON c.id = o.client_id
                  LEFT JOIN stages_master sm ON sm.id = o.current_stage_id
                  LEFT JOIN order_incentives oi ON oi.order_id = o.id
                 WHERE c.associate_id = :a AND o.is_test_data = 0';
        $params = ['a' => $associateId];
        if ($orderId !== null) {
            $sql .= ' AND o.id = :o';
            $params['o'] = $orderId;
        }
        $stmt = Database::connection()->prepare($sql . ' ORDER BY o.created_at DESC, o.id DESC');
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll() as $o) {
            // D-410: the FOB value of the goods lines only — the figure the commission is worked out on (no freight, insurance, services or charges).
            $o['fob_value'] = array_sum(array_map(static fn (array $l): float => (float) $l['fob_value'], \App\Services\AssociateCommission::goodsLines((int) $o['id'])));
            $o['products'] = self::productSummary((int) $o['id']);
            $o['stage'] = self::stageLabel($o);
            $o['buyer_paid_in_full'] = IncentiveService::fullyPaidOn((int) $o['id']) !== null;
            $o['commission'] = self::commission($associateId, $o);
            $rows[] = $o;
        }
        return $rows;
    }

    /** "Granite slabs, 3 lines" — descriptions only, never prices. */
    private static function productSummary(int $orderId): string
    {
        $stmt = Database::connection()->prepare('SELECT description FROM order_products WHERE order_id = :o AND is_active = 1 ORDER BY line_no, id');
        $stmt->execute(['o' => $orderId]);
        $lines = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        if ($lines === []) {
            return '—';
        }
        $first = mb_substr((string) $lines[0], 0, 60);
        return count($lines) > 1 ? $first . ' + ' . (count($lines) - 1) . ' more' : $first;
    }

    /**
     * The commission line for one order (owner decision D-245 P3: on the invoiced FOB
     * of the goods, line by line, at the level fixed at PI, full payment only).
     * @return array{state:string, label:string, rate:?float, source:?string, amount:?float, level:?string, detail:?array}
     */
    public static function commission(int $associateId, array $o): array
    {
        $none = static fn (string $label): array => ['state' => 'none', 'label' => $label, 'rate' => null, 'source' => null, 'amount' => null, 'level' => null, 'detail' => null];
        if (in_array($o['status'], ['cancelled', 'lost'], true)) {
            return $none('No commission — order cancelled');
        }
        $repeat = 'No commission — this is a repeat order, placed more than 10 days after the first purchase order of this client';
        // D-264: fixed by itself when the buyer paid in full (or with the MD's lock, before D-264).
        if (!empty($o['locked_at']) || !empty($o['associate_fixed_at'])) {
            if ((int) ($o['paid_associate_id'] ?? 0) !== $associateId) {
                return $none($repeat);
            }
            if ((float) $o['associate_amount_fc'] <= 0) {
                return $none('No commission — the buyer did not pay this order in full');
            }
            $payout = Database::connection()->prepare("SELECT * FROM incentive_payouts WHERE order_id = :o AND payee_kind = 'associate' AND associate_id = :a AND clawback_of_payout_id IS NULL ORDER BY id LIMIT 1");
            $payout->execute(['o' => $o['id'], 'a' => $associateId]);
            $p = $payout->fetch() ?: ['status' => 'due', 'paid_on' => null, 'due_on' => null, 'payout_run_on' => null, 'order_id' => $o['id'], 'payee_kind' => 'associate', 'amount_inr' => 0];
            $claim = !empty($p['due_on']) && AssociateCommission::settings()['claim_hold'] && AssociateCommission::claimOpen((int) $o['id'], (string) $p['due_on']);
            $label = self::payoutLabel($p, $claim, (string) ($o['incentive_month'] ?? ''));
            return ['state' => $p['status'] === 'paid' ? 'paid' : ($p['status'] === 'held' || $claim ? 'held' : 'earned'), 'label' => $label,
                'rate' => $o['locked_rate'] !== null ? (float) $o['locked_rate'] : null, 'source' => $o['associate_rate_source'] ?? null, 'amount' => (float) ($p['amount_fc'] ?? $o['associate_amount_fc']),
                'level' => self::levelText($o, $associateId), 'rate_text' => self::rateText($o, $associateId), 'detail' => AssociateCommission::forOrder((int) $o['id']),
                // D-264: what an associate in India is paid, fixed in rupees (never shown to an associate abroad).
                'fixed_inr' => isset($p['amount_inr']) ? (float) $p['amount_inr'] : null, 'fixed_rate' => isset($p['fixed_rate']) && $p['fixed_rate'] !== null ? (float) $p['fixed_rate'] : null,
                'fixed_on' => $p['fixed_on'] ?? null, 'currency' => (string) $o['currency_code']];
        }
        if (($o['associate_mode'] ?? 'auto') === 'no') {
            return $none('No commission on this order (decided by NexaCrest)');
        }
        if (($o['associate_rate_source'] ?? null) === 'none') {
            return $none('No commission under your agreement');
        }
        $order = OrderRepository::find((int) $o['id']) ?? [];
        $c = AssociateCommission::forOrder((int) $o['id'], $order);
        $assoc = AssociateRepository::find($associateId);
        $assoc = $assoc !== null && \App\Services\AssociateRateCard::isRateCard($assoc) ? $assoc : null;
        if ($c === null || ($assoc !== null && ($c['level'] ?? null) === null)) {
            if ($assoc !== null) { // D-450: Option 2 — why this order of his client does not earn (removed, earning period over, ended for cause)
                return $none(self::rateCardNoneLabel($assoc, $order));
            }
            return $none(\App\Services\AssociateRules::newRules($order) ? 'No commission on this order' : $repeat);
        }
        // D-292: "Not earned yet — buyer still paying"; once paid in full (fixed the same day by itself, or by the daily job) "Earned — will be paid on <date>".
        $fullyPaidOn = IncentiveService::fullyPaidOn((int) $o['id']);
        if (!empty($c['below_min'])) { // D-410: below the minimum order value (not the client's first order)
            // D-452: Option 2's minimum is internal — the associate is never told the amount.
            return ['ladder_text' => $c['ladder_text']] + $none($assoc !== null ? 'No commission on this order' : self::belowMinLabel($associateId)); // staff still see why it does not count
        }
        // D-453 (owner 3 Dec 2026): ⚪ waiting for the buyer's advance → 🟠 eligible → 🔵 earned (full payment) → 🟢 paid.
        $label = $fullyPaidOn !== null
            ? self::EARNED_PREFIX . \App\Helpers\Dates::short(AssociateCommission::associateRunOn(AssociateCommission::dueOn((string) $fullyPaidOn)))
            : self::stageBeforeFullPayment($order);
        return ['state' => 'expected', 'label' => $label, 'rate' => $c['rate'], 'source' => $o['associate_rate_source'] ?? null, 'amount' => $c['amount_fc'],
            'level' => $c['level_label'] . ($c['level_fixed'] ? '' : ' (for now — fixed when the Proforma Invoice is issued)'),
            'rate_text' => AssociateCommission::rateLabel($c['level']) . ($c['level_fixed'] ? '' : ' for now — final when we send the buyer the proforma invoice'), 'detail' => $c];
    }

    /**
     * D-264: a fixed commission is "Fixed — due …" until its due date, then "Due — paid in the … payout run";
     * held (a buyer claim, or by NexaCrest) or paid.
     */
    public static function payoutLabel(array $p, bool $claim, string $incentiveMonth = '', ?string $today = null): string
    {
        // D-292 (owner 11 Nov 2026): the associate's statuses — "Not earned yet — buyer still paying" (see
        // commission()), "Earned — will be paid on <date>", "Paid on <date> (ref)", "On hold — a buyer claim
        // on this order is open". A hold by NexaCrest keeps its reason.
        $d = static fn ($v): string => \App\Helpers\Dates::short(substr((string) $v, 0, 10));
        $claimHeld = $p['status'] === 'held' && (string) ($p['hold_reason'] ?? '') === \App\Services\AssociatePayoutService::CLAIM_HOLD_REASON;
        return match (true) {
            // D-410 (owner 24 Nov 2026): "Paid to you on <date> · bank ref <UTR>" / "Will be paid to you on <date>".
            $p['status'] === 'paid' => 'Paid on ' . $d($p['paid_on']) . (!empty($p['paid_reference']) ? ' · bank ref ' . $p['paid_reference'] : ''),
            $claim || $claimHeld => self::CLAIM_LABEL,
            $p['status'] === 'held' => 'On hold' . (!empty($p['hold_reason']) ? ' — ' . $p['hold_reason'] : ''),
            !empty($p['payout_run_on']) => self::EARNED_PREFIX . $d($p['payout_run_on']),
            default => 'Earned — to be paid in the ' . IncentiveService::monthLabel($incentiveMonth) . ' payout',
        };
    }

    /**
     * D-453 (owner 3 Dec 2026): the stages, the same words for associates and staff — ⚪ Waiting for the buyer's advance
     * → 🟠 Eligible — waiting for the buyer's full payment → 🔵 Earned — to be paid on <date> → 🟢 Paid on <date>.
     * (Replaces D-292's "Not earned yet — buyer still paying" / "Will be paid to you on" / "Paid to you on".)
     */
    public const WAITING_LABEL = "Waiting for the buyer's advance";
    /** An order with no advance and no letter of credit becomes eligible only on full payment (D-453 (1)). */
    public const WAITING_PAYMENT_LABEL = "Waiting for the buyer's payment";
    public const ELIGIBLE_LABEL = "Eligible — waiting for the buyer's full payment";
    public const EARNED_PREFIX = 'Earned — to be paid on ';
    public const CLAIM_LABEL = 'On hold — a buyer claim on this order is open';

    /** D-410: an order below the minimum value earns nothing (the client's first order always earns). */
    public static function belowMinLabel(?int $associateId = null): string
    {
        return 'No commission — the value of the goods (FOB) is below ₹' . \App\Helpers\MoneyFormat::indian(\App\Services\AssociateRules::minOrderInr($associateId), 0) . ' (only the client\'s first order earns whatever its size)';
    }

    /** D-453: before full payment — eligible once the advance is in our bank (LC orders: the LC accepted), else waiting. */
    public static function stageBeforeFullPayment(array $order): string
    {
        if ($order !== [] && \App\Services\AssociateRules::stepTriggered($order)) {
            return self::ELIGIBLE_LABEL;
        }
        $neither = ($order['payment_method'] ?? '') !== 'LC' && (float) ($order['advance_pct'] ?? 0) <= 0;
        return $neither ? self::WAITING_PAYMENT_LABEL : self::WAITING_LABEL;
    }

    /** D-450: why an order of an Option 2 client does not earn (never an internal setting, D-452). */
    private static function rateCardNoneLabel(array $associate, array $order): string
    {
        $on = !empty($order['associate_level_fixed_at']) ? substr((string) $order['associate_level_fixed_at'], 0, 10) : date('Y-m-d');
        $r = \App\Services\AssociateRateCard::rateForOrder($associate, $order, $on);
        $why = (string) ($r['why'] ?? '');
        if (str_starts_with($why, 'earning period ended on ')) {
            return "No commission — this client's earning period ended on " . \App\Helpers\Dates::short(substr($why, 24, 10));
        }
        return match ($why) {
            'client removed' => 'No commission — no longer your client',
            'agreement ended for cause' => 'No commission — your agreement has ended',
            default => 'No commission on this order',
        };
    }

    /** D-410 / D-453: the status badge for a commission line — 'paid' (🟢), 'to_be_paid' (🔵 earned), 'eligible' (🟠), 'waiting' (⚪), or null. */
    public static function badge(array $cm): ?string
    {
        $label = (string) ($cm['label'] ?? '');
        return match ($cm['state'] ?? '') {
            'paid' => 'paid',
            'earned' => 'to_be_paid',
            'expected' => str_starts_with($label, 'Earned') ? 'to_be_paid' : ($label === self::ELIGIBLE_LABEL ? 'eligible' : 'waiting'),
            default => null,
        };
    }

    /** D-292: the % fixed on an order, as the associate sees it ("5%"), or null when none is fixed yet. */
    public static function orderRateText(array $row): ?string
    {
        if (empty($row['associate_level_kind']) || !isset($row['associate_level_value'])) {
            return null;
        }
        return AssociateCommission::rateLabel(['kind' => (string) $row['associate_level_kind'], 'value' => (float) $row['associate_level_value']]);
    }

    /** D-292: "5%" — the % fixed on the order (or the rate kept on it); never a level name (the associate's view). */
    private static function rateText(array $o, int $associateId): ?string
    {
        $order = OrderRepository::find((int) $o['id']);
        $fixed = $order !== null ? AssociateCommission::fixedLevel($order, $associateId) : null;
        if ($fixed !== null) {
            return AssociateCommission::rateLabel($fixed);
        }
        return $o['locked_rate'] !== null ? rtrim(rtrim(number_format((float) $o['locked_rate'], 2), '0'), '.') . '%' : null;
    }

    /** "Level 2 — 5%", as fixed on the order (or the rate kept on it). */
    private static function levelText(array $o, int $associateId): ?string
    {
        $order = OrderRepository::find((int) $o['id']);
        $fixed = $order !== null ? AssociateCommission::fixedLevel($order, $associateId) : null;
        if ($fixed !== null) {
            return AssociateCommission::levelLabel($fixed);
        }
        return $o['locked_rate'] !== null ? rtrim(rtrim(number_format((float) $o['locked_rate'], 2), '0'), '.') . '%' : null;
    }

    /** @return list<array<string,mixed>> the associate's payouts (commission lines), newest first */
    public static function payouts(int $associateId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT p.*, o.order_reference, c.company_legal_name, o.associate_level_kind, o.associate_level_value FROM incentive_payouts p JOIN orders o ON o.id = p.order_id JOIN clients c ON c.id = o.client_id
              WHERE p.payee_kind = 'associate' AND p.associate_id = :a ORDER BY p.incentive_month DESC, p.id DESC"
        );
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }

    /**
     * D-263: the first month an associate sees in the portal, for a window of $months months that
     * includes the current month (12 → this month and the 11 before it). Format YYYY-MM.
     */
    public static function portalFromMonth(int $months, ?string $today = null): string
    {
        $t = strtotime(($today ?? date('Y-m-d')) . ' 00:00:00');
        return date('Y-m', strtotime(date('Y-m-01', $t) . ' -' . max(0, $months - 1) . ' months'));
    }

    /**
     * D-263: the payouts an associate sees in the portal — commission earned (incentive month) in the
     * last N months, plus anything still waiting to be paid or on hold whatever its month (money still owed).
     * Staff screens use payouts(), which is unlimited.
     *
     * @return list<array<string,mixed>>
     */
    public static function portalPayouts(int $associateId, int $months, ?string $today = null): array
    {
        $from = self::portalFromMonth($months, $today);
        return array_values(array_filter(self::payouts($associateId),
            static fn (array $p): bool => (string) $p['incentive_month'] >= $from || in_array((string) $p['status'], ['due', 'held'], true)));
    }

    /**
     * @return array{earned: float, waiting: float, paid: float, held: float, months: int} INR commission totals for
     * the portal: earned (incentive month) and paid (paid on) within the last N months; waiting and on hold = all unpaid.
     * Commission only — never an order count or order value (owner rule, 6 Nov 2026).
     */
    public static function totals(int $associateId, ?int $months = null, ?string $today = null): array
    {
        $months ??= \App\Services\AssociateCommission::portalMonths();
        $from = self::portalFromMonth($months, $today);
        $t = ['earned' => 0.0, 'waiting' => 0.0, 'paid' => 0.0, 'held' => 0.0];
        // D-264: the associate sees the order currency (USD) as the main figure — per currency.
        $fc = ['earned' => [], 'waiting' => [], 'paid' => [], 'held' => []];
        $add = static function (array &$m, string $cur, float $v): void {
            $m[$cur] = round(($m[$cur] ?? 0.0) + $v, 2);
        };
        foreach (self::payouts($associateId) as $p) {
            $amount = (float) $p['amount_inr'];
            $cur = (string) ($p['currency_code'] ?: 'INR');
            $amountFc = $p['amount_fc'] !== null ? (float) $p['amount_fc'] : $amount;
            if ((string) $p['incentive_month'] >= $from) {
                $t['earned'] += $amount;
                $add($fc['earned'], $cur, $amountFc);
            }
            if ($p['status'] === 'due') {
                $t['waiting'] += $amount;
                $add($fc['waiting'], $cur, $amountFc);
            } elseif ($p['status'] === 'held') {
                $t['held'] += $amount;
                $add($fc['held'], $cur, $amountFc);
            } elseif ($p['status'] === 'paid' && substr((string) $p['paid_on'], 0, 7) >= $from) {
                $t['paid'] += (float) $p['paid_inr'];
                $add($fc['paid'], $cur, $amountFc);
            }
        }
        return array_map(static fn (float $v): float => round($v, 2), $t) + ['months' => $months, 'fc' => $fc];
    }

    /**
     * D-484 (owner 4 Dec 2026: "can we show INR and USD in bracket"; "A, go ahead"): on his screens the rupee amount
     * (what he is paid, D-469) comes first, the order currency in brackets — "₹1,00,800.00 (USD 1,200.00)"; nothing yet:
     * "₹0.00 (USD 0.00)". Changes D-264 (A) for the screens; the printable statement and the CSV are unchanged.
     * @return array{inr: string, fc: string} the two parts, already formatted (the view styles the bracket smaller)
     */
    public static function inrFcParts(float $inr, array $byCurrency): array
    {
        return ['inr' => '₹' . \App\Helpers\MoneyFormat::indian($inr), 'fc' => '(' . self::fcText($byCurrency) . ')'];
    }

    /** D-264: "USD 1,250.00" (several currencies joined with " + "; "USD 0.00" when there is nothing). */
    public static function fcText(array $byCurrency, string $default = 'USD'): string
    {
        $parts = [];
        foreach ($byCurrency as $cur => $v) {
            if (abs((float) $v) >= 0.005) {
                $parts[] = $cur . ' ' . number_format((float) $v, 2);
            }
        }
        return $parts === [] ? $default . ' 0.00' : implode(' + ', $parts);
    }
}
