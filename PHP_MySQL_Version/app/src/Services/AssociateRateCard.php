<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\AssociateRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Repositories\IncentiveRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PermissionRepository;

/**
 * Owner decisions D-450 and D-454 (3 Dec 2026): associate commission Option 2, the "per-client rate card".
 *  - A client's first order earns the first-order %, his later orders the repeat %, for the earning period counted from
 *    his first order (PI date). After it, his orders earn nothing.
 *  - Each agreement period of the associate has its own rate card; a client is given (copied) the rate card of the
 *    period in which he was registered and keeps it for his whole earning period. Only the MD / ED / "Manage associate
 *    rules" may change a client's rates or remove the client, with a reason (Audit Log, the associate is told).
 *  - Values at three levels: the associate's own (his periods), else his brand's, else the company's.
 *  - Agreement periods renew automatically on the same rates (D-454); a month before the end and on the renewal day the
 *    associate and the MD / ED are told.
 *  - Agreement ended for cause (associates.ended_for_cause_on): nothing earns from that day.
 * Highest % (rc_max_pct) and the minimum order are company policy: never shown to the associate (D-452).
 * Node twin: src/services/associateRateCard.js (same rules, same texts).
 */
final class AssociateRateCard
{
    public const MODE = 'rate_card';

    /** The two options (D-450); Option 2 is the default for new associates. */
    public const MODES = ['rate_card' => 'Option 2 — per-client rate card', 'ladder' => 'Option 1 — ladder'];

    /** Company defaults if the settings rows are missing. */
    public const DEFAULTS = ['rc_first_pct' => '3.00', 'rc_repeat_pct' => '2.00', 'rc_earning_months' => '36', 'rc_agreement_months' => '12',
        'rc_max_pct' => '5.00', 'rc_min_order_inr' => '0', 'associate_default_mode' => 'rate_card'];

    /** [key => [label, min, max, kind]] — the same limits on the company, brand and associate forms. */
    public const FIELDS = [
        'rc_first_pct' => ["Commission on a client's first order (%)", 0, null, 'pct'],
        'rc_repeat_pct' => ["Commission on a client's repeat orders (%)", 0, null, 'pct'],
        'rc_earning_months' => ['How long a client earns commission (months)', 1, 120, 'int'],
        'rc_agreement_months' => ['Length of one agreement (months)', 1, 60, 'int'],
    ];

    public static function isRateCard(?array $associate): bool
    {
        return $associate !== null && ($associate['commission_mode'] ?? '') === self::MODE;
    }

    private static function company(): array
    {
        return IncentiveRepository::settings() + self::DEFAULTS;
    }

    /** The highest % a rate card may have (company setting, MD only). */
    public static function maxPct(): float
    {
        $v = (float) self::company()['rc_max_pct'];
        return $v > 0 ? $v : 5.0;
    }

    /** The option new associates get: the brand's, else the company's. */
    public static function defaultMode(?int $brandId = null): string
    {
        if ($brandId !== null && $brandId > 0) {
            $own = AssociateBrands::settings($brandId)['default_mode'] ?? null;
            if (isset(self::MODES[(string) $own])) {
                return (string) $own;
            }
        }
        $c = (string) self::company()['associate_default_mode'];
        return isset(self::MODES[$c]) ? $c : 'rate_card';
    }

    /** One value for an associate: brand's own, else company's (his periods carry his own values). */
    public static function value(?array $associate, string $key): string
    {
        $brand = $associate !== null ? AssociateBrands::forAssociate($associate) : null;
        if ($brand !== null) {
            $own = AssociateBrands::settings((int) $brand['id'])[$key] ?? null;
            if ($own !== null && $own !== '') {
                return (string) $own;
            }
        }
        return (string) self::company()[$key];
    }

    /** Option 2 minimum order value in ₹ (0 = none; D-450 point 7): brand's, else company's. Internal (D-452). */
    public static function minOrderInr(?array $associate): float
    {
        return max(0.0, (float) self::value($associate, 'rc_min_order_inr'));
    }

    /** The rate card a new period starts with when nobody set one: brand / company values. */
    public static function defaultCard(?array $associate): array
    {
        return ['first_pct' => (float) self::value($associate, 'rc_first_pct'), 'repeat_pct' => (float) self::value($associate, 'rc_repeat_pct'),
            'earning_months' => (int) self::value($associate, 'rc_earning_months'), 'agreement_months' => (int) self::value($associate, 'rc_agreement_months')];
    }

    /**
     * D-493 (owner 4 Dec 2026, mockup 2): the Option 2 rows of a product's Associates table — the company rate card
     * (first order, repeat orders within the earning months) at the same lowest and quote price as the ladder (D-440),
     * and what we keep / pay from our margin against the % included in the client's price. [] without a ladder row
     * or without a fixed included %.
     *
     * @param list<array<string,mixed>> $levels the ladder rows (floor, quote)
     * @return list<array{label: string, pct: float, floor: float, quote: float, keep: float, paid: float}>
     */
    public static function productRows(array $levels, ?float $includedPct): array
    {
        if ($levels === [] || $includedPct === null) {
            return [];
        }
        $card = self::defaultCard(null);
        $out = [];
        foreach ([['first order of a client', $card['first_pct']], ['repeat orders (within ' . $card['earning_months'] . ' months)', $card['repeat_pct']]] as [$label, $pct]) {
            $out[] = ['label' => $label, 'pct' => (float) $pct, 'floor' => (float) $levels[0]['floor'], 'quote' => (float) $levels[0]['quote'],
                'keep' => max(0.0, round($includedPct - (float) $pct, 2)), 'paid' => max(0.0, round((float) $pct - $includedPct, 2))];
        }
        return $out;
    }

    /**
     * D-494 (owner 4 Dec 2026, mockups 2026-12-04-d494-commission-options-page): every level of Option 2 in one place for
     * the "Option 2 — rate cards" tab — the company card, each brand's card (own value or the company's), and the
     * associates on Option 2 with their current and next agreement and how many clients earn at each rate.
     * Internal only (D-452). Same rows as associateRateCard.overview() on Node.
     *
     * @return array{company: array<string,mixed>, brands: list<array<string,mixed>>, associates: list<array<string,mixed>>}
     */
    public static function overview(?string $today = null): array
    {
        $today = substr($today ?? date('Y-m-d'), 0, 10);
        $co = self::company();
        $keys = ['rc_first_pct' => 'first', 'rc_repeat_pct' => 'repeat', 'rc_earning_months' => 'earning', 'rc_agreement_months' => 'agreement'];
        $company = ['first' => (float) $co['rc_first_pct'], 'repeat' => (float) $co['rc_repeat_pct'], 'earning' => (int) $co['rc_earning_months'],
            'agreement' => (int) $co['rc_agreement_months'], 'min_order_inr' => (float) $co['rc_min_order_inr'], 'default_mode' => (string) $co['associate_default_mode']];
        $brands = [];
        foreach (\App\Repositories\AssociateBrandRepository::allUnscoped() as $b) {
            $s = AssociateBrands::settings((int) $b['id']);
            $row = ['id' => (int) $b['id'], 'name' => (string) $b['name']];
            foreach ($keys as $k => $short) {
                $own = ($s[$k] ?? null) !== null && (string) $s[$k] !== '';
                $row[$short] = $own ? (str_ends_with($k, '_pct') ? (float) $s[$k] : (int) $s[$k]) : $company[$short];
                $row[$short . '_own'] = $own;
            }
            $brands[] = $row;
        }
        $associates = [];
        foreach (AssociateRepository::all() as $a) {
            if (!self::isRateCard($a)) {
                continue;
            }
            $clients = self::clientsOf($a); // also brings the agreement periods up to date (as the associate's page does)
            $current = null;
            $next = null;
            foreach (self::periods((int) $a['id']) as $p) {
                if ((string) $p['starts_on'] <= $today && $today <= (string) $p['ends_on']) {
                    $current = $p;
                } elseif ((string) $p['starts_on'] > $today && $next === null) {
                    $next = $p;
                }
            }
            $groups = [];
            foreach ($clients as $c) {
                $label = self::pct((float) $c['first_pct']) . ' / ' . self::pct((float) $c['repeat_pct']);
                $groups[$label] = ($groups[$label] ?? 0) + 1;
            }
            $brand = AssociateBrands::forAssociate($a);
            $card = static fn (?array $p): ?array => $p === null ? null : ['first' => (float) $p['first_pct'], 'repeat' => (float) $p['repeat_pct'],
                'starts_on' => (string) $p['starts_on'], 'ends_on' => (string) $p['ends_on'], 'auto' => (string) ($p['source'] ?? '') === 'auto',
                'rates' => self::pct((float) $p['first_pct']) . ' / ' . self::pct((float) $p['repeat_pct']),
                'period' => \App\Helpers\Dates::short(substr((string) $p['starts_on'], 0, 10)) . ' – ' . \App\Helpers\Dates::short(substr((string) $p['ends_on'], 0, 10))];
            $associates[] = ['id' => (int) $a['id'], 'name' => (string) $a['name'], 'brand' => (string) ($brand['name'] ?? ''), 'status' => (string) ($a['status'] ?? ''),
                'current' => $card($current), 'next' => $card($next), 'clients' => $groups];
        }
        return ['company' => $company, 'brands' => $brands, 'associates' => $associates];
    }

    /** Checks a rate card typed on a form; returns the error or null. */
    public static function validateCard(string $first, string $repeat, string $earning, string $agreement): ?string
    {
        $max = self::maxPct();
        foreach ([[$first, self::FIELDS['rc_first_pct'][0]], [$repeat, self::FIELDS['rc_repeat_pct'][0]]] as [$v, $label]) {
            if (!preg_match('/^\d+(\.\d{1,2})?$/', trim($v)) || (float) $v > $max + 1e-9) {
                return $label . ': enter 0 to ' . self::pct($max) . ' with at most 2 decimals.';
            }
        }
        if (filter_var(trim($earning), FILTER_VALIDATE_INT) === false || (int) $earning < 1 || (int) $earning > 120) {
            return self::FIELDS['rc_earning_months'][0] . ': enter 1 to 120 months.';
        }
        if (filter_var(trim($agreement), FILTER_VALIDATE_INT) === false || (int) $agreement < 1 || (int) $agreement > 60) {
            return self::FIELDS['rc_agreement_months'][0] . ': enter 1 to 60 months.';
        }
        return null;
    }

    public static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . '%';
    }

    /** $date plus (or minus) whole months, kept inside the month: 31 Jan + 1 month = 28/29 Feb (never 3 Mar). */
    public static function addMonths(string $date, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', substr($date, 0, 10)));
        $total = $y * 12 + ($m - 1) + $months;
        $ny = intdiv($total, 12);
        $nm = $total % 12 + 1;
        $last = (int) date('t', mktime(0, 0, 0, $nm, 1, $ny));
        return sprintf('%04d-%02d-%02d', $ny, $nm, min($d, $last));
    }

    /** The day before $date. */
    private static function dayBefore(string $date): string
    {
        return date('Y-m-d', strtotime($date . ' -1 day'));
    }

    // ------------------------------------------------------------------ agreement periods

    /** @return list<array<string,mixed>> the associate's periods, oldest first */
    public static function periods(int $associateId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM associate_agreement_periods WHERE associate_id = :a ORDER BY period_no');
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }

    /** When the associate's first period starts: the agreement date, else the day he was added. */
    public static function firstStart(array $associate): string
    {
        $d = (string) ($associate['agreement_signed_on'] ?? '');
        if ($d === '') {
            $d = substr((string) ($associate['created_at'] ?? date('Y-m-d')), 0, 10);
        }
        return $d;
    }

    /**
     * Makes sure the associate has periods up to $today: the first one (brand / company card) and, after each end date
     * with no next period set, the same card again (D-454 automatic renewal). Returns the periods.
     */
    public static function ensurePeriods(array $associate, ?string $today = null): array
    {
        $today = substr($today ?? date('Y-m-d'), 0, 10);
        $id = (int) $associate['id'];
        $periods = self::periods($id);
        $pdo = Database::connection();
        if ($periods === []) {
            $c = self::defaultCard($associate);
            $start = self::firstStart($associate);
            $pdo->prepare('INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason)
                           VALUES (:a, 1, :s, :e, :f, :r, :m, :src, :why)')
                ->execute(['a' => $id, 's' => $start, 'e' => self::dayBefore(self::addMonths($start, $c['agreement_months'])), 'f' => $c['first_pct'],
                    'r' => $c['repeat_pct'], 'm' => $c['earning_months'], 'src' => 'set', 'why' => 'First agreement — default rates']);
            $periods = self::periods($id);
        }
        $guard = 0;
        while ((string) end($periods)['ends_on'] < $today && $guard++ < 200) {
            $last = end($periods);
            $start = date('Y-m-d', strtotime((string) $last['ends_on'] . ' +1 day'));
            $len = self::monthsBetween((string) $last['starts_on'], (string) $last['ends_on']);
            $pdo->prepare('INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason)
                           VALUES (:a, :n, :s, :e, :f, :r, :m, :src, :why)')
                ->execute(['a' => $id, 'n' => (int) $last['period_no'] + 1, 's' => $start, 'e' => self::dayBefore(self::addMonths($start, $len)),
                    'f' => $last['first_pct'], 'r' => $last['repeat_pct'], 'm' => $last['earning_months'], 'src' => 'auto',
                    'why' => 'Renewed automatically on the same rates (D-454)']);
            $periods = self::periods($id);
        }
        return $periods;
    }

    /** Whole months from $start to the day after $end (12 for 1 Jan – 31 Dec). */
    public static function monthsBetween(string $start, string $end): int
    {
        $s = new \DateTimeImmutable($start);
        $e = (new \DateTimeImmutable($end))->modify('+1 day');
        $d = $s->diff($e);
        return max(1, $d->y * 12 + $d->m + ($d->d > 15 ? 1 : 0));
    }

    /** The period in force on $date (before the first one: the first one). */
    public static function periodOn(array $associate, string $date): ?array
    {
        $periods = self::ensurePeriods($associate, max($date, date('Y-m-d')));
        $found = $periods[0] ?? null;
        foreach ($periods as $p) {
            if ((string) $p['starts_on'] <= $date) {
                $found = $p;
            }
        }
        return $found;
    }

    public static function currentPeriod(array $associate, ?string $today = null): ?array
    {
        return self::periodOn($associate, substr($today ?? date('Y-m-d'), 0, 10));
    }

    /**
     * Sets the next agreement (renewal) or changes the current one: a new period starting on $startsOn with this card.
     * A period that already started cannot be moved; clients already registered keep their rates either way.
     */
    public static function setNextPeriod(array $associate, string $startsOn, int $months, float $first, float $repeat, int $earning, string $reason, int $userId): ?string
    {
        $err = self::validateCard((string) $first, (string) $repeat, (string) $earning, (string) $months);
        if ($err !== null) {
            return $err;
        }
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 300) {
            return 'Give the reason (10 to 300 characters) — it is kept in the Audit Log.';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOn)) {
            return 'Enter the date the next agreement starts.';
        }
        $periods = self::ensurePeriods($associate);
        $last = end($periods);
        if ($startsOn < (string) $last['starts_on']) {
            return 'The next agreement cannot start before the current one (' . (string) $last['starts_on'] . ').';
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if ($startsOn === (string) $last['starts_on']) {
                // Changing the current agreement's card: only clients registered from now on take it.
                $pdo->prepare('UPDATE associate_agreement_periods SET first_pct = :f, repeat_pct = :r, earning_months = :m, ends_on = :e, source = :src, reason = :why, set_by = :u WHERE id = :id')
                    ->execute(['f' => $first, 'r' => $repeat, 'm' => $earning, 'e' => self::dayBefore(self::addMonths($startsOn, $months)), 'src' => 'set', 'why' => $reason, 'u' => $userId, 'id' => $last['id']]);
                $no = (int) $last['period_no'];
            } else {
                $pdo->prepare('UPDATE associate_agreement_periods SET ends_on = :e WHERE id = :id')->execute(['e' => self::dayBefore($startsOn), 'id' => $last['id']]);
                $no = (int) $last['period_no'] + 1;
                $pdo->prepare('INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason, set_by)
                               VALUES (:a, :n, :s, :e, :f, :r, :m, :src, :why, :u)')
                    ->execute(['a' => (int) $associate['id'], 'n' => $no, 's' => $startsOn, 'e' => self::dayBefore(self::addMonths($startsOn, $months)), 'f' => $first,
                        'r' => $repeat, 'm' => $earning, 'src' => 'set', 'why' => $reason, 'u' => $userId]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        AuditLogRepository::log($userId, 'ASSOCIATE_RATE_CARD_SET', 'associates', (int) $associate['id'], 'agreement_' . $no,
            self::cardText((float) $last['first_pct'], (float) $last['repeat_pct'], (int) $last['earning_months']),
            'from ' . $startsOn . ': ' . self::cardText($first, $repeat, $earning) . ', ' . $months . ' months', $reason);
        return null;
    }

    public static function cardText(float $first, float $repeat, int $months): string
    {
        return self::pct($first) . ' first order, ' . self::pct($repeat) . ' repeat orders, ' . $months . ' months';
    }

    // ------------------------------------------------------------------ clients

    /** The client's rate row (copied when he was registered with the associate), created if missing. */
    public static function clientRates(int $clientId, ?array $associate = null): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM associate_client_rates WHERE client_id = :c');
        $stmt->execute(['c' => $clientId]);
        $row = $stmt->fetch() ?: null;
        $client = ClientRepository::find($clientId);
        if ($client === null || empty($client['associate_id'])) {
            return $row;
        }
        if ($row !== null && (int) $row['associate_id'] === (int) $client['associate_id']) {
            return $row;
        }
        $associate ??= AssociateRepository::find((int) $client['associate_id']);
        if ($associate === null || !self::isRateCard($associate)) {
            return $row;
        }
        return self::stampClient($clientId, $associate, (string) ($client['associate_registered_on'] ?? '') ?: date('Y-m-d'));
    }

    /** Copies the rate card in force on the registration day onto the client (or onto a client moved to this associate). */
    public static function stampClient(int $clientId, array $associate, string $registeredOn): ?array
    {
        if (!self::isRateCard($associate)) {
            return null;
        }
        $p = self::periodOn($associate, substr($registeredOn, 0, 10));
        if ($p === null) {
            return null;
        }
        Database::connection()->prepare(
            'INSERT INTO associate_client_rates (client_id, associate_id, period_id, first_pct, repeat_pct, earning_months, status)
             VALUES (:c, :a, :p, :f, :r, :m, \'active\')
             ON DUPLICATE KEY UPDATE associate_id = VALUES(associate_id), period_id = VALUES(period_id), first_pct = VALUES(first_pct), repeat_pct = VALUES(repeat_pct),
                    earning_months = VALUES(earning_months), first_order_id = NULL, first_order_on = NULL, earns_until = NULL, status = \'active\', reason = NULL,
                    changed_by = NULL, changed_at = NULL'
        )->execute(['c' => $clientId, 'a' => (int) $associate['id'], 'p' => (int) $p['id'], 'f' => $p['first_pct'], 'r' => $p['repeat_pct'], 'm' => $p['earning_months']]);
        $stmt = Database::connection()->prepare('SELECT * FROM associate_client_rates WHERE client_id = :c');
        $stmt->execute(['c' => $clientId]);
        return $stmt->fetch() ?: null;
    }

    /** Whether an order is cancelled or lost (it no longer counts as the client's first order, Clause 6.5). */
    private static function gone(?array $order): bool
    {
        return $order === null || in_array((string) ($order['status'] ?? ''), ['cancelled', 'lost'], true);
    }

    /** The client's first order that still stands (fixed at PI under the rate card), or null. */
    public static function firstOrder(array $rates): ?array
    {
        if (!empty($rates['first_order_id'])) {
            $o = OrderRepository::find((int) $rates['first_order_id']);
            if (!self::gone($o)) {
                return $o;
            }
        }
        return null;
    }

    /**
     * The rate for an order of a rate-card associate: ['pct' => float, 'kind' => 'first'|'repeat', 'earns_until' => ?string]
     * or ['pct' => null, 'why' => text] when it earns nothing. $onDate = the order's PI date (today when not issued yet).
     */
    public static function rateForOrder(array $associate, array $order, ?string $onDate = null): array
    {
        $onDate = substr($onDate ?? date('Y-m-d'), 0, 10);
        if (!empty($associate['ended_for_cause_on']) && $onDate >= (string) $associate['ended_for_cause_on']) {
            return ['pct' => null, 'why' => 'agreement ended for cause'];
        }
        $rates = !empty($order['client_id']) ? self::clientRates((int) $order['client_id'], $associate) : null;
        if ($rates === null || (int) $rates['associate_id'] !== (int) $associate['id']) {
            return ['pct' => null, 'why' => 'not their client'];
        }
        if ((string) $rates['status'] === 'removed') {
            return ['pct' => null, 'why' => 'client removed'];
        }
        $first = self::firstOrder($rates);
        if ($first === null || (isset($order['id']) && (int) $first['id'] === (int) $order['id'])) {
            return ['pct' => (float) $rates['first_pct'], 'kind' => 'first', 'earns_until' => $first !== null ? $rates['earns_until'] : null];
        }
        $until = (string) ($rates['earns_until'] ?? '');
        if ($until !== '' && $onDate > $until) {
            return ['pct' => null, 'why' => 'earning period ended on ' . $until];
        }
        return ['pct' => (float) $rates['repeat_pct'], 'kind' => 'repeat', 'earns_until' => $until !== '' ? $until : null];
    }

    /** The level shape AssociateCommission works with: % kind, a plain name (the associate sees only the %). */
    public static function level(float $pct, string $kind): array
    {
        return ['id' => null, 'name' => $kind === 'first' ? "Client's first order" : 'Repeat order', 'kind' => 'pct', 'value' => $pct];
    }

    /** For an order (or, with no order, a new client's first order today). */
    public static function levelFor(array $associate, ?int $orderId): ?array
    {
        if ($orderId === null) {
            $p = self::currentPeriod($associate);
            return $p !== null ? self::level((float) $p['first_pct'], 'first') : null;
        }
        $order = OrderRepository::find($orderId);
        if ($order === null) {
            return null;
        }
        $on = !empty($order['associate_level_fixed_at']) ? substr((string) $order['associate_level_fixed_at'], 0, 10) : date('Y-m-d');
        $r = self::rateForOrder($associate, $order, $on);
        return $r['pct'] !== null ? self::level((float) $r['pct'], (string) $r['kind']) : null;
    }

    /** At PI: the order is the client's first → his earning period starts (PI date + earning months). */
    public static function recordAtPi(array $associate, array $order, string $piDate): void
    {
        $rates = !empty($order['client_id']) ? self::clientRates((int) $order['client_id'], $associate) : null;
        if ($rates === null || self::firstOrder($rates) !== null) {
            return;
        }
        $until = self::dayBefore(self::addMonths($piDate, (int) $rates['earning_months']));
        Database::connection()->prepare('UPDATE associate_client_rates SET first_order_id = :o, first_order_on = :d, earns_until = :u WHERE client_id = :c')
            ->execute(['o' => (int) $order['id'], 'd' => $piDate, 'u' => $until, 'c' => (int) $order['client_id']]);
    }

    /**
     * MD / ED / "Manage associate rules": change a client's rates (and his last earning day), or remove the client from
     * the associate (fraud or similar). Reason required; Audit Log; the associate is told (D-450 point 6).
     */
    public static function changeClient(int $clientId, string $action, string $first, string $repeat, string $earnsUntil, string $reason, int $userId): ?string
    {
        $rates = self::clientRates($clientId);
        if ($rates === null) {
            return 'This client has no rates with an associate.';
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            return 'Give the reason (10 to 300 characters) — the associate is told and it is kept in the Audit Log.';
        }
        $a = AssociateRepository::find((int) $rates['associate_id']);
        $client = ClientRepository::find($clientId);
        $name = (string) ($client['company_legal_name'] ?? 'the client');
        $old = self::cardText((float) $rates['first_pct'], (float) $rates['repeat_pct'], (int) $rates['earning_months']) . ($rates['earns_until'] ? ', until ' . $rates['earns_until'] : '');
        if ($action === 'remove') {
            Database::connection()->prepare("UPDATE associate_client_rates SET status = 'removed', reason = :w, changed_by = :u, changed_at = NOW() WHERE client_id = :c")
                ->execute(['w' => $reason, 'u' => $userId, 'c' => $clientId]);
            AuditLogRepository::log($userId, 'ASSOCIATE_CLIENT_REMOVED', 'clients', $clientId, 'associate_id', (string) $rates['associate_id'], null, $reason);
            if ($a !== null) {
                AssociateService::notify($a, 'client_removed', $name . ' is no longer your client from today. Reason: ' . self::sentence($reason)
                    . ' Orders whose proforma invoice was already sent keep their commission.', $clientId);
            }
            return null;
        }
        $max = self::maxPct();
        foreach ([$first, $repeat] as $v) {
            if (!preg_match('/^\d+(\.\d{1,2})?$/', trim($v)) || (float) $v > $max + 1e-9) {
                return 'Enter each rate as 0 to ' . self::pct($max) . ' with at most 2 decimals.';
            }
        }
        $earnsUntil = trim($earnsUntil);
        if ($earnsUntil !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $earnsUntil)) {
            return 'Enter the last day this client earns as a date.';
        }
        Database::connection()->prepare('UPDATE associate_client_rates SET first_pct = :f, repeat_pct = :r, earns_until = :e, reason = :w, changed_by = :u, changed_at = NOW() WHERE client_id = :c')
            ->execute(['f' => (float) $first, 'r' => (float) $repeat, 'e' => $earnsUntil !== '' ? $earnsUntil : $rates['earns_until'], 'w' => $reason, 'u' => $userId, 'c' => $clientId]);
        $new = self::cardText((float) $first, (float) $repeat, (int) $rates['earning_months']) . (($earnsUntil ?: $rates['earns_until']) ? ', until ' . ($earnsUntil ?: $rates['earns_until']) : '');
        AuditLogRepository::log($userId, 'ASSOCIATE_CLIENT_RATES_CHANGED', 'clients', $clientId, 'associate_client_rates', $old, $new, $reason);
        if ($a !== null) {
            AssociateService::notify($a, 'client_rates_changed', 'Your rates for ' . $name . ' from today: ' . self::pct((float) $first) . ' on the first order, '
                . self::pct((float) $repeat) . ' on repeat orders' . (($earnsUntil ?: $rates['earns_until']) ? ', until ' . self::niceDate((string) ($earnsUntil ?: $rates['earns_until'])) : '') . '. Reason: ' . self::sentence($reason), $clientId);
        }
        return null;
    }

    /** A typed reason as a sentence (ends with a full stop). */
    public static function sentence(string $text): string
    {
        $t = trim($text);
        return $t !== '' && !preg_match('/[.!?]$/u', $t) ? $t . '.' : $t;
    }

    public static function niceDate(string $date): string
    {
        return $date !== '' ? date('d M Y', strtotime($date)) : '';
    }

    /** @return list<array<string,mixed>> the associate's clients with their rates (staff page / portal). */
    public static function clientsOf(array $associate): array
    {
        $stmt = Database::connection()->prepare('SELECT id FROM clients WHERE associate_id = :a ORDER BY associate_registered_on, id');
        $stmt->execute(['a' => (int) $associate['id']]);
        $out = [];
        $periods = [];
        foreach (self::ensurePeriods($associate) as $p) {
            $periods[(int) $p['id']] = (int) $p['period_no'];
        }
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $cid) {
            $r = self::clientRates((int) $cid, $associate);
            if ($r === null) {
                continue;
            }
            $c = ClientRepository::find((int) $cid);
            $first = self::firstOrder($r);
            $out[] = $r + ['client_name' => (string) ($c['company_legal_name'] ?? ''), 'registered_on' => (string) ($c['associate_registered_on'] ?? ''),
                'agreement_no' => $periods[(int) ($r['period_id'] ?? 0)] ?? null, 'has_first' => $first !== null];
        }
        return $out;
    }

    // ------------------------------------------------------------------ daily job (D-454)

    /**
     * Renews ended agreements on the same rates and sends the two notices (one month before the end; on the renewal day).
     * Returns the number of notices. Safe to run twice a day.
     */
    public static function runDaily(?string $today = null): int
    {
        $today = substr($today ?? date('Y-m-d'), 0, 10);
        $pdo = Database::connection();
        $sent = 0;
        $rows = $pdo->query("SELECT * FROM associates WHERE status = 'active' AND commission_mode = 'rate_card' AND ended_for_cause_on IS NULL")->fetchAll();
        $managers = PermissionRepository::usersWithPermission(AssociateRules::MANAGE_PERMISSION);
        foreach ($rows as $a) {
            $periods = self::ensurePeriods($a, $today);
            foreach ($periods as $p) {
                // On the renewal day (or the first run after it): tell the associate his rates for new clients.
                if ((int) $p['period_no'] > 1 && (string) $p['starts_on'] <= $today && $p['renewed_notice_at'] === null) {
                    $pdo->prepare('UPDATE associate_agreement_periods SET renewed_notice_at = NOW() WHERE id = :id')->execute(['id' => $p['id']]);
                    AssociateService::notify($a, 'agreement_renewed', 'Your agreement has been renewed until ' . self::niceDate((string) $p['ends_on']) . '. For clients you register from '
                        . self::niceDate((string) $p['starts_on']) . ': ' . self::pct((float) $p['first_pct']) . ' on the first order, ' . self::pct((float) $p['repeat_pct'])
                        . ' on repeat orders, for ' . (int) $p['earning_months'] . ' months.');
                    $same = $p['source'] === 'auto' ? 'same rates' : 'rates set';
                    foreach ($managers as $uid) {
                        NotificationRepository::create((int) $uid, null, 'associate_agreement_renewed', null, 'Associate ' . $a['name'] . "'s agreement renewed (" . $same . ').');
                    }
                    $sent++;
                }
            }
            $last = end($periods);
            $remindFrom = self::addMonths((string) $last['ends_on'], -1);
            if ($today >= $remindFrom && $today <= (string) $last['ends_on'] && $last['reminded_at'] === null) {
                $pdo->prepare('UPDATE associate_agreement_periods SET reminded_at = NOW() WHERE id = :id')->execute(['id' => $last['id']]);
                $renews = date('Y-m-d', strtotime((string) $last['ends_on'] . ' +1 day'));
                AssociateService::notify($a, 'agreement_renews_soon', 'Your agreement renews on ' . self::niceDate($renews) . '. All your clients keep their rates and earning periods.');
                foreach ($managers as $uid) {
                    NotificationRepository::create((int) $uid, null, 'associate_agreement_review', null, 'Review ' . $a['name'] . "'s rates for the next agreement (renews on " . self::niceDate($renews) . ').');
                }
                $sent++;
            }
        }
        return $sent;
    }
}
