<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\AssociateRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Repositories\IncentiveRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderProductRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\PricingRepository;
use App\Repositories\ProductRepository;

/**
 * Owner decision D-245, phase P2 (4 Nov 2026): prices on order lines.
 *
 * A goods line picked from Products is checked against the floor of whoever
 * sells it: the staff floor, or — when the order's client has an associate
 * (and the order is one the associate earns on) — that associate's floor at
 * their commission level. Below the floor the line needs the MD's approval,
 * which may go down to the minimum price and never below it; until then the
 * Proforma Invoice cannot be issued. When the PI is issued the figures are
 * fixed on the line (price_snapshot), so later changes to the settings or the
 * supplier price do not move that order's check. An approval holds only while
 * the line keeps the approved price.
 *
 * Lines typed by hand (not picked from Products), service and charge lines,
 * lines without a price yet (To Be Confirmed) and orders not in USD are not
 * checked — prices are built in USD per unit (FOB).
 *
 * Node twin: src/services/orderLinePricing.js.
 */
final class OrderLinePricing
{
    public const OK = 'ok';
    public const BELOW = 'below';
    public const BELOW_MINIMUM = 'below_minimum';
    public const NO_PRICE = 'no_price';
    public const APPROVED = 'approved';
    public const UNCHECKED = 'unchecked';
    /** D-270 (point 25): the line's unit needs a piece size to be compared — asked for, never "too low". */
    public const NEEDS_SIZE = 'needs_size';

    /**
     * Owner decision D-338 (2b): the price is otherwise fine, but it comes from a per-CBM
     * (50 mm and above) price only CALCULATED from the supplier's thinner base (e.g. 20 mm)
     * — no 50 mm+ price was quoted — so the MD approves it, like a line below the floor.
     */
    public const CBM_CALCULATED = 'cbm_calculated';

    /** Statuses that keep the Proforma Invoice back. */
    public const BLOCKING = [self::BELOW, self::BELOW_MINIMUM, self::NO_PRICE, self::NEEDS_SIZE, self::CBM_CALCULATED];

    /** Statuses the MD can approve (D-245 P2; D-338: also a CBM price worked out from a thinner base). */
    public const APPROVABLE = [self::BELOW, self::NO_PRICE, self::CBM_CALCULATED];

    /**
     * Owner decision D-338 (1c): a line "As per annexure" has no piece size, so a price that
     * needs the size to be converted cannot be checked — the one wording everywhere (saving
     * the line, the Quotation / PI gate, the price check, the MD's approval page).
     */
    public static function annexureSizeMessage(int $lineNo, ?string $unit): string
    {
        $word = trim((string) $unit) === '' ? 'CBM' : LineUnits::label($unit);
        return "Line {$lineNo} says \"As per annexure\", so its size is not known — type the price per {$word} for this line.";
    }

    /** D-338 (1c): whether a conversion is missing a piece size (not the weight per CBM). */
    private static function missingPieceSize(array $conv): bool
    {
        return $conv['factor'] === null && !$conv['unconvertible'] && isset($conv['missing'][0])
            && array_key_exists((string) $conv['missing'][0], LineUnits::SIZE_FIELDS);
    }

    /**
     * D-338 (2b): the MD-approval reason when the figures' per-CBM price was only worked out
     * from the supplier's thinner base, else null.
     */
    public static function cbmCalculatedReason(?array $figures): ?string
    {
        if ($figures === null || empty($figures['cbm_calculated'])) {
            return null;
        }
        $from = isset($figures['cbm_calc_from_mm']) && $figures['cbm_calc_from_mm'] !== null ? (int) $figures['cbm_calc_from_mm'] : 20;
        $cbmFrom = isset($figures['cbm_from_mm']) && $figures['cbm_from_mm'] !== null ? (int) $figures['cbm_from_mm'] : 50;
        return "CBM price worked out from the supplier's {$from} mm price — no {$cbmFrom} mm+ price quoted";
    }

    /**
     * Who sells this order: the client's associate (when the order is one the
     * associate earns on) at their commission level, else staff.
     *
     * @return array{associate: ?array, level: ?array, key: string, label: string, ladder_count: ?int, usd: bool}
     */
    public static function context(array $order): array
    {
        $ctx = ['associate' => null, 'level' => null, 'key' => 'staff', 'label' => 'Staff', 'ladder_count' => null, 'included_pct' => null,
            'usd' => strtoupper((string) ($order['currency_code'] ?? '')) === 'USD',
            // D-342: once the Quotation is approved, prices are worked out at the rate fixed then — never today's.
            'fixed_fx' => PriceLock::fixedRate($order),
            // D-441: the order's destination market (from its country of destination; a line may have its own).
            'market' => DestinationMarkets::forCountry($order['country_of_destination'] ?? null),
            // D-443: Value prices for some countries only on secure payment terms (else priced as Standard).
            'value_hold' => DestinationMarkets::valueHold($order)];
        if ($ctx['value_hold'] !== null && $ctx['market'] === 'value') {
            $ctx['market'] = DestinationMarkets::STANDARD;
            $ctx['value_held'] = true; // shown on the order page
        }
        $client = !empty($order['client_id']) ? ClientRepository::find((int) $order['client_id']) : null;
        if ($client === null || empty($client['associate_id'])) {
            return $ctx;
        }
        $associate = AssociateRepository::find((int) $client['associate_id']);
        // D-410 (24 Nov 2026): every order of an associate's client is priced for the associate (every order earns),
        // unless the MD set "associate: no" on it or the associate takes no commission.
        if ($associate === null || !self::associateSells($order, $associate)) {
            return $ctx;
        }
        $orderId = isset($order['id']) ? (int) $order['id'] : null;
        [$level, $count] = self::levelForAssociate($associate, $orderId);
        $ctx['associate'] = $associate;
        $ctx['ladder_count'] = $count;
        if ($level !== null) {
            $ctx['level'] = $level;
            $ctx['key'] = 'L' . (int) $level['id'];
            $ctx['label'] = (string) $associate['name'] . ' (' . PricingService::levelLabel($level) . ')';
            // D-410: the % the client's price includes — fixed on the order with its PI, else from the setting.
            $ctx['included_pct'] = isset($order['associate_included_pct']) && $order['associate_included_pct'] !== null && !empty($order['associate_level_fixed_at'])
                ? (float) $order['associate_included_pct'] : AssociateRules::includedPct($associate, $level);
        }
        return $ctx;
    }

    /** D-410: the client's associate sells this order — not set to "associate: no", and the associate takes commission. */
    private static function associateSells(array $order, array $associate): bool
    {
        if ((int) ($associate['no_commission'] ?? 0) === 1) {
            return false;
        }
        if (!empty($order['id'])) {
            $mode = (string) (IncentiveRepository::forOrder((int) $order['id'])['associate_mode'] ?? 'auto');
            if ($mode === 'no') {
                return false;
            }
            if ($mode !== 'yes' && !AssociateRules::newRules($order) && !IncentiveService::withinFirstTenDays($order)) {
                return false; // a PI issued before the cut-over date keeps the old rule (2A)
            }
        }
        return true;
    }

    /**
     * The associate's commission level: the level fixed on the order when its PI was
     * issued, else their fixed level, or the ladder step for their next counting
     * order (D-245 P3: counting orders replace the P2 stand-in).
     *
     * @return array{0: ?array, 1: ?int} [level, counting orders so far (ladder only)]
     */
    public static function levelForAssociate(array $associate, ?int $excludeOrderId): array
    {
        if ($excludeOrderId !== null) {
            $order = OrderRepository::find($excludeOrderId);
            $fixed = $order !== null && (int) ($order['associate_id'] ?? 0) === (int) $associate['id'] ? AssociateCommission::fixedLevel($order) : null;
            if ($fixed !== null) {
                $level = $fixed['id'] !== null ? PricingRepository::findLevel((int) $fixed['id']) : null;
                // The level as fixed (its value then), even if the level was changed or deactivated since.
                return [array_merge($level ?? [], ['id' => $fixed['id'], 'name' => $fixed['name'], 'kind' => $fixed['kind'], 'value' => $fixed['value']]), null];
            }
        }
        return AssociateCommission::levelForAssociate($associate, $excludeOrderId);
    }

    /**
     * Live figures for a product in this order's context, or ['missing' => reason].
     *
     * @return array<string,mixed>
     */
    public static function liveFigures(array $product, array $ctx, ?array $selection = null, ?float $lineThicknessMm = null): array
    {
        // D-255: with the line's chosen specification options (null = the base product).
        // D-270: and the line's own thickness (a "50 mm and above" option priced per CBM).
        // D-342: an order whose Quotation is approved works its prices out at the rate fixed then.
        $settings = null;
        if (($ctx['fixed_fx'] ?? null) !== null) {
            $settings = PricingService::settings();
            $settings['pricing_fx_rate'] = (float) $ctx['fixed_fx'];
        }
        $p = PricingService::forProduct($product, [], $settings, null, $selection, $lineThicknessMm);
        if ($p['build'] === null) {
            return ['missing' => (string) $p['missing'], 'manual' => (bool) $p['manual']];
        }
        $b = $p['build'];
        $floor = $b['staff_floor'];
        $quote = $b['staff_quote'];
        if ($ctx['level'] !== null) {
            $a = ($ctx['included_pct'] ?? null) !== null && ($ctx['level']['kind'] ?? 'pct') === 'pct'
                ? PricingEngine::associateIncluded($b['raw'], (float) $ctx['level']['value'], (float) $ctx['included_pct'])
                : PricingEngine::associate($b['raw'], (string) $ctx['level']['kind'], (float) $ctx['level']['value']);
            $floor = $a['floor'];
            $quote = $a['quote'];
        }
        // D-441 (2 Dec 2026): the destination market moves the prices by its % but never below ITS minimum price
        // (cost ÷ (1 − the market's margin)); Standard leaves them as they are.
        $minimum = $b['minimum'];
        $staffFloor = $b['staff_floor'];
        $staffQuote = $b['staff_quote'];
        $market = (string) ($ctx['market'] ?? DestinationMarkets::STANDARD);
        $mRule = ['price_pct' => 0.0, 'margin_pct' => null];
        if ($market !== DestinationMarkets::STANDARD) {
            $mRule = DestinationMarkets::rule($market, (int) $product['id'], ProductSpecs::categoryIdFor($product));
            $m = DestinationMarkets::apply(['cost' => (float) $b['raw']['cost'], 'minimum' => (float) $b['raw']['minimum'],
                'staff_floor' => (float) $b['raw']['staff_floor'], 'staff_quote' => (float) $b['raw']['staff_floor'] * (1 + (float) $b['raw']['buffer_pct'] / 100),
                'floor' => (float) $floor, 'quote' => (float) $quote], (float) $mRule['price_pct'], $mRule['margin_pct'], DestinationMarkets::assocCut($ctx));
            [$minimum, $staffFloor, $staffQuote, $floor, $quote] = [$m['minimum'], $m['staff_floor'], $m['staff_quote'], $m['floor'], $m['quote']];
        }
        return [
            'cost' => $b['cost'], 'minimum' => $minimum, 'reserve' => $b['reserve'],
            'staff_floor' => $staffFloor, 'staff_quote' => $staffQuote,
            'floor' => $floor, 'quote' => $quote,
            'market' => $market, 'market_pct' => (float) $mRule['price_pct'], 'market_margin_pct' => $mRule['margin_pct'],
            'standard_quote' => $market !== DestinationMarkets::STANDARD ? ($ctx['level'] !== null ? $a['quote'] : $b['staff_quote']) : $quote,
            'sold_by' => $ctx['key'], 'sold_by_label' => $ctx['label'],
            'associate_id' => $ctx['associate'] !== null ? (int) $ctx['associate']['id'] : null,
            'level_id' => $ctx['level'] !== null ? (int) $ctx['level']['id'] : null,
            'level_name' => $ctx['level'] !== null ? (string) $ctx['level']['name'] : null,
            'level_kind' => $ctx['level'] !== null ? (string) $ctx['level']['kind'] : null,
            'level_value' => $ctx['level'] !== null ? (float) $ctx['level']['value'] : null,
            'margin_pct' => $p['effective']['margin_pct'], 'buffer_pct' => $p['effective']['buffer_pct'],
            'other_mode' => $p['effective']['other_mode'], 'other_value' => $p['effective']['other_value'],
            'incentive_mode' => $p['effective']['incentive_mode'], 'incentive_value' => $p['effective']['incentive_value'],
            'program_on' => $p['program_on'], 'fx_rate' => $p['settings']['pricing_fx_rate'],
            'supplier_inr' => $p['supplier_inr'] ?? null,
            'supplier_id' => isset($p['supplier']['id']) ? (int) $p['supplier']['id'] : null,
            'unit' => $p['unit'], 'spec_text' => $p['spec']['text'] ?? null, 'spec_map' => $p['spec']['map'] ?? null,
            // D-270: what the conversion of a line in another unit needs.
            'thickness_mm' => $p['spec']['adj']['thickness_mm'] ?? null, 'weight_t_per_cbm' => self::weightPerCbm($product),
            // D-338 (2b): a per-CBM (50 mm+) price only CALCULATED from a thinner supplier base.
            'cbm_calculated' => ($p['inr_parts']['unit'] ?? null) === 'CBM' && ($p['inr_parts']['how'] ?? 'typed') === 'calculated',
            'cbm_calc_from_mm' => isset($p['inr_parts']['calc_from_mm']) ? (int) $p['inr_parts']['calc_from_mm'] : null,
            'cbm_from_mm' => isset($p['inr_parts']['cbm_from']) ? (int) $p['inr_parts']['cbm_from'] : null,
        ];
    }

    /** D-270 (point 25): tonnes per CBM — the product's own figure, else its category's (stone 2.7); null when neither is set. */
    public static function weightPerCbm(array $product): ?float
    {
        if (isset($product['weight_t_per_cbm']) && $product['weight_t_per_cbm'] !== null && (float) $product['weight_t_per_cbm'] > 0) {
            return (float) $product['weight_t_per_cbm'];
        }
        $categoryId = ProductSpecs::categoryIdFor($product);
        if ($categoryId === null) {
            return null;
        }
        $v = \App\Repositories\ProductCategoryRepository::find($categoryId)['weight_t_per_cbm'] ?? null; // D-435: a sub-category follows its main category
        return $v !== null && $v !== '' && (float) $v > 0 ? (float) $v : null;
    }

    /** D-270: the line's piece size in cm, [length, width, thickness] (null = not given). */
    public static function lineSize(array $line): array
    {
        return [LineUnits::size($line['piece_length_cm'] ?? null), LineUnits::size($line['piece_width_cm'] ?? null), LineUnits::size($line['piece_thickness_cm'] ?? null)];
    }

    /** D-270: the thickness option chosen on a line, in mm (null = none, or one without a thickness). */
    public static function optionThicknessMm(array $product, ?array $selection): ?float
    {
        if ($selection === null) {
            return null;
        }
        $offered = ProductSpecs::offered($product);
        [$map] = ProductSpecs::normalize($offered, $selection);
        foreach ($offered as $s) {
            if ($s['kind'] !== 'thickness') {
                continue;
            }
            foreach ($s['options'] as $o) {
                if (($map[$s['id']] ?? null) === $o['id'] && $o['thickness_mm'] !== null) {
                    return (float) $o['thickness_mm'];
                }
            }
        }
        return null;
    }

    /**
     * D-270 (point 25): the Thickness (cm) box and the Thickness option stay in sync —
     * a thickness typed in cm chooses the option of that thickness, or, from the
     * product's per-CBM thickness (50 mm) up, its "priced per CBM" option.
     *
     * @return array{0: ?array, 1: ?string} [the selection, or the refusal beside the field]
     */
    public static function syncThickness(?int $catalogProductId, ?array $selection, ?string $thicknessCm): array
    {
        if ($catalogProductId === null || $thicknessCm === null || $thicknessCm === '') {
            return [$selection, null];
        }
        $product = ProductRepository::find($catalogProductId);
        if ($product === null) {
            return [$selection, null];
        }
        $mm = round((float) $thicknessCm * 10, 1);
        $cbmFrom = (int) ($product['cbm_from_mm'] ?? 0) > 0 ? (int) $product['cbm_from_mm'] : PricingService::settings()['cbm_from_mm'];
        foreach (ProductSpecs::offered($product) as $s) {
            if ($s['kind'] !== 'thickness') {
                continue;
            }
            $exact = null;
            $perCbm = null;
            foreach ($s['options'] as $o) {
                if ($o['thickness_mm'] !== null && abs((float) $o['thickness_mm'] - $mm) < 0.05) {
                    $exact = $o['id'];
                }
                $isCbm = $o['change_type'] === 'cbm' || ($o['thickness_mm'] !== null && $o['thickness_mm'] >= $cbmFrom);
                if ($isCbm && ($perCbm === null || $o['thickness_mm'] === null)) {
                    $perCbm = $o['id'];
                }
            }
            $pick = $exact ?? ($mm >= $cbmFrom ? $perCbm : null);
            if ($pick === null) {
                $listed = [];
                foreach ($s['options'] as $o) {
                    if ($o['thickness_mm'] !== null && $o['thickness_mm'] < $cbmFrom) {
                        $listed[] = LineUnits::num($o['thickness_mm'] / 10);
                    }
                }
                return [$selection, 'There is no ' . LineUnits::num($mm) . ' mm ' . $s['name'] . ' option for this product — enter '
                    . ($listed !== [] ? implode(', ', $listed) . ' cm, or ' : '') . LineUnits::num($cbmFrom / 10) . ' cm or more (priced per CBM).'];
            }
            $selection ??= [];
            $selection[(int) $s['id']] = (int) $pick;
            ksort($selection);
            return [$selection, null];
        }
        return [$selection, null];
    }

    /**
     * D-270 (point 25): how the line's unit compares with the unit of its figures.
     *
     * @return array{factor: ?float, missing: list<string>, unconvertible: bool, line_unit: string, ref_unit: string, message: ?string}
     */
    public static function conversionFor(array $line, array $figures, ?array $product = null): array
    {
        [$l, $w, $t] = self::lineSize($line);
        $refUnit = (string) ($figures['unit'] ?? '');
        $lineUnit = (string) ($line['unit'] ?? '');
        $density = isset($figures['weight_t_per_cbm']) ? LineUnits::size($figures['weight_t_per_cbm']) : null;
        $optionMm = isset($figures['thickness_mm']) ? LineUnits::size($figures['thickness_mm']) : null;
        $quick = LineUnits::factor($lineUnit, $refUnit, $l, $w, $t ?? ($optionMm !== null ? $optionMm / 10 : null), $density);
        if ($quick['factor'] === null && !$quick['unconvertible'] && $product === null && !empty($line['catalog_product_id'])) {
            $product = ProductRepository::find((int) $line['catalog_product_id']);
        }
        if ($quick['factor'] === null && !$quick['unconvertible'] && $product !== null) {
            // Figures fixed before point 25 (PI, price request) do not carry these: take them from the product.
            $density ??= self::weightPerCbm($product);
            $optionMm ??= self::optionThicknessMm($product, self::lineSelection($line));
            $quick = LineUnits::factor($lineUnit, $refUnit, $l, $w, $t ?? ($optionMm !== null ? $optionMm / 10 : null), $density);
        }
        $message = null;
        if ($quick['unconvertible']) {
            $message = 'A price per ' . LineUnits::label($lineUnit) . ' cannot be converted to the product\'s price per ' . LineUnits::label($refUnit) . ' — needs MD approval.';
        } elseif ($quick['missing'] !== []) {
            $message = LineUnits::missingMessage($quick['missing'][0], $lineUnit, $refUnit);
        }
        return $quick + ['line_unit' => $lineUnit, 'ref_unit' => $refUnit, 'message' => $message];
    }

    /** D-270: the figures per the line's unit (reference figures × factor). */
    public static function scaleFigures(array $figures, float $factor, string $lineUnit): array
    {
        foreach (['cost', 'minimum', 'reserve', 'staff_floor', 'staff_quote', 'floor', 'quote'] as $k) {
            if (isset($figures[$k]) && $figures[$k] !== null) {
                $figures[$k] = (float) $figures[$k] * $factor;
            }
        }
        if (abs($factor - 1.0) > 1e-9 && $lineUnit !== '') {
            $figures['unit'] = $lineUnit;
        }
        return $figures;
    }

    /**
     * D-270 (point 13): a line's chosen options as labels for the order page — every option,
     * in the product's order; one switched off since is shown as gone, never replaced.
     *
     * @return list<array{name: string, gone: bool}>
     */
    public static function optionChips(array $line, ?array $product = null): array
    {
        $selection = self::lineSelection($line);
        if ($selection === null || empty($line['catalog_product_id'])) {
            return [];
        }
        $product ??= ProductRepository::find((int) $line['catalog_product_id']);
        if ($product === null) {
            return [];
        }
        $chips = [];
        $seen = [];
        foreach (ProductSpecs::offered($product) as $s) {
            if (!array_key_exists($s['id'], $selection)) {
                continue;
            }
            $seen[$s['id']] = true;
            $found = null;
            foreach ($s['options'] as $o) {
                if ($o['id'] === $selection[$s['id']]) {
                    $found = $o;
                }
            }
            // The spec's name rides along so the order page can show "Edge work: None" (owner, 18 Nov 2026).
            $chip = $found !== null ? ['name' => (string) $found['name'], 'gone' => false, 'spec' => ''] : self::goneChip($selection[$s['id']]);
            $chip['spec'] = (string) $s['name'];
            $chips[] = $chip;
        }
        foreach ($selection as $specId => $optionId) {
            if (!isset($seen[$specId])) {
                $chips[] = self::goneChip($optionId);
            }
        }
        return $chips;
    }

    /** @return array{name: string, gone: bool, spec: string} */
    private static function goneChip(int $optionId): array
    {
        $o = \App\Repositories\SpecRepository::findOption($optionId);
        return ['name' => '"' . ($o !== null ? (string) $o['name'] : 'This option') . '" is no longer offered — choose again', 'gone' => true, 'spec' => ''];
    }

    /** D-255: a line's chosen options from the form (JSON {spec id: option id}); null when none. */
    public static function selectionInput(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $data = $raw;
        } else {
            $raw = trim((string) $raw);
            if ($raw === '') {
                return null;
            }
            $data = json_decode($raw, true);
        }
        if (!is_array($data) || $data === []) {
            return null;
        }
        $out = [];
        foreach ($data as $spec => $option) {
            if (filter_var($spec, FILTER_VALIDATE_INT) !== false && filter_var($option, FILTER_VALIDATE_INT) !== false) {
                $out[(int) $spec] = (int) $option;
            }
        }
        ksort($out);
        return $out === [] ? null : $out;
    }

    /** D-255: stores a line's chosen options and the price request it came from. */
    public static function saveSelection(int $lineId, ?array $selection, ?int $priceRequestId): void
    {
        Database::connection()->prepare('UPDATE order_products SET spec_selection = :s, price_request_id = :pr WHERE id = :id')
            ->execute(['s' => $selection !== null ? json_encode((object) $selection) : null, 'pr' => $priceRequestId, 'id' => $lineId]);
        // D-357: a line picked from Products takes its finish from the chosen Surface finish option.
        SurfaceFinishList::applyToLine($lineId);
    }

    /** D-255: a line's options as stored (null = none). */
    public static function lineSelection(array $line): ?array
    {
        return self::selectionInput((string) ($line['spec_selection'] ?? ''));
    }

    /** D-255: the figures of the price request a line came from, while it still follows it. */
    public static function priceRequestFigures(array $line): ?array
    {
        if (empty($line['price_request_id'])) {
            return null;
        }
        $r = PriceRequestService::find((int) $line['price_request_id']);
        $f = $r !== null && !empty($r['figures']) ? json_decode((string) $r['figures'], true) : null;
        if (!is_array($f)) {
            return null;
        }
        $f['minimum'] ??= $f['floor'];
        $f['unit'] ??= $r['unit'] ?? null;
        $f['price_request'] = $r['number'];
        return $f;
    }

    /**
     * D-255: the quote and floor for a product with chosen options, for the order form
     * (only the seller's own two prices — never cost).
     *
     * @return array<string,mixed>
     */
    public static function lineQuote(array $product, array $ctx, ?array $selection, ?string $unit = null, array $size = [],
        ?string $unitPrice = null, bool $seesBuildup = false): array
    {
        // D-270 (point 25): a typed thickness chooses the Thickness option, as on save.
        [$synced, $syncError] = self::syncThickness((int) $product['id'], $selection, $size['piece_thickness_cm'] ?? null);
        if ($syncError !== null) {
            return ['ok' => false, 'reason' => $syncError, 'field' => 'piece_thickness_cm'];
        }
        $selection = $synced;
        $t = LineUnits::size($size['piece_thickness_cm'] ?? null);
        $f = self::liveFigures($product, $ctx, $selection, $t !== null ? $t * 10 : null);
        if (isset($f['missing'])) {
            return ['ok' => false, 'reason' => $f['missing'], 'manual' => !empty($f['manual'])];
        }
        $out = ['ok' => true, 'quote' => $f['quote'], 'floor' => $f['floor'], 'unit' => $f['unit'], 'spec_text' => $f['spec_text'],
            'selection' => $selection, 'ref_unit' => $f['unit'], 'ref_quote' => $f['quote'], 'ref_floor' => $f['floor'], 'factor' => 1.0];
        if ($unit !== null && $unit !== '') {
            $conv = self::conversionFor(['unit' => $unit] + $size + ['spec_selection' => $selection !== null ? json_encode((object) $selection) : null], $f, $product);
            if ($conv['factor'] === null) {
                return ['ok' => false, 'reason' => (string) $conv['message'], 'field' => $conv['missing'][0] ?? null, 'unconvertible' => $conv['unconvertible'],
                    'ref_unit' => $f['unit'], 'ref_quote' => $f['quote'], 'ref_floor' => $f['floor'], 'selection' => $selection];
            }
            $out['factor'] = $conv['factor'];
            $out['quote'] = round($f['quote'] * $conv['factor'], 2);
            $out['floor'] = round($f['floor'] * $conv['factor'], 2);
            $out['unit'] = abs($conv['factor'] - 1.0) > 1e-9 ? $unit : $f['unit'];
        }
        // D-397 (20 Nov 2026): whether the typed price is below the minimum price (refused on save,
        // the MD cannot approve it), so the note beside the price says so. The figure itself only
        // for people who see the price build-up, as in the save refusal.
        $minimum = (float) $f['minimum'] * (float) $out['factor'];
        if ($seesBuildup) {
            $out['minimum'] = round($minimum, 2);
        }
        if ($unitPrice !== null && is_numeric($unitPrice)) {
            $out['below_minimum'] = (float) $unitPrice < $minimum - 0.0001;
        }
        return $out;
    }

    /** Whether a line is in scope of the check at all, with the reason when not. */
    public static function scope(array $line, array $ctx): ?string
    {
        if (($line['line_type'] ?? 'goods') !== 'goods') {
            return 'Service and charge lines are not price-checked.';
        }
        if (empty($line['catalog_product_id'])) {
            return 'Typed by hand — pick it from Products for a price check.';
        }
        if (!$ctx['usd']) {
            return 'Prices are built in USD — no price check on orders in another currency.';
        }
        if (($line['unit_price'] ?? null) === null || $line['unit_price'] === '') {
            return 'No price yet.';
        }
        return null;
    }

    public static function approvalHolds(array $line): bool
    {
        return !empty($line['price_approved_at']) && $line['price_approved_unit_price'] !== null
            && $line['unit_price'] !== null && abs((float) $line['unit_price'] - (float) $line['price_approved_unit_price']) < 0.005
            // Fresh-eyes review M4: and only for the options and unit it was given for.
            && (($line['price_approved_selection'] ?? null) === null || $line['price_approved_selection'] === self::approvalSelectionKey($line));
    }

    /** The line's options and unit as one text, kept with the MD's approval (fresh-eyes review M4). */
    public static function approvalSelectionKey(array $line): string
    {
        $key = trim((string) ($line['spec_selection'] ?? '')) . '|' . trim((string) ($line['unit'] ?? ''));
        // D-270: and the piece size, once one is given (a new size is a new price per piece).
        [$l, $w, $t] = self::lineSize($line);
        if ($l !== null || $w !== null || $t !== null) {
            $key .= '|' . implode('x', array_map(static fn (?float $v): string => $v !== null ? LineUnits::num($v) : '', [$l, $w, $t]));
        }
        return $key;
    }

    /**
     * The check of one line.
     *
     * @return array{status: string, figures: ?array, fixed: bool, note: ?string, approval: ?array, requested: bool}
     */
    // D-374, owner 14 Nov 2026: priced_fx_rate / priced_at RECORD the rate that was in use when the line's price was set
    // (the rate itself is used: today's rate, then orders.pricing_fx_rate_at_qt). No calculation reads these stored values back; see CLAUDE.md first.
    /** D-374: "Priced at ₹91.82 per USD on 12 Nov 2026", "Rate not recorded", or '' for a line without a price. */
    public static function pricedAtText(array $line): string
    {
        if (($line['unit_price'] ?? null) === null) {
            return '';
        }
        if (($line['priced_fx_rate'] ?? null) === null || empty($line['priced_at'])) {
            return 'Rate not recorded';
        }
        return 'Priced at ₹' . number_format((float) $line['priced_fx_rate'], 2) . ' per USD on ' . date('j M Y', (int) strtotime((string) $line['priced_at']));
    }

    /**
     * D-441: a line's own destination market (chosen on the quotation or switched at approval, market_choice) replaces the
     * order's. market_code / market_price_pct only RECORD what was used (like D-374) and are never read back here.
     */
    public static function lineContext(array $line, array $ctx): array
    {
        $own = (string) ($line['market_choice'] ?? '');
        if ($own !== '' && isset(DestinationMarkets::markets()[$own]) && !($own === 'value' && !empty($ctx['value_hold']))) { // D-443
            $ctx['market'] = $own;
        }
        return $ctx;
    }

    public static function checkLine(array $line, array $ctx, ?array $product = null): array
    {
        $out = ['status' => self::UNCHECKED, 'figures' => null, 'fixed' => false, 'note' => null, 'approval' => null,
            'requested' => !empty($line['price_approval_requested_at']), 'reference' => null, 'conversion' => null];
        if (($reason = self::scope($line, $ctx)) !== null) {
            $out['note'] = $reason;
            return $out;
        }
        $snapshot = !empty($line['price_snapshot']) ? json_decode((string) $line['price_snapshot'], true) : null;
        if (is_array($snapshot)) {
            $figures = $snapshot;
            $out['fixed'] = true;
        } elseif (($prFigures = self::priceRequestFigures($line)) !== null) {
            // D-255: a line from a price request keeps the request's prices.
            $figures = $prFigures;
            $out['fixed'] = true;
        } else {
            $product ??= ProductRepository::find((int) $line['catalog_product_id']);
            $t = self::lineSize($line)[2];
            $figures = $product !== null ? self::liveFigures($product, self::lineContext($line, $ctx), self::lineSelection($line), $t !== null ? $t * 10 : null) : ['missing' => 'The product is no longer in Products.'];
        }
        if (self::approvalHolds($line)) {
            $out['approval'] = [
                'by' => (int) $line['price_approved_by'], 'at' => (string) $line['price_approved_at'],
                'reason' => (string) $line['price_approval_reason'],
                'commission_zero' => (int) $line['price_approval_commission_zero'] === 1,
                'incentive_cut' => $line['price_approval_incentive_cut'] !== null ? (float) $line['price_approval_incentive_cut'] : null,
            ];
        }
        if (isset($figures['missing'])) {
            $out['note'] = 'No price set — needs MD approval. ' . $figures['missing'];
            $out['status'] = $out['approval'] !== null ? self::APPROVED : self::NO_PRICE;
            return $out;
        }
        // D-270 (point 25): the line's price is compared in the product's reference unit —
        // the figures are shown per the line's unit, with the reference figures beside them.
        $conv = self::conversionFor($line, $figures, $product);
        $out['reference'] = $figures;
        $out['conversion'] = $conv;
        if ($conv['factor'] === null) {
            $out['note'] = $conv['message'];
            // D-338 (1c): a line "As per annexure" has no size to convert with.
            if (!empty($line['as_per_annexure']) && self::missingPieceSize($conv)) {
                $out['note'] = self::annexureSizeMessage((int) ($line['line_no'] ?? 0), (string) ($line['unit'] ?? ''));
                $out['annexure_size'] = true;
            }
            $out['status'] = $out['approval'] !== null ? self::APPROVED : ($conv['unconvertible'] ? self::NO_PRICE : self::NEEDS_SIZE);
            return $out;
        }
        $figures = self::scaleFigures($figures, $conv['factor'], (string) ($line['unit'] ?? ''));
        $out['conversion']['price_ref'] = $conv['factor'] > 0 ? (float) $line['unit_price'] / $conv['factor'] : null;
        $out['figures'] = $figures;
        $price = (float) $line['unit_price'];
        if ($out['approval'] !== null) {
            $out['status'] = self::APPROVED;
        } elseif ($price < (float) $figures['minimum'] - 0.0001) {
            $out['status'] = self::BELOW_MINIMUM;
        } elseif ($price < (float) $figures['floor'] - 0.0001) {
            $out['status'] = self::BELOW;
        } elseif (self::cbmCalculatedReason($figures) !== null) {
            // D-338 (2b): at or above the floor, but the CBM price is only worked out — the MD approves it.
            $out['status'] = self::CBM_CALCULATED;
        } else {
            $out['status'] = self::OK;
        }
        $out['cbm_reason'] = self::cbmCalculatedReason($figures);
        return $out;
    }

    /**
     * Every line of the order with its check, and the lines keeping the PI back.
     *
     * @return array{ctx: array, lines: array<int, array>, blocking: list<array>}
     */
    public static function forOrder(int $orderId): array
    {
        $order = OrderRepository::find($orderId);
        if ($order === null) {
            return ['ctx' => [], 'lines' => [], 'blocking' => []];
        }
        $ctx = self::context($order);
        $out = ['ctx' => $ctx, 'lines' => [], 'blocking' => []];
        foreach (OrderProductRepository::forOrder($orderId) as $line) {
            $check = self::checkLine($line, $ctx);
            $check['line'] = $line;
            $out['lines'][(int) $line['id']] = $check;
            if (in_array($check['status'], self::BLOCKING, true)) {
                $out['blocking'][] = $check;
            }
        }
        return $out;
    }

    /**
     * D-441 point 4 (2 Dec 2026): how much more the order's goods would have been worth at their normal (quote) prices, in
     * the order currency — Σ (quote − price) × quantity over lines sold below their quote. 0 when every line is at or above.
     */
    public static function belowQuoteValue(int $orderId): float
    {
        $sum = 0.0;
        foreach (self::forOrder($orderId)['lines'] as $c) {
            $f = $c['figures'] ?? null;
            $l = $c['line'];
            if (!is_array($f) || !isset($f['quote']) || $l['unit_price'] === null || $l['quantity'] === null || ($l['line_type'] ?? 'goods') !== 'goods') {
                continue;
            }
            $sum += max(0.0, (float) $f['quote'] - (float) $l['unit_price']) * (float) $l['quantity'];
        }
        return round($sum, 2);
    }

    /**
     * Owner decision D-273 (point 17): the summary bar above the products table —
     * "2 lines OK · 1 line needs MD approval (line 3) — the Quotation waits for it."
     * Null when no line is price-checked.
     *
     * @param array<int, array> $checks forOrder()['lines']
     * @return array{text: string, blocking: bool}|null
     */
    public static function summary(array $checks): ?array
    {
        $groups = ['ok' => [], 'md' => [], 'size' => [], 'minimum' => []];
        foreach ($checks as $c) {
            $no = (int) $c['line']['line_no'];
            match ($c['status']) {
                self::OK, self::APPROVED => $groups['ok'][] = $no,
                self::BELOW, self::NO_PRICE, self::CBM_CALCULATED => $groups['md'][] = $no,
                self::NEEDS_SIZE => $groups['size'][] = $no,
                self::BELOW_MINIMUM => $groups['minimum'][] = $no,
                default => null,
            };
        }
        $n = static fn (int $k): string => $k . ' line' . ($k === 1 ? '' : 's');
        $which = static fn (array $nos): string => ' (line' . (count($nos) === 1 ? ' ' : 's ') . implode(', ', $nos) . ')';
        $parts = [];
        if ($groups['ok'] !== []) {
            $parts[] = $n(count($groups['ok'])) . ' OK';
        }
        if ($groups['md'] !== []) {
            $parts[] = $n(count($groups['md'])) . (count($groups['md']) === 1 ? ' needs' : ' need') . ' MD approval' . $which($groups['md']);
        }
        if ($groups['size'] !== []) {
            $parts[] = $n(count($groups['size'])) . (count($groups['size']) === 1 ? ' needs its' : ' need their') . ' piece size' . $which($groups['size']);
        }
        if ($groups['minimum'] !== []) {
            $parts[] = $n(count($groups['minimum'])) . ' below what NexaCrest can accept' . $which($groups['minimum']);
        }
        if ($parts === []) {
            return null;
        }
        $blocking = count($groups['md']) + count($groups['size']) + count($groups['minimum']);
        return ['text' => implode(' · ', $parts) . ($blocking > 0 ? ' — the Quotation waits for ' . ($blocking === 1 ? 'it.' : 'them.') : '.'), 'blocking' => $blocking > 0];
    }

    /**
     * D-273 (point 17): the totals row — goods value, CBM (from each line's unit and piece
     * size; lines whose size is not known are not counted) and containers of 8 CBM.
     *
     * @param list<array> $lines the order's lines
     * @param array<int, array> $checks forOrder()['lines'] (for the option thickness and weight per CBM)
     * @return array{amount: float, cbm: float, counted: int, uncounted: int, containers: int}
     */
    public static function totals(array $lines, array $checks): array
    {
        $out = ['amount' => 0.0, 'cbm' => 0.0, 'counted' => 0, 'uncounted' => 0, 'containers' => 0];
        foreach ($lines as $line) {
            if (($line['line_type'] ?? 'goods') !== 'goods') {
                continue;
            }
            $out['amount'] += (float) ($line['fob_value'] ?? 0);
            $qty = ($line['quantity'] ?? null) !== null && empty($line['quantity_is_tbc']) ? (float) $line['quantity'] : null;
            $ref = $checks[(int) $line['id']]['reference'] ?? null;
            [$l, $w, $t] = self::lineSize($line);
            if ($t === null && isset($ref['thickness_mm']) && $ref['thickness_mm'] !== null) {
                $t = (float) $ref['thickness_mm'] / 10;
            }
            $density = isset($ref['weight_t_per_cbm']) && $ref['weight_t_per_cbm'] !== null ? (float) $ref['weight_t_per_cbm'] : null;
            $per = LineUnits::cbmPerUnit($line['unit'] ?? null, $l, $w, $t, $density);
            if ($qty === null || $per === null) {
                $out['uncounted']++;
                continue;
            }
            $out['cbm'] += $qty * $per;
            $out['counted']++;
        }
        $out['amount'] = round($out['amount'], 2);
        $out['containers'] = LineUnits::containers($out['cbm']);
        $out['cbm'] = round($out['cbm'], 2);
        return $out;
    }

    /** Why the PI cannot be issued yet, or null when it can. */
    public static function piBlockReason(int $orderId): ?string
    {
        return self::documentBlockReason($orderId, 'PI');
    }

    /**
     * Owner decision D-245 P2: why the Quotation (QT) or the Proforma Invoice (PI)
     * cannot be generated yet — a line below its lowest price, below the minimum
     * price, or with no price set, not approved by the MD — or null when it can.
     */
    public static function documentBlockReason(int $orderId, string $typeCode): ?string
    {
        $first = self::forOrder($orderId)['blocking'][0] ?? null;
        if ($first === null) {
            return null;
        }
        $doc = $typeCode === 'QT' ? 'the Quotation' : 'the Proforma Invoice';
        $no = (int) $first['line']['line_no'];
        if ($first['status'] === self::NEEDS_SIZE && !empty($first['annexure_size'])) {
            return (string) $first['note']; // D-338 (1c): the same wording as when the line is saved
        }
        return match ($first['status']) {
            self::NEEDS_SIZE => "Line {$no} needs its piece size to check its price — " . lcfirst((string) $first['note']) . " Then generate {$doc} (order page → Products).",
            self::NO_PRICE => "Line {$no} has no price set for its product — the MD must approve it before {$doc} (order page → Products).",
            self::BELOW_MINIMUM => "Line {$no} is below the price NexaCrest can accept — raise it before {$doc} (order page → Products).",
            self::CBM_CALCULATED => "Line {$no} needs MD approval: " . (string) $first['cbm_reason'] . " — the MD must approve it before {$doc} (order page → Products).",
            default => "Line {$no} is below the lowest price for this order — raise it, or ask the MD to approve it, before {$doc} (order page → Products).",
        };
    }

    /** Owner decision D-245 P2: whether goods lines on this currency must be picked from Products (Admin › Pricing). */
    public static function productPickRequired(?string $currencyCode): bool
    {
        return strtoupper((string) $currencyCode) === 'USD' && PricingService::settings()['require_product_pick'];
    }

    /**
     * The refusal for a goods line typed by hand when picking from Products is required, else null.
     * SUI-005 (QA 13 Nov 2026): $postedProductId is the product id the form posted. When it names a
     * product that is not quotable (D-361: not configured, no active supplier, or Inactive — e.g.
     * changed after the page was opened), the refusal says so instead of "typed by hand".
     */
    public static function pickRefusal(?string $currencyCode, ?int $catalogProductId, string $lineType, mixed $postedProductId = null): ?string
    {
        if ($lineType !== 'goods' || $catalogProductId !== null || !self::productPickRequired($currencyCode)) {
            return null;
        }
        $posted = is_scalar($postedProductId) ? (int) $postedProductId : 0;
        $product = $posted > 0 ? ProductRepository::find($posted) : null;
        return $product !== null ? self::notQuotableMessage($product) : self::PICK_MESSAGE;
    }

    /** SUI-005: why a product picked on a line cannot be quoted now (D-361 plan rule 4). */
    public static function notQuotableMessage(array $product): string
    {
        $status = SupplierOffers::status($product);
        $why = $status['can_activate'] ? 'it is Inactive — ask the product manager to switch it Active.' : (string) $status['reason'];
        return '"' . $product['name'] . '" cannot be quoted yet: ' . $why . ' Pick another product from Products.';
    }

    public const PICK_MESSAGE = 'Pick this goods line from Products — on a USD order goods lines cannot be typed by hand (service and charge lines can). The MD can change this in Admin → Pricing.';

    /**
     * D-348 (12 Nov 2026, owner "go"): the specifications a goods line picked from Products
     * must have chosen — they change the price most, so the order form starts them on
     * "Choose…" instead of the base option. Matched by EXACT name ("Thickness",
     * "Size / format"); every other specification keeps its base option.
     * Node twin: REQUIRED_SPEC_NAMES in services/orderLinePricing.js.
     */
    public const REQUIRED_SPEC_NAMES = ['Thickness', 'Size / format'];

    /**
     * D-348: the refusal for a goods line picked from Products whose product offers a
     * "Thickness" and/or "Size / format" specification that is not chosen in its
     * selection, else null. Lines typed by hand and products without those specs pass.
     */
    public static function requiredSpecsRefusal(int $lineNo, ?int $catalogProductId, string $lineType, ?array $selection): ?string
    {
        if ($catalogProductId === null || $lineType !== 'goods') {
            return null;
        }
        $product = ProductRepository::find($catalogProductId);
        if ($product === null) {
            return null;
        }
        $missing = [];
        foreach (ProductSpecs::offered($product) as $s) {
            if (!in_array((string) $s['name'], self::REQUIRED_SPEC_NAMES, true)) {
                continue;
            }
            $chosen = $selection[(int) $s['id']] ?? null;
            $ids = array_map(static fn (array $o): int => (int) $o['id'], $s['options']);
            if ($chosen === null || !in_array((int) $chosen, $ids, true)) {
                $missing[] = 'the ' . $s['name'];
            }
        }
        if ($missing === []) {
            return null;
        }
        return 'Line ' . $lineNo . ': choose ' . implode(' and ', $missing) . ' — the price depends on ' . (count($missing) > 1 ? 'them' : 'it') . '.';
    }

    /**
     * Refuses a price below the product's minimum price before it is saved
     * (nobody, not even the MD, goes below it). Null when the price may be saved.
     */
    public static function saveRefusal(array $order, ?int $catalogProductId, string $lineType, ?string $unitPrice, bool $seesBuildup,
        ?array $selection = null, ?string $unit = null, ?array $priceRequest = null, array $size = [], ?int $annexureLineNo = null): ?string
    {
        if ($catalogProductId === null || $lineType !== 'goods') {
            return null;
        }
        $ctx = self::context($order);
        if (!$ctx['usd']) {
            return null;
        }
        $product = ProductRepository::find($catalogProductId);
        if ($product === null) {
            return null;
        }
        if ($selection !== null) {
            [, $errors] = ProductSpecs::normalize(ProductSpecs::offered($product), $selection);
            if ($errors !== []) {
                return implode(' ', $errors);
            }
        }
        // D-270 (point 25): any unit of the category — the old "50 mm and above: set the unit to CBM"
        // refusal is gone; the price is converted to the product's reference unit instead.
        if ($priceRequest !== null && !empty($priceRequest['figures'])) {
            $f = json_decode((string) $priceRequest['figures'], true);
            $f['minimum'] ??= $f['floor'] ?? 0;
            $f['unit'] ??= $priceRequest['unit'] ?? null;
        } else {
            $t = LineUnits::size($size['piece_thickness_cm'] ?? null);
            $f = self::liveFigures($product, $ctx, $selection, $t !== null ? $t * 10 : null);
        }
        if (isset($f['missing'])) {
            return null;
        }
        $conv = self::conversionFor(['unit' => $unit, 'catalog_product_id' => $catalogProductId,
            'spec_selection' => $selection !== null ? json_encode((object) $selection) : null] + $size, $f, $product);
        // A missing size is asked for beside the field — never called "too low", never sent to the MD.
        if ($conv['factor'] === null && !$conv['unconvertible']) {
            // D-338 (1c): a line "As per annexure" ($annexureLineNo) has no size to give.
            return $annexureLineNo !== null && self::missingPieceSize($conv)
                ? self::annexureSizeMessage($annexureLineNo, $unit)
                : (string) $conv['message'];
        }
        if ($unitPrice === null || $unitPrice === '' || $conv['factor'] === null) {
            return null; // no price yet, or a unit that cannot be converted (Set, Lot …): the MD approves it
        }
        $minimum = (float) $f['minimum'] * $conv['factor'];
        if ((float) $unitPrice >= $minimum - 0.0001) {
            return null;
        }
        $per = abs($conv['factor'] - 1.0) > 1e-9;
        return 'This price is below what NexaCrest can accept for ' . $product['name'] . ' — raise it.'
            . ($seesBuildup ? ' Minimum price: USD ' . number_format($minimum, 2) . ($per ? ' per ' . LineUnits::label($unit) . ' (USD ' . number_format((float) $f['minimum'], 2) . ' per ' . LineUnits::label((string) $f['unit']) . ')' : '')
                . '; to go lower, change the product\'s margin (Products → pricing).' : '');
    }

    /**
     * After a line is saved: a changed price voids its approval; a changed product
     * clears its fixed figures; a line now below its floor (or without a price for
     * its product) is sent to the MD for approval.
     */
    public static function afterSave(int $lineId, ?array $before, int $userId): void
    {
        $line = OrderProductRepository::find($lineId);
        if ($line === null) {
            return;
        }
        $pdo = Database::connection();
        $orderId = (int) $line['order_id'];
        // Owner decision D-374 (14 Nov 2026): a line remembers the pricing rate and the day its price was set,
        // until the approved Quotation fixes the prices. A new line (or one without a record yet) and a changed
        // price record today's rate; a copy keeps its original's (copied by duplicate()).
        $__priceSet = $line['unit_price'] !== null && ($before === null
            ? empty($line['priced_at'])
            : ($before['unit_price'] === null || abs((float) $before['unit_price'] - (float) $line['unit_price']) > 0.0001));
        if ($__priceSet) {
            $__order = OrderRepository::find($orderId);
            if ($__order !== null && !PriceLock::isFixed($__order)) {
                OrderProductRepository::setPricedRate($lineId, FxRateService::rate());
                // D-441: and the destination market, its % and margin in use (recorded like D-374; never read back for a calculation).
                $__ctx = self::lineContext($line, self::context($__order));
                $__p = !empty($line['catalog_product_id']) ? ProductRepository::find((int) $line['catalog_product_id']) : null;
                $__r = $__ctx['market'] === DestinationMarkets::STANDARD || $__p === null ? ['price_pct' => 0.0, 'margin_pct' => null]
                    : DestinationMarkets::rule($__ctx['market'], (int) $__p['id'], ProductSpecs::categoryIdFor($__p));
                OrderProductRepository::setMarket($lineId, $__ctx['market'], (float) $__r['price_pct'], $__r['margin_pct']);
                $line = OrderProductRepository::find($lineId) ?? $line;
            }
        }
        // Fresh-eyes review M4: a change of the line's options or unit is a different product for
        // pricing — like a product change it clears the fixed figures and voids the approval.
        $optionsChanged = $before !== null && self::approvalSelectionKey($before) !== self::approvalSelectionKey($line);
        if ($before !== null && ((int) ($before['catalog_product_id'] ?? 0) !== (int) ($line['catalog_product_id'] ?? 0) || $optionsChanged) && !empty($line['price_snapshot'])) {
            $pdo->prepare('UPDATE order_products SET price_snapshot = NULL WHERE id = :id')->execute(['id' => $lineId]);
            $line['price_snapshot'] = null;
        }
        if (!empty($line['price_approved_at']) && (!self::approvalHolds($line) || $optionsChanged)) {
            $pdo->prepare('UPDATE order_products SET price_approved_by = NULL, price_approved_at = NULL, price_approval_reason = NULL, price_approved_unit_price = NULL, price_approved_selection = NULL,
                                  price_approval_commission_zero = 0, price_approval_incentive_cut = NULL, price_approval_assoc_floor = NULL WHERE id = :id')->execute(['id' => $lineId]);
            AuditLogRepository::log($userId, 'LINE_PRICE_APPROVAL_VOIDED', 'order_products', $lineId, 'unit_price',
                number_format((float) $line['price_approved_unit_price'], 2, '.', ''), (string) $line['unit_price'],
                $optionsChanged && $line['unit_price'] !== null && abs((float) $line['unit_price'] - (float) $line['price_approved_unit_price']) < 0.005
                    ? "Order line {$line['line_no']}: the options or unit changed after the MD approved it — the approval no longer holds."
                    : "Order line {$line['line_no']}: the price changed after the MD approved it — the approval no longer holds.");
            $line = OrderProductRepository::find($lineId) ?? $line;
        }
        $order = OrderRepository::find($orderId);
        $check = self::checkLine($line, self::context($order ?? []));
        // D-270: a line still missing its size is asked for it on the page — not sent to the MD.
        if (in_array($check['status'], [self::BELOW, self::BELOW_MINIMUM, self::NO_PRICE, self::CBM_CALCULATED], true)) {
            self::requestApproval($orderId, $lineId, $userId, true);
        } elseif (!empty($line['price_approval_requested_at'])) {
            $pdo->prepare('UPDATE order_products SET price_approval_requested_at = NULL, price_approval_requested_by = NULL WHERE id = :id')->execute(['id' => $lineId]);
        }
    }

    /**
     * Sends a line to the MD for approval (in-app notification to everyone who
     * manages pricing). Null on success, else the reason it was not sent.
     */
    public static function requestApproval(int $orderId, int $lineId, int $userId, bool $automatic = false): ?string
    {
        $line = OrderProductRepository::find($lineId);
        $order = OrderRepository::find($orderId);
        if ($line === null || $order === null || (int) $line['order_id'] !== $orderId) {
            return 'Order line not found.';
        }
        $check = self::checkLine($line, self::context($order));
        if (!in_array($check['status'], self::APPROVABLE, true)) {
            return $check['status'] === self::BELOW_MINIMUM
                ? 'This price is below what NexaCrest can accept — raise it; the MD cannot approve it either.'
                : 'Line ' . (int) $line['line_no'] . ' does not need an approval.';
        }
        if (!empty($line['price_approval_requested_at']) && $automatic) {
            return null;
        }
        Database::connection()->prepare('UPDATE order_products SET price_approval_requested_at = NOW(), price_approval_requested_by = :u WHERE id = :id')
            ->execute(['u' => $userId, 'id' => $lineId]);
        $ref = (string) ($order['order_reference'] ?? "#{$orderId}");
        $message = "Order {$ref}, line {$line['line_no']} ({$line['description']}) needs your price approval: "
            . ($check['status'] === self::NO_PRICE ? 'its product has no price set.'
                : ($check['status'] === self::CBM_CALCULATED ? (string) $check['cbm_reason'] . '.' : 'it is below the lowest price for this order.'));
        foreach (PermissionRepository::usersWithPermission('manage_pricing') as $mdId) {
            NotificationRepository::create((int) $mdId, null, 'line_price_approval', $orderId, mb_substr($message, 0, 500)); // D-280: one e-mail per approval
        }
        AuditLogRepository::log($userId, 'LINE_PRICE_APPROVAL_REQUESTED', 'order_products', $lineId, null, null, $message);
        return null;
    }

    /**
     * What approving this line would mean, for the MD's approval screen.
     *
     * @return array<string,mixed>
     */
    public static function approvalView(int $orderId, int $lineId): ?array
    {
        $order = OrderRepository::find($orderId);
        $line = OrderProductRepository::find($lineId);
        if ($order === null || $line === null || (int) $line['order_id'] !== $orderId) {
            return null;
        }
        $ctx = self::context($order);
        $check = self::checkLine($line, $ctx);
        $view = ['order' => $order, 'line' => $line, 'ctx' => $ctx, 'check' => $check, 'effect' => null];
        $f = $check['figures'];
        if ($f !== null) {
            $price = (float) $line['unit_price'];
            $qty = $line['quantity'] !== null ? (float) $line['quantity'] : null;
            $reservePerUnit = (float) $f['reserve'];
            $cutPerUnit = min($reservePerUnit, max(0.0, (float) $f['staff_floor'] - $price));
            $assoc = null;
            if ($ctx['associate'] !== null && $ctx['level'] !== null) {
                // D-440 (26 Nov 2026): below the associate's lowest price the extra discount comes out of the associate's
                // commission on this line first (never below 0); only what the whole commission cannot cover comes out of
                // the team incentive, after what NexaCrest keeps above the staff floor at the associate's lowest price.
                $assocFloor = (float) $f['floor'];
                $atFloorUnit = ($ctx['level']['kind'] ?? 'pct') === 'pct' ? $assocFloor * (float) $ctx['level']['value'] / 100 : (float) $ctx['level']['value'];
                $extraUnit = max(0.0, $assocFloor - $price);
                $afterUnit = max(0.0, $atFloorUnit - $extraUnit);
                $leftover = max(0.0, $extraUnit - $atFloorUnit);
                $cushion = max(0.0, ($assocFloor - $atFloorUnit) - (float) $f['staff_floor']);
                $cutPerUnit = min($reservePerUnit, max(0.0, $leftover - $cushion));
                $assoc = [
                    'floor' => PricingEngine::round2($assocFloor),
                    'at_floor_unit' => round($atFloorUnit, 4), 'extra_unit' => round($extraUnit, 4), 'after_unit' => round($afterUnit, 4),
                    'at_floor_line' => $qty !== null ? PricingEngine::round2($atFloorUnit * $qty) : null,
                    'extra_line' => $qty !== null ? PricingEngine::round2(min($extraUnit, $atFloorUnit) * $qty) : null,
                    'after_line' => $qty !== null ? PricingEngine::round2($afterUnit * $qty) : null,
                ];
            }
            $view['effect'] = [
                'margin_pct' => $price > 0 ? round(($price - (float) $f['cost']) / $price * 100, 1) : null,
                'short_per_unit' => round(max(0.0, (float) $f['floor'] - $price), 2),
                'reserve_per_unit' => $reservePerUnit,
                'cut_per_unit' => round($cutPerUnit, 2),
                'qty' => $qty,
                'reserve_line' => $qty !== null ? round($reservePerUnit * $qty, 2) : null,
                'after_line' => $qty !== null ? round(($reservePerUnit - $cutPerUnit) * $qty, 2) : null,
                'cut_line' => $qty !== null ? round($cutPerUnit * $qty, 2) : null,
                'commission_zero' => false, // D-440: no longer 0 — see 'associate'
                'associate' => $assoc,
            ];
        }
        // D-441 (2 Dec 2026, mockup B6): a cheaper destination market whose range holds the asked price, and what the
        // price costs each person (the approval page is MD / ED only, so the purchase limit is shown here).
        if ($f !== null && $view['effect'] !== null) {
            $view['switch'] = self::switchCandidate($line, $ctx, (float) $line['unit_price']);
            $view['loss'] = self::lossBox($view, $f);
        }
        return $view;
    }

    /**
     * D-441: the highest of the cheaper destination markets whose lowest price is at or below the asked price (and above
     * its minimum), or null. Switching to it prices the line from that market.
     *
     * @return array<string,mixed>|null
     */
    public static function switchCandidate(array $line, array $ctx, float $price): ?array
    {
        $product = !empty($line['catalog_product_id']) ? ProductRepository::find((int) $line['catalog_product_id']) : null;
        if ($product === null) {
            return null;
        }
        $markets = DestinationMarkets::markets();
        $current = (string) (self::lineContext($line, $ctx)['market'] ?? DestinationMarkets::STANDARD);
        $sort = (int) ($markets[$current]['sort_order'] ?? 0);
        $t = self::lineSize($line)[2];
        foreach ($markets as $code => $m) { // highest first
            if ((int) $m['sort_order'] >= $sort || ($code === 'value' && !empty($ctx['value_hold']))) { // D-443: no switch to Value without secure terms
                continue;
            }
            $f = self::liveFigures($product, ['market' => $code] + $ctx, self::lineSelection($line), $t !== null ? $t * 10 : null);
            if (isset($f['missing'])) {
                return null;
            }
            if ($price + 0.000001 >= (float) $f['floor'] && $price + 0.000001 >= (float) $f['minimum']) {
                return ['code' => $code, 'name' => (string) $m['name'], 'pct' => (float) $f['market_pct'], 'margin_pct' => $f['market_margin_pct'],
                    'floor' => (float) $f['floor'], 'quote' => (float) $f['quote'], 'minimum' => (float) $f['minimum']];
            }
        }
        return null;
    }

    /**
     * D-441 (point 4): "If you approve this price" — commission, team-incentive reserve, company profit and the purchase
     * limit at the normal price and at the asked price (with the switch when there is one), per line, USD; limit ₹ per unit.
     *
     * @return array<string,mixed>
     */
    private static function lossBox(array $view, array $f): array
    {
        $line = $view['line'];
        $ctx = $view['ctx'];
        $e = $view['effect'];
        $qty = $line['quantity'] !== null ? (float) $line['quantity'] : 1.0;
        $price = (float) $line['unit_price'];
        $normal = (float) $f['quote'];
        $sw = $view['switch'] ?? null;
        $rate = $ctx['level'] !== null && ($ctx['level']['kind'] ?? 'pct') === 'pct' ? (float) $ctx['level']['value'] : null;
        $commNormal = $rate !== null ? $normal * $rate / 100 * $qty : 0.0;
        $commAsked = $rate === null ? 0.0 : ($sw !== null ? $price * $rate / 100 * $qty : (float) ($e['associate']['after_line'] ?? 0.0));
        $reserveNormal = (float) ($e['reserve_line'] ?? $e['reserve_per_unit'] * $qty);
        $reserveAsked = $sw !== null ? $reserveNormal : (float) ($e['after_line'] ?? ($e['reserve_per_unit'] - $e['cut_per_unit']) * $qty);
        $cost = (float) $f['cost'];
        $profit = static fn (float $p, float $comm, float $res): float => ($p - $cost) * $qty - $comm - $res;
        $margin = $sw !== null ? ($sw['margin_pct'] ?? (float) $f['margin_pct']) : ($f['market_margin_pct'] ?? (float) $f['margin_pct']);
        $fx = (float) ($f['fx_rate'] ?? 0);
        $other = $fx > 0 && ($f['supplier_inr'] ?? null) !== null ? $cost - (float) $f['supplier_inr'] / $fx : 0.0; // a worked-out per-CBM price has no supplier_inr (as Node)
        $limitInr = $fx > 0 ? max(0.0, ($price * (1 - (float) $margin / 100) - $other) * $fx) : null;
        return [
            'normal_price' => $normal, 'asked_price' => $price, 'switched' => $sw !== null, 'qty' => $qty,
            'commission' => $rate !== null ? [PricingEngine::round2($commNormal), PricingEngine::round2($commAsked)] : null,
            'reserve' => [PricingEngine::round2($reserveNormal), PricingEngine::round2($reserveAsked)],
            'profit' => [PricingEngine::round2($profit($normal, $commNormal, $reserveNormal)), PricingEngine::round2($profit($price, $commAsked, $reserveAsked))],
            'supplier_inr' => ($f['supplier_inr'] ?? null) !== null ? (float) $f['supplier_inr'] : null,
            'limit_inr' => $limitInr !== null ? PricingEngine::round2($limitInr) : null, 'limit_margin' => (float) $margin,
            // D-493 (owner 4 Dec 2026): the margin at each price, and — in a market priced above Standard — how much of
            // that market's uplift (its price − the Standard price, per unit) the asked price gives up.
            'margin' => [DestinationMarkets::marginAt($cost, $normal), DestinationMarkets::marginAt($cost, $price)],
            'uplift' => (float) ($f['market_pct'] ?? 0) > 0 && ($f['standard_quote'] ?? null) !== null && $normal > (float) $f['standard_quote']
                ? ['market' => DestinationMarkets::name((string) ($f['market'] ?? '')), 'per_unit' => PricingEngine::round2($normal - (float) $f['standard_quote']),
                    'given_up' => PricingEngine::round2(min(max(0.0, $normal - $price), $normal - (float) $f['standard_quote']))]
                : null,
        ];
    }

    /**
     * D-441 point 7(b): the purchase price limit of an order line — the highest supplier price (₹ per unit of the line)
     * that keeps the line's market margin at its price: (price × (1 − margin) − other costs) × pricing rate. Null when the
     * line has no product price to work it out from.
     */
    public static function purchaseLimitInr(int $lineId): ?float
    {
        $line = OrderProductRepository::find($lineId);
        $order = $line !== null ? OrderRepository::find((int) $line['order_id']) : null;
        if ($line === null || $order === null || $line['unit_price'] === null || empty($line['catalog_product_id'])) {
            return null;
        }
        $product = ProductRepository::find((int) $line['catalog_product_id']);
        if ($product === null) {
            return null;
        }
        $t = self::lineSize($line)[2];
        $f = self::liveFigures($product, self::lineContext($line, self::context($order)), self::lineSelection($line), $t !== null ? $t * 10 : null);
        $fx = (float) ($f['fx_rate'] ?? 0);
        if (isset($f['missing']) || $fx <= 0 || $f['supplier_inr'] === null) {
            return null;
        }
        $margin = $f['market_margin_pct'] ?? (float) $f['margin_pct'];
        $other = (float) $f['cost'] - (float) $f['supplier_inr'] / $fx;
        return PricingEngine::round2(max(0.0, ((float) $line['unit_price'] * (1 - (float) $margin / 100) - $other) * $fx));
    }

    /**
     * D-441 (point 3): the approver switches a line to a cheaper destination market whose range holds its price; the
     * line is then priced from that market (order_products.market_choice) and needs no approval. Null on success.
     */
    public static function switchMarket(int $orderId, int $lineId, int $userId, string $market, string $reason): ?string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            return 'Give a reason of at least 10 characters for switching the market.';
        }
        $view = self::approvalView($orderId, $lineId);
        if ($view === null) {
            return 'Order line not found.';
        }
        $sw = $view['switch'] ?? null;
        if ($sw === null || $sw['code'] !== $market) {
            return 'No cheaper destination market holds this price — approve it below the lowest price instead, or raise the price.';
        }
        $line = $view['line'];
        Database::connection()->prepare('UPDATE order_products SET market_choice = :m, price_approval_requested_at = NULL, price_approval_requested_by = NULL WHERE id = :id')
            ->execute(['m' => $market, 'id' => $lineId]);
        OrderProductRepository::setMarket($lineId, $market, (float) $sw['pct'], $sw['margin_pct']);
        AuditLogRepository::log($userId, 'LINE_MARKET_SWITCHED', 'order_products', $lineId, 'market_choice',
            DestinationMarkets::name((string) (self::lineContext($line, $view['ctx'])['market'] ?? 'standard')), $sw['name'],
            'Order line ' . (int) $line['line_no'] . ': USD ' . number_format((float) $line['unit_price'], 2) . ' priced from the ' . $sw['name'] . ' market — reason: ' . $reason);
        return null;
    }

    /** The MD approves a line's price. Null on success, else the refusal text. */
    public static function approve(int $orderId, int $lineId, int $userId, string $reason): ?string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            return 'Give a reason of at least 10 characters for approving this price.';
        }
        if (mb_strlen($reason) > 500) {
            return 'Keep the reason under 500 characters.';
        }
        $view = self::approvalView($orderId, $lineId);
        if ($view === null) {
            return 'Order line not found.';
        }
        $line = $view['line'];
        $status = $view['check']['status'];
        $no = (int) $line['line_no'];
        if ($status === self::BELOW_MINIMUM) {
            $f = $view['check']['figures'];
            AuditLogRepository::log($userId, 'LINE_PRICE_APPROVAL_REFUSED', 'order_products', $lineId, 'unit_price', null, (string) $line['unit_price'],
                "Order line {$no}: USD " . number_format((float) $line['unit_price'], 2) . ' is below the minimum price USD ' . number_format((float) $f['minimum'], 2) . ' — not approvable.');
            return "Line {$no}: USD " . number_format((float) $line['unit_price'], 2) . ' is below the minimum price USD ' . number_format((float) $f['minimum'], 2)
                . ' — nobody can approve it, not even the MD. To sell lower, change the product\'s margin (Products → pricing; logged).';
        }
        if ($status === self::NEEDS_SIZE) {
            return !empty($view['check']['annexure_size'])
                ? (string) $view['check']['note'] // D-338 (1c): the same wording everywhere
                : "Line {$no} needs its piece size first — " . lcfirst((string) $view['check']['note']);
        }
        if (!in_array($status, self::APPROVABLE, true)) {
            return "Line {$no} does not need an approval.";
        }
        if ((int) ($line['price_set_by'] ?? 0) === $userId && !MakerCheckerGuard::selfApprovalAllowed('price_discount', $userId)) {
            return 'You set this price yourself — Admin → Self-approval rules do not let your role approve its own price.';
        }
        $effect = $view['effect'];
        Database::connection()->prepare(
            'UPDATE order_products SET price_approved_by = :u, price_approved_at = NOW(), price_approval_reason = :r, price_approved_unit_price = :p, price_approved_selection = :sel,
                    price_approval_commission_zero = :cz, price_approval_incentive_cut = :ic, price_approval_assoc_floor = :af, price_approval_requested_at = NULL, price_approval_requested_by = NULL
             WHERE id = :id'
        )->execute([
            'u' => $userId, 'r' => $reason, 'p' => number_format((float) $line['unit_price'], 2, '.', ''), 'sel' => self::approvalSelectionKey($line),
            'cz' => ($effect['commission_zero'] ?? false) ? 1 : 0,
            'ic' => isset($effect['cut_line']) ? number_format((float) $effect['cut_line'], 2, '.', '') : null,
            'af' => isset($effect['associate']['floor']) ? number_format((float) $effect['associate']['floor'], 4, '.', '') : null, // D-440
            'id' => $lineId,
        ]);
        $what = $status === self::NO_PRICE ? 'no price set for its product'
            : ($status === self::CBM_CALCULATED ? 'USD ' . number_format((float) $line['unit_price'], 2) . ' — ' . (string) $view['check']['cbm_reason']
                : 'USD ' . number_format((float) $line['unit_price'], 2) . ' below the floor USD ' . number_format((float) $view['check']['figures']['floor'], 2));
        AuditLogRepository::log($userId, 'LINE_PRICE_APPROVED', 'order_products', $lineId, 'unit_price', null, (string) $line['unit_price'],
            "Order line {$no}: {$what} — reason: {$reason}");
        if ((int) ($line['price_set_by'] ?? 0) === $userId) {
            AuditLogRepository::log($userId, 'LINE_PRICE_SELF_APPROVED', 'order_products', $lineId, null, null, 'Self-approval allowed by Admin → Self-approval rules (price_discount).');
        }
        return null;
    }

    /**
     * Owner decision D-342: a price lowered (or a line added) by a "Products & prices" amendment
     * was approved by the MD with the amendment — recorded on the line as the MD's approval.
     */
    public static function approveByAmendment(int $lineId, int $mdUserId, string $reason): void
    {
        $line = OrderProductRepository::find($lineId);
        if ($line === null) {
            return;
        }
        // The same effect on commission and incentive as the MD's own line approval (approve()).
        $effect = self::approvalView((int) $line['order_id'], $lineId)['effect'] ?? null;
        Database::connection()->prepare(
            'UPDATE order_products SET price_approved_by = :u, price_approved_at = NOW(), price_approval_reason = :r, price_approved_unit_price = :p, price_approved_selection = :sel,
                    price_approval_commission_zero = :cz, price_approval_incentive_cut = :ic, price_approval_assoc_floor = :af, price_approval_requested_at = NULL, price_approval_requested_by = NULL
             WHERE id = :id'
        )->execute([
            'u' => $mdUserId, 'r' => mb_substr($reason, 0, 500), 'p' => number_format((float) $line['unit_price'], 2, '.', ''),
            'sel' => self::approvalSelectionKey($line),
            'cz' => ($effect['commission_zero'] ?? false) ? 1 : 0,
            'ic' => isset($effect['cut_line']) ? number_format((float) $effect['cut_line'], 2, '.', '') : null,
            'af' => isset($effect['associate']['floor']) ? number_format((float) $effect['associate']['floor'], 4, '.', '') : null, // D-440
            'id' => $lineId,
        ]);
        AuditLogRepository::log($mdUserId, 'LINE_PRICE_APPROVED', 'order_products', $lineId, 'unit_price', null, (string) $line['unit_price'],
            'Order line ' . (int) $line['line_no'] . ': ' . $reason);
    }

    /** The MD refuses a line's price: the request is closed and whoever asked is told why. Null on success. */
    public static function refuse(int $orderId, int $lineId, int $userId, string $reason): ?string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            return 'Give a reason of at least 10 characters for refusing this price.';
        }
        $view = self::approvalView($orderId, $lineId);
        if ($view === null) {
            return 'Order line not found.';
        }
        $line = $view['line'];
        Database::connection()->prepare('UPDATE order_products SET price_approval_requested_at = NULL, price_approval_requested_by = NULL WHERE id = :id')->execute(['id' => $lineId]);
        $message = 'Order ' . ($view['order']['order_reference'] ?? "#{$orderId}") . ', line ' . (int) $line['line_no'] . ': the MD refused USD '
            . number_format((float) $line['unit_price'], 2) . ' — ' . $reason . ' Raise the price; the Proforma Invoice waits for it.';
        if (!empty($line['price_approval_requested_by']) && (int) $line['price_approval_requested_by'] !== $userId) {
            NotificationRepository::createInAppOnly((int) $line['price_approval_requested_by'], 'line_price_refused', $orderId, mb_substr($message, 0, 500));
        }
        AuditLogRepository::log($userId, 'LINE_PRICE_APPROVAL_REFUSED', 'order_products', $lineId, 'unit_price', null, (string) $line['unit_price'], $message);
        return null;
    }

    /**
     * Fixes the figures on every checked line that has none yet — called when the
     * PI is issued. Lines keep them until their product changes.
     */
    public static function snapshotForPi(int $orderId): void
    {
        // D-245 P3: the associate's commission level is fixed on the order with the PI, first,
        // so the line figures fixed below use that same level.
        AssociateCommission::fixLevelAtPi($orderId);
        self::snapshotLines($orderId);
    }

    /**
     * Owner decision D-342: fixes the figures on every checked line that has none yet —
     * when the first Quotation is approved (at the rate fixed then), again when the PI is
     * issued, and for a line an activated amendment adds.
     */
    public static function snapshotLines(int $orderId): void
    {
        $order = OrderRepository::find($orderId);
        if ($order === null) {
            return;
        }
        $ctx = self::context($order);
        $stmt = Database::connection()->prepare('UPDATE order_products SET price_snapshot = :s WHERE id = :id AND price_snapshot IS NULL');
        foreach (OrderProductRepository::forOrder($orderId) as $line) {
            if (!empty($line['price_snapshot']) || self::scope($line, $ctx) !== null) {
                continue;
            }
            $product = ProductRepository::find((int) $line['catalog_product_id']);
            if ($product === null) {
                continue;
            }
            // D-255: a line from a price request fixes the request's prices; else the line's options.
            $t = self::lineSize($line)[2];
            $f = self::priceRequestFigures($line) ?? self::liveFigures($product, $ctx, self::lineSelection($line), $t !== null ? $t * 10 : null);
            if (isset($f['missing'])) {
                continue;
            }
            $f['fixed_at'] = date('Y-m-d H:i:s');
            $stmt->execute(['s' => json_encode($f, JSON_PRESERVE_ZERO_FRACTION), 'id' => (int) $line['id']]);
        }
    }

    /**
     * The quote price and floor of every picker product, per seller ("staff" and
     * "L<level id>" for each active level) — what the browser fills in. Only for
     * people who may see selling prices.
     *
     * @return array<int, array<string, array{0: float, 1: float}>>
     */
    public static function pickerPrices(array $pickerProducts): array
    {
        $levels = PricingRepository::levels(true);
        $out = [];
        foreach ($pickerProducts as $pp) {
            $product = ProductRepository::find((int) $pp['id']);
            if ($product === null) {
                continue;
            }
            $p = PricingService::forProduct($product, $levels);
            if ($p['build'] === null) {
                continue;
            }
            $prices = ['staff' => [$p['build']['staff_quote'], $p['build']['staff_floor']]];
            foreach ($p['levels'] as $l) {
                $prices['L' . $l['id']] = [$l['quote'], $l['floor']];
            }
            $out[(int) $pp['id']] = $prices;
        }
        return $out;
    }

    /**
     * D-255: each picker product's specifications and options — names only (no values,
     * no cost), and whether an option is priced per CBM — for the order form's option selects.
     *
     * @return array<int, list<array{id:int, name:string, options: list<array{id:int, name:string, base:bool, cbm:bool}>}>>
     */
    public static function pickerSpecs(array $pickerProducts): array
    {
        $cbmFrom = PricingService::settings()['cbm_from_mm'];
        $out = [];
        foreach ($pickerProducts as $pp) {
            $product = ProductRepository::find((int) $pp['id']);
            if ($product === null) {
                continue;
            }
            $from = (int) ($product['cbm_from_mm'] ?? 0) > 0 ? (int) $product['cbm_from_mm'] : $cbmFrom;
            $specs = [];
            foreach (ProductSpecs::offered($product) as $s) {
                // D-357: 'finish' — the Surface finish (names from Settings › Lists); a picked line takes its finish from it.
                $specs[] = ['id' => $s['id'], 'name' => $s['name'], 'thickness' => $s['kind'] === 'thickness', 'finish' => ($s['list_key'] ?? null) === SurfaceFinishList::LIST_KEY, 'cbm_from' => $from, 'options' => array_map(static fn (array $o): array => [
                    'id' => $o['id'], 'name' => $o['name'], 'base' => $o['is_base'],
                    'cbm' => $s['kind'] === 'thickness' && ($o['change_type'] === 'cbm' || ($o['thickness_mm'] !== null && $o['thickness_mm'] >= $from)),
                    'mm' => $s['kind'] === 'thickness' ? $o['thickness_mm'] : null,
                ], $s['options'])];
            }
            if ($specs !== []) {
                $out[(int) $pp['id']] = $specs;
            }
        }
        return $out;
    }

    /**
     * For the New Order form: each client's seller key ("staff" or "L<level id>").
     *
     * @return array<int, string>
     */
    public static function clientKeys(array $clients): array
    {
        $byAssociate = [];
        $out = [];
        foreach ($clients as $c) {
            $key = 'staff';
            if (!empty($c['associate_id'])) {
                $aid = (int) $c['associate_id'];
                if (!array_key_exists($aid, $byAssociate)) {
                    $associate = AssociateRepository::find($aid);
                    $byAssociate[$aid] = 'staff';
                    if ($associate !== null) {
                        [$level] = self::levelForAssociate($associate, null);
                        $byAssociate[$aid] = $level !== null ? 'L' . (int) $level['id'] : 'staff';
                    }
                }
                $key = $byAssociate[$aid];
            }
            $out[(int) $c['id']] = $key;
        }
        return $out;
    }
}
