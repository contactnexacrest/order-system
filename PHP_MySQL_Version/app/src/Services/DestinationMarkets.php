<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\PricingRepository;

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): prices by destination market.
 *
 *  - Markets: Premium +10 / Standard 0 / Gulf −5 / Value −10 (company, Pricing › Destination markets). Each market may
 *    have its own margin % (empty = the Standard margin). A category (a sub-category follows its main category, D-435)
 *    and a product may set their own % and margin; the most specific wins, empty = the level above.
 *  - The price a market uses: the Standard price × (1 + market %), but never below THAT market's minimum price
 *    = cost ÷ (1 − the market's margin). Nobody goes below it (D-245); no market margin below the lowest margin allowed.
 *  - A country's market: destination_countries (World Bank FY2027 groups + the owner's lists); an unknown country = Standard.
 * Node twin: src/services/destinationMarkets.js (same steps, same rounding).
 */
final class DestinationMarkets
{
    public const STANDARD = 'standard';

    /** @var array<string,mixed> */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    /** @return array<string, array<string,mixed>> code => row, highest first (Premium, Standard, Gulf, Value) */
    public static function markets(): array
    {
        if (!isset(self::$cache['markets'])) {
            $out = [];
            foreach (Database::connection()->query('SELECT * FROM destination_markets ORDER BY sort_order DESC')->fetchAll() as $r) {
                $out[(string) $r['code']] = $r;
            }
            self::$cache['markets'] = $out;
        }
        return self::$cache['markets'];
    }

    public static function name(?string $code): string
    {
        return (string) (self::markets()[$code ?? '']['name'] ?? 'Standard');
    }

    /** The market of a country of destination (the app's country name); unknown or empty = Standard. */
    public static function forCountry(?string $country): string
    {
        $country = trim((string) $country);
        if ($country === '') {
            return self::STANDARD;
        }
        if (!isset(self::$cache['countries'])) {
            $map = [];
            foreach (Database::connection()->query('SELECT country, market FROM destination_countries')->fetchAll() as $r) {
                $map[mb_strtolower((string) $r['country'])] = (string) $r['market'];
            }
            self::$cache['countries'] = $map;
        }
        $m = self::$cache['countries'][mb_strtolower($country)] ?? self::STANDARD;
        return isset(self::markets()[$m]) ? $m : self::STANDARD;
    }

    /** D-443: whether Value prices for this country need secure payment terms (destination_countries.secure_terms). */
    public static function needsSecureTerms(?string $country): bool
    {
        $country = mb_strtolower(trim((string) $country));
        if ($country === '') {
            return false;
        }
        if (!isset(self::$cache['secure'])) {
            $set = [];
            foreach (Database::connection()->query('SELECT country FROM destination_countries WHERE secure_terms = 1')->fetchAll() as $r) {
                $set[mb_strtolower((string) $r['country'])] = true;
            }
            self::$cache['secure'] = $set;
        }
        return isset(self::$cache['secure'][$country]);
    }

    /** D-443: secure payment terms — an LC, or the balance paid before shipment. */
    public static function secureTerms(array $order): bool
    {
        return (string) ($order['payment_method'] ?? '') === 'LC' || (string) ($order['balance_trigger_option'] ?? '') === 'A_BEFORE_SHIPMENT';
    }

    /**
     * D-443 (2 Dec 2026): Value prices for a country ticked "secure terms" only on secure payment terms. Returns the note
     * to show when the order must stay on Standard prices (no Value price, no switch to Value), else null.
     */
    public static function valueHold(array $order): ?string
    {
        $country = trim((string) ($order['country_of_destination'] ?? ''));
        if (!self::needsSecureTerms($country) || self::secureTerms($order)) {
            return null;
        }
        return 'Value prices for ' . $country . ' need secure payment terms — an LC, or the balance paid before shipment (D-443). This order\'s payment terms are not, so its lines are priced as Standard. To use Value prices, change the payment terms with a Payment Terms Amendment (balance before shipment, or an LC).';
    }

    /** The lowest margin any market may have (MD), default 5 %. */
    public static function lowestMargin(): float
    {
        $v = PricingRepository::settings()['market_lowest_margin_pct'] ?? null;
        return $v === null || $v === '' ? 5.0 : (float) $v;
    }

    /** Whether quotations offer a market drop-down (off = the Standard price only). */
    public static function quoteChoice(): bool
    {
        return (string) (PricingRepository::settings()['market_quote_choice'] ?? '0') === '1';
    }

    /** @return array<string, array{price_pct: ?float, margin_pct: ?float}> one scope's own values per market */
    public static function overrides(string $scope, int $id): array
    {
        $key = "ov|{$scope}|{$id}";
        if (!isset(self::$cache[$key])) {
            $stmt = Database::connection()->prepare('SELECT market, price_pct, margin_pct FROM destination_market_overrides WHERE scope = :s AND scope_id = :i');
            $stmt->execute(['s' => $scope, 'i' => $id]);
            $out = [];
            foreach ($stmt->fetchAll() as $r) {
                $out[(string) $r['market']] = ['price_pct' => $r['price_pct'] !== null ? (float) $r['price_pct'] : null, 'margin_pct' => $r['margin_pct'] !== null ? (float) $r['margin_pct'] : null];
            }
            self::$cache[$key] = $out;
        }
        return self::$cache[$key];
    }

    /** The main category a product's category belongs to (D-435: a sub-category follows its main category). */
    private static function mainCategoryId(?int $categoryId): ?int
    {
        if ($categoryId === null) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT parent_id FROM product_categories WHERE id = :id');
        $stmt->execute(['id' => $categoryId]);
        $parent = $stmt->fetchColumn();
        return $parent !== false && $parent !== null ? (int) $parent : $categoryId;
    }

    /**
     * The % and margin a market uses for a product: product → category → company; from = where each came from.
     *
     * @return array{price_pct: float, margin_pct: ?float, price_from: string, margin_from: string}
     */
    public static function rule(string $market, ?int $productId, ?int $categoryId): array
    {
        $company = self::markets()[$market] ?? self::markets()[self::STANDARD] ?? ['price_pct' => 0, 'margin_pct' => null];
        $price = (float) $company['price_pct'];
        $margin = $company['margin_pct'] !== null ? (float) $company['margin_pct'] : null;
        $pf = 'company';
        $mf = 'company';
        if ($market === self::STANDARD) {
            return ['price_pct' => 0.0, 'margin_pct' => null, 'price_from' => 'company', 'margin_from' => 'company'];
        }
        $main = self::mainCategoryId($categoryId);
        foreach ([['category', $main], ['product', $productId]] as [$scope, $id]) {
            if ($id === null) {
                continue;
            }
            $o = self::overrides($scope, (int) $id)[$market] ?? null;
            if ($o !== null && $o['price_pct'] !== null) {
                $price = $o['price_pct'];
                $pf = $scope;
            }
            if ($o !== null && $o['margin_pct'] !== null) {
                $margin = $o['margin_pct'];
                $mf = $scope;
            }
        }
        return ['price_pct' => $price, 'margin_pct' => $margin, 'price_from' => $pf, 'margin_from' => $mf];
    }

    /**
     * Applies a market to unrounded Standard prices (pure maths, the same on both stacks).
     * $raw: cost, minimum, staff_floor, staff_quote, floor, quote (the seller's lowest and quote).
     * Each price = max(market minimum, Standard price × (1 + %)); market minimum = cost ÷ (1 − margin) (empty margin = the Standard minimum).
     *
     * @param array{cost: float, minimum: float, staff_floor: float, staff_quote: float, floor: float, quote: float} $raw
     * @return array{minimum: float, staff_floor: float, staff_quote: float, floor: float, quote: float, held: array<string,bool>}
     */
    public static function apply(array $raw, float $pricePct, ?float $marginPct, ?array $assoc = null): array
    {
        $min = $marginPct !== null ? $raw['cost'] / (1 - $marginPct / 100) : $raw['minimum'];
        // D-444 (2 Dec 2026, owner "option B"): an associate's price is held at the market minimum PLUS his commission
        // (minimum ÷ (1 − commission %), or + a fixed amount), so NexaCrest keeps the full minimum after paying it.
        $assocMin = $assoc === null ? $min : (isset($assoc['add']) ? $min + (float) $assoc['add'] : $min / (1 - (float) $assoc['pct'] / 100));
        $out = ['minimum' => PricingEngine::round2($min), 'held' => []];
        foreach (['staff_floor', 'staff_quote', 'floor', 'quote'] as $k) {
            $hold = in_array($k, ['floor', 'quote'], true) ? $assocMin : $min;
            $moved = $raw[$k] * (1 + $pricePct / 100);
            $out['held'][$k] = $moved < $hold - 0.000001;
            $out[$k] = PricingEngine::round2(max($moved, $hold));
        }
        return $out;
    }

    /** D-444: what an associate's commission takes from the price — the % the price includes, else his %, else a fixed amount; null for staff. */
    public static function assocCut(array $ctx): ?array
    {
        if (($ctx['level'] ?? null) === null) {
            return null;
        }
        if (($ctx['level']['kind'] ?? 'pct') !== 'pct') {
            return ['add' => (float) $ctx['level']['value']];
        }
        return ['pct' => ($ctx['included_pct'] ?? null) !== null ? (float) $ctx['included_pct'] : (float) $ctx['level']['value']];
    }

    /**
     * D-441 (mockup B2): the product's prices in every market, worked out from its Standard build-up. Associate prices use
     * the % the company includes in a client's price (D-410: "A fixed %" / "Starting rate"); null when that is the ladder rate.
     *
     * @param array<string,mixed> $build PricingEngine::build() (with 'raw')
     * @return list<array<string,mixed>>
     */
    public static function productTable(array $product, array $build): array
    {
        $raw = $build['raw'];
        $staffQuoteRaw = (float) $raw['staff_floor'] * (1 + (float) $raw['buffer_pct'] / 100);
        $rule = AssociateRules::companyPriceRule();
        $inc = $rule['rule'] === 'fixed' ? (float) $rule['pct'] : ($rule['rule'] === 'starting' ? AssociateRules::companyIncludedPct(['kind' => 'pct', 'value' => 0]) : null);
        $assoc = $inc !== null ? PricingEngine::associateIncluded($raw, $inc, $inc) : null;
        $category = ProductSpecs::categoryIdFor($product);
        $out = [];
        foreach (self::markets() as $code => $m) {
            $r = self::rule($code, (int) $product['id'], $category);
            $x = self::apply(['cost' => (float) $raw['cost'], 'minimum' => (float) $raw['minimum'], 'staff_floor' => (float) $raw['staff_floor'],
                'staff_quote' => $staffQuoteRaw, 'floor' => (float) ($assoc['floor'] ?? $raw['staff_floor']), 'quote' => (float) ($assoc['quote'] ?? $staffQuoteRaw)],
                (float) $r['price_pct'], $r['margin_pct'], $inc !== null ? ['pct' => (float) $inc] : null);
            $out[] = ['code' => $code, 'name' => (string) $m['name'], 'price_pct' => (float) $r['price_pct'], 'price_from' => $r['price_from'],
                'margin_pct' => $r['margin_pct'], 'margin_from' => $r['margin_from'], 'minimum' => $x['minimum'],
                'staff_quote' => $x['staff_quote'], 'staff_floor' => $x['staff_floor'],
                'assoc_quote' => $assoc !== null ? $x['quote'] : null, 'assoc_floor' => $assoc !== null ? $x['floor'] : null, 'held' => $x['held'],
                // D-493 (owner 4 Dec 2026): the margin actually earned at the staff quote and the staff lowest (the
                // "Margin" column is the market's minimum margin, the floor).
                'margin_at_quote' => self::marginAt((float) $raw['cost'], (float) $x['staff_quote']), 'margin_at_floor' => self::marginAt((float) $raw['cost'], (float) $x['staff_floor'])];
        }
        return $out;
    }

    /**
     * D-441 (mockup B10): Reports › Prices by destination market — for the monthly MD / ED review. Orders created in the
     * period, by the market of their country of destination: quotes, won (a Proforma Invoice issued), lost, win rate, lines
     * at their minimum price, lines switched to a cheaper market at approval, destinations changed on the Bill of Lading;
     * and per associate: orders, Gulf / Value orders, destinations changed.
     *
     * @return array{markets: list<array<string,mixed>>, associates: list<array<string,mixed>>}
     */
    public static function report(string $from, string $to): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT o.id, o.status, o.country_of_destination, o.associate_id, a.name AS associate_name,
                    EXISTS (SELECT 1 FROM documents d JOIN document_types dt ON dt.id = d.document_type_id WHERE d.order_id = o.id AND dt.code = 'PI') AS has_pi
               FROM orders o LEFT JOIN associates a ON a.id = o.associate_id
              WHERE DATE(o.created_at) BETWEEN :f AND :t AND o.is_test_data = 0"
        );
        $stmt->execute(['f' => $from, 't' => $to]);
        $rows = [];
        foreach (self::markets() as $code => $m) {
            $rows[$code] = ['code' => $code, 'name' => (string) $m['name'], 'pct' => (float) $m['price_pct'], 'quotes' => 0, 'won' => 0, 'lost' => 0,
                'at_minimum' => 0, 'switched' => 0, 'destination_changed' => 0];
        }
        $assoc = [];
        foreach ($stmt->fetchAll() as $o) {
            $market = self::forCountry($o['country_of_destination'] ?? null);
            $r = &$rows[$market];
            $r['quotes']++;
            $won = (int) $o['has_pi'] === 1 && $o['status'] !== 'lost';
            $r['won'] += $won ? 1 : 0;
            $r['lost'] += $o['status'] === 'lost' ? 1 : 0;
            $changed = ($dc = DestinationCheck::status((int) $o['id'])) !== null && !$dc['matches'];
            $r['destination_changed'] += $changed ? 1 : 0;
            foreach (OrderLinePricing::forOrder((int) $o['id'])['lines'] as $c) {
                $l = $c['line'];
                $f = $c['figures'] ?? null;
                if (!empty($l['market_choice'])) {
                    $rows[(string) $l['market_choice']]['switched'] = ($rows[(string) $l['market_choice']]['switched'] ?? 0) + 1;
                }
                if (is_array($f) && isset($f['minimum']) && $l['unit_price'] !== null && (float) $l['unit_price'] <= (float) $f['minimum'] + 0.005) {
                    $r['at_minimum']++;
                }
            }
            unset($r);
            if (!empty($o['associate_id'])) {
                $k = (int) $o['associate_id'];
                $assoc[$k] ??= ['name' => (string) $o['associate_name'], 'orders' => 0, 'gulf' => 0, 'value' => 0, 'destination_changed' => 0];
                $assoc[$k]['orders']++;
                $assoc[$k]['gulf'] += $market === 'gulf' ? 1 : 0;
                $assoc[$k]['value'] += $market === 'value' ? 1 : 0;
                $assoc[$k]['destination_changed'] += $changed ? 1 : 0;
            }
        }
        foreach ($rows as &$r) {
            $r['win_rate'] = $r['won'] + $r['lost'] > 0 ? round($r['won'] / ($r['won'] + $r['lost']) * 100) : null;
        }
        unset($r);
        foreach ($assoc as &$a) {
            $a['share'] = $a['orders'] > 0 ? round(($a['gulf'] + $a['value']) / $a['orders'] * 100) : 0;
        }
        unset($a);
        usort($assoc, static fn (array $x, array $y): int => $y['share'] <=> $x['share']);
        return ['markets' => array_values($rows), 'associates' => array_values($assoc)];
    }

    /**
     * D-492 (owner 4 Dec 2026, mockup 1 of 2026-12-04-d492-markets-overview-and-tabs): every category and product
     * whose destination-market % or margin differs from the level above, in one list for Pricing › Destination markets.
     * Each row: level (category / product), name, note, market, its own price % / margin % (null = not set there),
     * what it would otherwise be (the level above) and where that comes from, who changed it and when, the reason
     * (last Audit Log entry) and the link to its Destination markets tab. $brandScope: a brand manager's brand.
     *
     * @return list<array<string,mixed>>
     */
    public static function overrideList(?int $brandScope = null): array
    {
        $pdo = Database::connection();
        $tree = [];
        foreach (\App\Repositories\ProductCategoryRepository::tree() as $c) {
            $tree[(int) $c['id']] = $c;
        }
        $allowed = \App\Repositories\ProductCategoryRepository::idsForBrand($brandScope);
        $standardMargin = (float) PricingService::settings()['margin_pct'];
        $markets = self::markets();
        $order = array_flip(array_keys($markets));
        $rows = $pdo->query('SELECT o.scope, o.scope_id, o.market, o.price_pct, o.margin_pct, o.updated_at, u.name AS by_name
            FROM destination_market_overrides o LEFT JOIN users u ON u.id = o.updated_by
            WHERE o.price_pct IS NOT NULL OR o.margin_pct IS NOT NULL')->fetchAll();
        $reason = $pdo->prepare("SELECT reason FROM audit_log WHERE action_type = 'DESTINATION_MARKET_OVERRIDE_CHANGED' AND entity_type = :t AND entity_id = :i ORDER BY id DESC LIMIT 1");
        $product = $pdo->prepare('SELECT id, name, category_id FROM catalog_products WHERE id = :id');
        $count = $pdo->prepare('SELECT COUNT(*) FROM catalog_products p LEFT JOIN product_categories c ON c.id = p.category_id WHERE p.category_id = :a OR c.parent_id = :b');
        $out = [];
        foreach ($rows as $r) {
            $market = (string) $r['market'];
            if (!isset($markets[$market]) || $market === self::STANDARD) {
                continue;
            }
            $scope = (string) $r['scope'];
            $id = (int) $r['scope_id'];
            if ($scope === 'category') {
                $c = $tree[$id] ?? null;
                if ($c === null || ($allowed !== null && !in_array($id, $allowed, true))) {
                    continue;
                }
                $count->execute(['a' => $id, 'b' => $id]);
                $n = (int) $count->fetchColumn();
                $name = ((string) ($c['brand_name'] ?? '') !== '' ? $c['brand_name'] . ' › ' : '') . \App\Repositories\ProductCategoryRepository::displayName($c);
                $note = 'its sub-categories and ' . $n . ' product' . ($n === 1 ? '' : 's') . ' follow';
                $was = ['price_pct' => (float) $markets[$market]['price_pct'], 'margin_pct' => $markets[$market]['margin_pct'], 'price_from' => 'company', 'margin_from' => 'company'];
                $link = '/products/categories/' . $id . '?tab=markets';
                $entity = 'product_categories';
            } else {
                $product->execute(['id' => $id]);
                $p = $product->fetch();
                if ($p === false) {
                    continue;
                }
                $catId = \App\Services\ProductSpecs::categoryIdFor($p);
                if ($allowed !== null && !in_array((int) $catId, $allowed, true)) {
                    continue;
                }
                $name = (string) $p['name'];
                $note = isset($tree[(int) $catId]) ? 'in ' . \App\Repositories\ProductCategoryRepository::displayName($tree[(int) $catId]) : '';
                $was = self::rule($market, null, $catId);
                $link = '/products/' . $id . '?tab=pricing#destination-markets';
                $entity = 'catalog_products';
            }
            $reason->execute(['t' => $entity, 'i' => $id]);
            $why = $reason->fetchColumn();
            $out[] = [
                'level' => $scope, 'name' => $name, 'note' => $note, 'market' => (string) $markets[$market]['name'], 'sort' => $order[$market] ?? 0,
                'price_pct' => $r['price_pct'] !== null ? (float) $r['price_pct'] : null, 'margin_pct' => $r['margin_pct'] !== null ? (float) $r['margin_pct'] : null,
                'price_was' => (float) $was['price_pct'], 'price_was_from' => (string) $was['price_from'],
                'margin_was' => $was['margin_pct'] !== null ? (float) $was['margin_pct'] : $standardMargin, 'margin_was_from' => (string) $was['margin_from'],
                'by' => (string) ($r['by_name'] ?? ''), 'on' => $r['updated_at'] !== null ? date('j M Y', strtotime((string) $r['updated_at'])) : '',
                'reason' => $why !== false && $why !== null ? (string) $why : '', 'link' => $link,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['level'] === 'category' ? 0 : 1, mb_strtolower($a['name']), $a['sort']] <=> [$b['level'] === 'category' ? 0 : 1, mb_strtolower($b['name']), $b['sort']]);
        return $out;
    }

    /** D-493: the margin at a price, (price − cost) ÷ price, in %, one decimal; null without a price. */
    public static function marginAt(float $cost, float $price): ?float
    {
        return $price > 0 ? round(($price - $cost) / $price * 100, 1) : null;
    }

    /** "+10%" / "0%" / "−5%". */
    public static function pctLabel(float $pct): string
    {
        $t = rtrim(rtrim(number_format(abs($pct), 2, '.', ''), '0'), '.');
        return ($pct > 0 ? '+' : ($pct < 0 ? '−' : '')) . $t . '%';
    }

    /** A plain % with at most 2 decimals ("12", "-5.5", "12.35"); not "1e1", " 0x1A" or "12.345" (test run 3 Dec 2026, same rule on Node). */
    public static function isPct(string $v): bool
    {
        return preg_match('/^-?\d+(\.\d{1,2})?$/', trim($v)) === 1;
    }

    /** A number typed with more than 2 decimals — refused with its own message. */
    public static function tooManyDecimals(string $v): bool
    {
        return preg_match('/^-?\d+\.\d{3,}$/', trim($v)) === 1;
    }

    /**
     * Validates one row of market values (company, category or product). Empty = the level above (company: 0 / Standard margin).
     *
     * @return ?string the refusal, or null
     */
    public static function validate(?string $price, ?string $margin, string $label): ?string
    {
        if (self::tooManyDecimals((string) $price) || self::tooManyDecimals((string) $margin)) {
            return "{$label}: use at most 2 decimals for the %.";
        }
        if ($price !== null && $price !== '' && (!self::isPct($price) || (float) $price < -50 || (float) $price > 50)) {
            return "{$label}: the price % must be between −50 and +50, or empty.";
        }
        if ($margin !== null && $margin !== '') {
            $low = self::lowestMargin();
            if (!self::isPct($margin) || (float) $margin >= 100 || (float) $margin < $low) {
                return "{$label}: the margin must be at least the lowest margin allowed (" . rtrim(rtrim(number_format($low, 2, '.', ''), '0'), '.') . '%) and below 100 %, or empty.';
            }
        }
        return null;
    }
}
