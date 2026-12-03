<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\IncentiveRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\PricingRepository;

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate.
 *
 *  - The rule starts when the associate reaches the top rate of HIS ladder (own ladder → brand ladder → company ladder;
 *    order 21 on the company ladder): the date of the counted order that starts the top step.
 *  - From then on, years of 12 months. A new client counts in a year when the client's first order (its advance cleared,
 *    i.e. its step moment reached) has its buyer PO date in that year. Clients, not orders.
 *  - Target: the associate's own number, else his brand's, else the company setting (default 4).
 *  - A year with 1 … target−1 new clients: down one step of his ladder; at the lowest step he stays.
 *    A year with no new client: straight to the lowest step; already at the lowest step: the agreement ends
 *    (no commission on orders whose PI is issued after the end date).
 *  - After a slip, reaching the target within the current year: up one step straight away (at most to the top).
 *  - The year starts again after every change of step.
 *  - A fixed % associate (no ladder) has no new-client rule.
 * Node twin: src/services/associateTopRate.js (same steps).
 */
final class AssociateTopRate
{
    public const DEFAULT_TARGET = 4;
    public const DEFAULT_REMINDER_MONTHS = 3;
    public const DEFAULT_MAX_PCT = 10.0;

    /** @var array<string, array<string,mixed>|null> per associate and day, for one request */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    /** The company number of new clients a year (Associates › Commission settings). */
    public static function companyTarget(): int
    {
        $v = (int) (IncentiveRepository::settings()['associate_new_client_target'] ?? self::DEFAULT_TARGET);
        return $v > 0 ? $v : self::DEFAULT_TARGET;
    }

    /** Months before the year ends when the associate is reminded (0 = no reminder). */
    public static function reminderMonths(): int
    {
        $v = IncentiveRepository::settings()['associate_new_client_reminder_months'] ?? null;
        return $v === null || $v === '' ? self::DEFAULT_REMINDER_MONTHS : max(0, (int) $v);
    }

    /** D-442 (a): the highest commission % any level, ladder or own ladder may pay (MD only). */
    public static function maxPct(): float
    {
        $v = IncentiveRepository::settings()['associate_max_commission_pct'] ?? null;
        return $v === null || $v === '' ? self::DEFAULT_MAX_PCT : (float) $v;
    }

    /** The associate's target: his own, else his brand's, else the company's. @return array{0:int,1:string} [target, from] */
    public static function targetFor(array $associate): array
    {
        if (isset($associate['new_client_target']) && $associate['new_client_target'] !== null && (int) $associate['new_client_target'] > 0) {
            return [(int) $associate['new_client_target'], 'associate'];
        }
        $brand = AssociateBrands::rule(isset($associate['id']) ? (int) $associate['id'] : null, 'new_client_target');
        if ($brand !== null && (int) $brand > 0) {
            return [(int) $brand, 'brand'];
        }
        return [self::companyTarget(), 'company'];
    }

    private static function addMonths(string $date, int $months): string
    {
        return date('Y-m-d', strtotime(substr($date, 0, 10) . ' +' . $months . ' months'));
    }

    /**
     * The associate's ladder as ordered steps with their level: [{from, to, level}], lowest first.
     *
     * @return list<array{from:int, to:?int, level:?array}>
     */
    public static function steps(array $associate): array
    {
        $out = [];
        foreach (AssociateCommission::ladderFor($associate) as $s) {
            $out[] = ['from' => (int) $s['from_order'], 'to' => $s['to_order'] === null || $s['to_order'] === '' ? null : (int) $s['to_order'],
                'level' => PricingRepository::findLevel((int) $s['level_id'])];
        }
        usort($out, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
        return $out;
    }

    /**
     * The dates (buyer PO date of the first order) of the associate's new clients, oldest first.
     *
     * @return list<string>
     */
    public static function newClientDates(int $associateId): array
    {
        $seen = [];
        $dates = [];
        foreach (AssociateRules::history($associateId) as $r) {
            $c = (int) $r['client_id'];
            if (isset($seen[$c])) {
                continue;
            }
            $seen[$c] = true; // the client's first order decides; it counts once its step moment is reached
            if ($r['status'] !== 'not_yet') {
                $dates[] = substr((string) $r['po_date'], 0, 10);
            }
        }
        sort($dates);
        return $dates;
    }

    /**
     * The new-clients rule as pure dates (unit-tested on both stacks). $top = index of the top step (0 = lowest step);
     * $dates = the new clients' dates (any order). Returns the step index now, the start of the current year, the end
     * date of the agreement (or null) and the events.
     *
     * @param list<string> $dates
     * @return array{band:int, year_start:string, ended_on:?string, events:list<array{date:string,band:int,text:string}>, dates:list<string>}
     */
    public static function simulate(int $top, string $reachedOn, array $dates, int $target, string $today): array
    {
        sort($dates);
        $countIn = static fn (string $from, string $to): int => count(array_filter($dates, static fn (string $d): bool => $d >= $from && $d < $to));
        $band = $top;
        $ys = $reachedOn;
        $events = [['date' => $reachedOn, 'band' => $top, 'text' => 'reached the top rate']];
        $ended = null;
        for ($guard = 0; $guard < 200; $guard++) {
            $ye = self::addMonths($ys, 12);
            if ($band < $top) {
                // After a slip: up one step as soon as the target is reached within this year.
                $inYear = array_values(array_filter($dates, static fn (string $d): bool => $d >= $ys && $d < $ye && $d <= $today));
                if (count($inYear) >= $target) {
                    $hit = $inYear[$target - 1];
                    $band++;
                    $events[] = ['date' => $hit, 'band' => $band, 'text' => $target . ' new clients — up one step'];
                    $ys = $hit;
                    continue;
                }
            }
            if ($ye > $today) {
                break;
            }
            $n = $countIn($ys, $ye);
            if ($n >= $target) {
                $events[] = ['date' => $ye, 'band' => $band, 'text' => $n . ' new clients — rate kept'];
            } elseif ($n >= 1) {
                if ($band > 0) {
                    $band--;
                    $events[] = ['date' => $ye, 'band' => $band, 'text' => $n . ' new client' . ($n === 1 ? '' : 's') . ' — down one step'];
                } else {
                    $events[] = ['date' => $ye, 'band' => $band, 'text' => $n . ' new client' . ($n === 1 ? '' : 's') . ' — stays at the lowest step'];
                }
            } elseif ($band > 0) {
                $band = 0;
                $events[] = ['date' => $ye, 'band' => $band, 'text' => 'no new client — to the lowest step'];
            } else {
                $ended = $ye;
                $events[] = ['date' => $ye, 'band' => $band, 'text' => 'no new client at the lowest step — the agreement ends'];
                break;
            }
            $ys = $ye;
        }
        return ['band' => $band, 'year_start' => $ys, 'ended_on' => $ended, 'events' => $events, 'dates' => $dates];
    }

    /**
     * Where the associate stands, or null for a fixed-% associate / an empty ladder.
     *
     * @return array<string,mixed>|null
     */
    public static function status(array $associate, ?string $today = null): ?array
    {
        $today = substr($today ?? date('Y-m-d'), 0, 10);
        $id = (int) ($associate['id'] ?? 0);
        $key = $id . '|' . $today . '|' . ($associate['commission_mode'] ?? '') . '|' . ($associate['new_client_target'] ?? '');
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        if ($id === 0 || !in_array($associate['commission_mode'] ?? 'ladder', ['ladder', 'own_ladder'], true)) { // D-450: not fixed % or Option 2
            return self::$cache[$key] = null;
        }
        $steps = self::steps($associate);
        if ($steps === []) {
            return self::$cache[$key] = null;
        }
        $top = count($steps) - 1;
        $topFrom = $steps[$top]['from'];
        [$target, $targetFrom] = self::targetFor($associate);
        $reachedOn = null;
        foreach (AssociateRules::history($id) as $r) {
            if ($r['status'] === 'counted' && (int) $r['step'] === $topFrom) {
                $reachedOn = substr((string) $r['po_date'], 0, 10);
                break;
            }
        }
        $base = ['steps' => $steps, 'top_index' => $top, 'top_from' => $topFrom, 'target' => $target, 'target_from' => $targetFrom,
            'reached_on' => $reachedOn, 'band_index' => $top, 'year_start' => null, 'year_end' => null, 'count' => 0,
            'ended_on' => null, 'events' => [], 'today' => $today];
        if ($reachedOn === null || $reachedOn > $today) {
            return self::$cache[$key] = $base + ['reached' => false];
        }
        $sim = self::simulate($top, $reachedOn, self::newClientDates($id), $target, $today);
        $band = $sim['band'];
        $ys = $sim['year_start'];
        $ended = $sim['ended_on'];
        $events = $sim['events'];
        $countIn = static fn (string $from, string $to): int => count(array_filter($sim['dates'], static fn (string $d): bool => $d >= $from && $d < $to));
        $ye = self::addMonths($ys, 12);
        return self::$cache[$key] = array_merge($base, [
            'reached' => true, 'band_index' => $band, 'year_start' => $ys, 'year_end' => $ye,
            'count' => $ended === null ? $countIn($ys, $ye) : 0, 'ended_on' => $ended, 'events' => $events,
        ]);
    }

    /** The level an order of this associate earns now, given the ladder level his order count reaches (null = ended). */
    public static function applyTo(array $associate, ?array $ladderLevel, ?string $today = null): ?array
    {
        $st = self::status($associate, $today);
        if ($st === null || !$st['reached'] || $ladderLevel === null) {
            return $ladderLevel;
        }
        if ($st['ended_on'] !== null) {
            return null; // the agreement ended: no commission on new orders
        }
        // Only an order at the top step is lowered; the step it is lowered to is the associate's current step.
        $topLevel = $st['steps'][$st['top_index']]['level'];
        if ($topLevel === null || (int) ($ladderLevel['id'] ?? 0) !== (int) ($topLevel['id'] ?? -1) || $st['band_index'] === $st['top_index']) {
            return $ladderLevel;
        }
        return $st['steps'][$st['band_index']]['level'];
    }

    /** "10%" for a level. */
    public static function rate(?array $level): string
    {
        return $level === null ? '—' : AssociateCommission::rateLabel($level);
    }

    /**
     * Daily job: records each associate's step, tells the MD (and the associate) of a change and reminds an associate
     * whose year ends within the reminder months while short of the target. Returns the number of notices.
     */
    public static function runDaily(?string $today = null): int
    {
        $today = substr($today ?? date('Y-m-d'), 0, 10);
        $pdo = Database::connection();
        $rows = $pdo->query("SELECT * FROM associates WHERE status = 'active' AND commission_mode IN ('ladder','own_ladder')")->fetchAll();
        $sent = 0;
        foreach ($rows as $a) {
            $st = self::status($a, $today);
            if ($st === null || !$st['reached']) {
                continue;
            }
            $state = $st['ended_on'] !== null ? 'ended' : ($st['band_index'] < $st['top_index'] ? 'slipped' : 'top');
            $level = $st['steps'][$st['band_index']]['level'];
            $pct = $level !== null && ($level['kind'] ?? 'pct') === 'pct' ? number_format((float) $level['value'], 2, '.', '') : null;
            if ((string) ($a['top_rate_state'] ?? '') !== $state || (string) ($a['top_rate_band_pct'] ?? '') !== (string) $pct) {
                $pdo->prepare('UPDATE associates SET top_rate_state = :s, top_rate_band_pct = :p, top_rate_checked_on = :d WHERE id = :id')
                    ->execute(['s' => $state, 'p' => $pct, 'd' => $today, 'id' => (int) $a['id']]);
                if (!empty($a['top_rate_state'])) { // not the first record
                    $text = $state === 'ended'
                        ? 'Associate ' . $a['name'] . ': no new client in a year at the lowest step — the agreement ends on ' . $st['ended_on'] . ' (D-442).'
                        : 'Associate ' . $a['name'] . ': commission rate now ' . self::rate($level) . ' (' . end($st['events'])['text'] . ', D-442).';
                    foreach (PermissionRepository::usersWithPermission(AssociateRules::MANAGE_PERMISSION) as $uid) {
                        NotificationRepository::create((int) $uid, null, 'associate_rate_changed', null, $text);
                    }
                    AssociateService::notify($a, 'rate_changed', $state === 'ended'
                        ? 'No new client in a year at the lowest step: your agreement ends on ' . $st['ended_on'] . '. Orders whose proforma invoice is issued after that day earn no commission.'
                        : 'Your commission rate is now ' . self::rate($level) . ' (' . end($st['events'])['text'] . ').');
                    $sent++;
                }
            }
            $remindFrom = self::addMonths((string) $st['year_end'], -self::reminderMonths());
            if ($state !== 'ended' && self::reminderMonths() > 0 && $today >= $remindFrom && $st['count'] < $st['target']
                && (string) ($a['top_rate_reminded_for'] ?? '') !== (string) $st['year_end']) {
                $pdo->prepare('UPDATE associates SET top_rate_reminded_for = :y WHERE id = :id')->execute(['y' => $st['year_end'], 'id' => (int) $a['id']]);
                AssociateService::notify($a, 'new_client_reminder', 'New clients this year: ' . $st['count'] . ' of ' . $st['target'] . ' — by ' . $st['year_end']
                    . '. With fewer, your rate goes down one step; bring ' . ($st['target'] - $st['count']) . ' more to keep it.');
                $sent++;
            }
        }
        return $sent;
    }
}
