<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\MoneyFormat;
use App\Repositories\IncentiveRepository;

/**
 * D-482 (owner 4 Dec 2026: "should we explain with example... how it gets set/fixed and what we send and what he may get";
 * "yes go ahead with example in fold"): one made-up order from Proforma Invoice to payment, on My profile → How commission
 * works, under "How it works" in a fold. His own % when he may see it (Option 2 rate card); his India / abroad wording;
 * the payment date follows the real payment settings. The rules are those of D-450, D-469, D-470 and Agreement 7.3 / 7.4.
 * Node twin: services/associateCommissionExample.js.
 */
final class AssociateCommissionExample
{
    public const FOB_USD = 40000.0;
    public const FX = 84.0;

    /** @return array{lines: list<string>, note: string} lines carry **bold** markers */
    public static function build(array $me, ?array $settings = null): array
    {
        $settings ??= AssociateCommission::settings();
        $own = AssociateRateCard::isRateCard($me) && AssociateAccess::allows($me, 'commission_pct');
        $ladder = !AssociateRateCard::isRateCard($me);
        $p = $own ? AssociateRateCard::currentPeriod($me) : null;
        $first = $p !== null ? (float) $p['first_pct'] : 3.0;
        $repeat = $p !== null ? (float) $p['repeat_pct'] : 2.0;
        $months = $p !== null ? (int) $p['earning_months'] : 36;
        $own = $own && $p !== null;
        $pct = static fn (float $v): string => rtrim(rtrim(number_format($v, 2), '0'), '.') . '%';
        $usd = static fn (float $v): string => 'USD ' . number_format($v, 2);
        $inr = static fn (float $v): string => '₹' . MoneyFormat::indian($v);
        $fc = round(self::FOB_USD * $first / 100, 2);
        $rupees = round($fc * self::FX, 2);
        $paid = new \DateTimeImmutable('2027-03-15');
        $pay = self::payDate($paid, $settings);
        $d = static fn (\DateTimeImmutable $x): string => $x->format('j M');

        $lines = [];
        $lines[] = $ladder
            ? "**10 Jan:** we send the buyer the Proforma Invoice. Your % for this order is fixed then — the % of the level you have reached; say **{$pct($first)}**."
            : "**10 Jan:** we send your new client the Proforma Invoice. It is their first order, so your % is fixed at **{$pct($first)}**.";
        $lines[] = '**28 Feb:** the goods are shipped. The Commercial Invoice shows an FOB value of **' . $usd(self::FOB_USD) . '**.';
        $lines[] = "Your commission: {$pct($first)} × " . $usd(self::FOB_USD) . ' = **' . $usd($fc) . '**.';
        $lines[] = '**' . $d($paid) . ":** the buyer's last payment reaches our bank at an exchange rate of " . $inr(self::FX) . ' per USD. Your commission is fixed at **' . $inr($rupees) . '** — this will not change.';
        if (($me['based_in'] ?? 'india') === 'india') {
            $tdsPct = (float) (IncentiveRepository::settings()['associate_tds_pct'] ?? 2);
            $tds = round($rupees * $tdsPct / 100, 2);
            $lines[] = '**' . $d($pay) . ':** we pay it in our ' . ($settings['run'] === 'weekly' ? 'weekly' : 'monthly') . ' payment (point 4 above): **' . $inr($rupees) . " less TDS of {$pct($tdsPct)} (" . $inr($tds) . ') = ' . $inr($rupees - $tds) . '** to your bank account, by bank transfer. TDS is deducted as the law requires. We pay all bank charges.';
        } else {
            $lines[] = '**' . $d($pay) . ':** we pay it in our ' . ($settings['run'] === 'weekly' ? 'weekly' : 'monthly') . ' payment (point 4 above): we send **' . $inr($rupees) . " by SWIFT**. Your bank turns it into your currency at its own exchange rate. All charges until the money reaches your bank are ours; your own bank's charges for receiving and converting it are yours.";
        }
        $lines[] = $ladder
            ? '**Your next orders** are worked out the same way, each with the % of your level when its Proforma Invoice is sent.'
            : "**Their next order** earns your repeat %, **{$pct($repeat)}**, worked out the same way — for {$months} months from their first order.";
        if (($me['based_in'] ?? 'india') !== 'india') {
            $lines[] = 'A payment below the minimum payout abroad is added to your next payment.';
        }
        return ['lines' => $lines, 'note' => $own ? 'Made-up figures, with your own %.' : 'Made-up figures and %.'];
    }

    /** The payment date for commission whose buyer paid in full on $paid, by the commission settings. */
    public static function payDate(\DateTimeImmutable $paid, array $settings): \DateTimeImmutable
    {
        $due = $paid->modify('+' . (int) ($settings['due_days'] ?? 0) . ' days');
        if (($settings['run'] ?? 'monthly') === 'weekly') {
            $want = (int) ($settings['day'] ?? 5); // 1 = Monday … 7 = Sunday
            $diff = ($want - (int) $due->format('N') + 7) % 7;
            return $due->modify("+{$diff} days");
        }
        $month = $due->modify('first day of this month');
        $cutoff = (int) ($settings['cutoff_day'] ?? 0);
        $dayOf = static fn (\DateTimeImmutable $m): \DateTimeImmutable => !empty($settings['last_day'])
            ? $m->modify('last day of this month') : $m->setDate((int) $m->format('Y'), (int) $m->format('n'), (int) $settings['day']);
        if ($cutoff > 0) {
            return $dayOf((int) $due->format('j') <= $cutoff ? $month : $month->modify('+1 month'));
        }
        $payThis = $dayOf($month);
        return $payThis >= $due ? $payThis : $dayOf($month->modify('+1 month'));
    }
}
