<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;

/**
 * Owner decision D-215 (5a): product categories with their own attributes.
 * The system category "Natural Stone" is today's products — its attributes
 * are the order line's existing Dimensions and Finish, so stone lines print
 * word for word as before. Another category's attribute values are kept on
 * the order line (order_products.attribute_values, JSON label => value).
 * Port: productCategoryRepository.js.
 */
final class ProductCategoryRepository
{
    public const MAX_ATTRIBUTES = 6;

    /** @return list<array<string,mixed>> every category with its attribute labels, the system one first */
    public static function all(bool $activeOnly = false): array
    {
        $rows = Database::connection()->query(
            'SELECT * FROM product_categories' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY is_system DESC, sort_order, name'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['attributes'] = self::attributeLabels((int) $row['id']);
        }
        return $rows;
    }

    /**
     * D-435 (owner 26 Nov 2026): the settings a sub-category takes from its main category when it does not set its own,
     * and the price settings that then fall back to the category's brand (empty = the company setting).
     */
    public const INHERITED = ['default_unit', 'allowed_units', 'default_hs_code', 'packing_type', 'quality_documents', 'tc_clause_set',
        'weight_t_per_cbm', 'insurance_rate_pct', 'insurance_cover_wording', 'thick_k_factor', 'container_cbm', 'container_max_t',
        'margin_pct', 'other_cost_pct', 'buffer_pct'];
    public const BRAND_PRICING = ['margin_pct', 'other_cost_pct', 'buffer_pct'];

    /** The category as it is stored (a sub-category's own values only). */
    public static function findOwn(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM product_categories WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['attributes'] = self::attributeLabels($id);
        return $row;
    }

    /**
     * The category every reader uses (order lines, documents, pricing, specifications): a sub-category's own values,
     * else its main category's (D-435); a price setting still empty then follows the category's brand (D-435), else the
     * company setting as before. A main category with no brand and no sub-categories reads exactly as before.
     */
    public static function find(int $id): ?array
    {
        $row = self::findOwn($id);
        if ($row === null) {
            return null;
        }
        $row['main_category_id'] = (int) $row['id'];
        $row['main_category_name'] = (string) $row['name'];
        if (!empty($row['parent_id'])) {
            $main = self::findOwn((int) $row['parent_id']);
            if ($main !== null) {
                foreach (self::INHERITED as $k) {
                    if (!array_key_exists($k, $row) || $row[$k] === null || $row[$k] === '') {
                        $row[$k] = $main[$k] ?? null;
                    }
                }
                if ($row['attributes'] === []) {
                    $row['attributes'] = $main['attributes'];
                }
                $row['brand_id'] = $main['brand_id'] ?? null;
                $row['main_category_id'] = (int) $main['id'];
                $row['main_category_name'] = (string) $main['name'];
                $row['parent_is_system'] = (int) ($main['is_system'] ?? 0);
            }
        }
        if (!empty($row['brand_id'])) {
            $brand = \App\Repositories\AssociateBrandRepository::settings((int) $row['brand_id']);
            foreach (self::BRAND_PRICING as $k) {
                if (($row[$k] ?? null) === null || $row[$k] === '') {
                    $v = $brand['pricing_' . $k] ?? null;
                    if ($v !== null && $v !== '') {
                        $row[$k] = $v;
                        $row[$k . '_from_brand'] = true;
                    }
                }
            }
        }
        return $row;
    }

    /** "Natural Stones › Granite" (or just the name for a main category). */
    public static function displayName(?array $category): string
    {
        if ($category === null) {
            return '';
        }
        $main = (string) ($category['main_category_name'] ?? '');
        return $main !== '' && $main !== (string) $category['name'] ? $main . ' › ' . $category['name'] : (string) $category['name'];
    }

    /**
     * D-435: the category tree — each main category followed by its sub-categories, with its brand id and name.
     * $brandScope: a brand manager's brand (their brand + company-wide main categories); null = every category.
     *
     * @return list<array<string,mixed>> rows with 'level' (1 = main, 2 = sub), 'brand_name', 'main_category_name'
     */
    public static function tree(bool $activeOnly = false, ?int $brandScope = null): array
    {
        $rows = self::all($activeOnly);
        $brands = [];
        foreach (\App\Repositories\AssociateBrandRepository::allUnscoped() as $b) {
            $brands[(int) $b['id']] = (string) $b['name'];
        }
        $mains = array_values(array_filter($rows, static fn (array $r): bool => empty($r['parent_id'])));
        $out = [];
        foreach ($mains as $m) {
            $brandId = !empty($m['brand_id']) ? (int) $m['brand_id'] : null;
            if ($brandScope !== null && $brandId !== null && $brandId !== $brandScope) {
                continue;
            }
            $m['level'] = 1;
            $m['brand_name'] = $brandId !== null ? ($brands[$brandId] ?? '') : '';
            $m['main_category_name'] = (string) $m['name'];
            $out[] = $m;
            foreach ($rows as $r) {
                if ((int) ($r['parent_id'] ?? 0) === (int) $m['id']) {
                    $r['level'] = 2;
                    $r['brand_id'] = $brandId;
                    $r['brand_name'] = $m['brand_name'];
                    $r['main_category_name'] = (string) $m['name'];
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /**
     * D-435: the categories a product may be put in — every active one, or for a brand manager only their brand's
     * (a product in a company-wide category would be view-only for them).
     *
     * @return list<array<string,mixed>> tree rows (level, brand_name, main_category_name)
     */
    public static function pickable(?int $brandScope): array
    {
        return array_values(array_filter(self::tree(true, $brandScope), static fn (array $c): bool => $brandScope === null || (int) ($c['brand_id'] ?? 0) === $brandScope));
    }

    /**
     * D-491 (owner 4 Dec 2026, mockups 2026-12-04-d490-category-brand "approve and go ahead"): a category drop-down
     * grouped by brand — each brand's main categories with their sub-categories indented, company-wide ones last.
     * $rows: tree rows (or rows with 'id', 'name' = the text to show, 'level', 'brand_name'); $textKey picks the text.
     *
     * @return list<array{label:string, brand:string, options:list<array{id:int, text:string, brand:string}>}>
     */
    public static function optionGroups(array $rows, ?string $textKey = null): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $brand = (string) ($r['brand_name'] ?? '');
            $text = $textKey !== null ? (string) $r[$textKey] : self::displayName($r);
            $sub = (int) ($r['level'] ?? (empty($r['parent_id']) ? 1 : 2)) === 2;
            $groups[$brand][] = ['id' => (int) $r['id'], 'text' => ($sub ? str_repeat("\u{00A0}", 4) : '') . $text, 'brand' => $brand];
        }
        $out = [];
        foreach ($groups as $brand => $options) {
            if ((string) $brand !== '') {
                $out[] = ['label' => (string) $brand, 'brand' => (string) $brand, 'options' => $options];
            }
        }
        if (isset($groups[''])) {
            $out[] = ['label' => 'Company-wide (no brand)', 'brand' => '', 'options' => $groups['']];
        }
        return $out;
    }

    /**
     * D-435 / D-492: the categories a product may be put in (a brand manager: their brand's), plus the one it is in
     * now (its tree row, so its brand shows even outside the person's brand). 'name' = the display name.
     *
     * @return list<array<string,mixed>>
     */
    public static function choicesFor(?int $currentId): array
    {
        $list = self::pickable(\App\Services\AssociateBrands::userBrandId());
        foreach ($list as &$c) {
            $c['name'] = self::displayName($c);
        }
        unset($c);
        if ($currentId !== null && !in_array($currentId, array_map('intval', array_column($list, 'id')), true)) {
            foreach (self::tree() as $cur) {
                if ((int) $cur['id'] === $currentId) {
                    $cur['name'] = self::displayName($cur);
                    array_unshift($list, $cur);
                    break;
                }
            }
        }
        return $list;
    }

    /**
     * D-495: a category's brand (a sub-category follows its main category) — id (null = company-wide) and name ('' = company-wide).
     *
     * @return array{id: ?int, name: string}
     */
    public static function brandOf(?int $categoryId): array
    {
        foreach ($categoryId !== null ? self::tree() : [] as $c) {
            if ((int) $c['id'] === $categoryId) {
                return ['id' => !empty($c['brand_id']) ? (int) $c['brand_id'] : null, 'name' => (string) ($c['brand_name'] ?? '')];
            }
        }
        return ['id' => null, 'name' => ''];
    }

    /** D-495: how a brand is named in a message ('' = company-wide). */
    public static function brandLabel(string $name): string
    {
        return $name !== '' ? $name : 'company-wide (no brand)';
    }

    /** D-491: the brand line under a category drop-down for the chosen category id (null / unknown = none chosen yet). */
    public static function brandLine(array $groups, int|string|null $selected): string
    {
        foreach ($groups as $g) {
            foreach ($g['options'] as $o) {
                if ($selected !== null && $selected !== '' && (int) $selected === (int) $o['id']) {
                    return $o['brand'] === '' ? 'Brand: none — a company-wide category.' : 'Brand: ' . $o['brand'] . ' (from the category)';
                }
            }
        }
        return 'Brand: follows the category you choose.';
    }

    /** D-435: the category ids a brand manager / a brand's associate may use (their brand + company-wide); null = all. */
    public static function idsForBrand(?int $brandId): ?array
    {
        if ($brandId === null) {
            return null;
        }
        return array_map(static fn (array $r): int => (int) $r['id'], self::tree(false, $brandId));
    }

    /** @return list<string> */
    public static function attributeLabels(int $categoryId): array
    {
        $stmt = Database::connection()->prepare('SELECT label FROM product_category_attributes WHERE category_id = :c ORDER BY sort_order, id');
        $stmt->execute(['c' => $categoryId]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function nameTaken(string $name, ?int $exceptId = null): bool
    {
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM product_categories WHERE name = :n AND id <> :id');
        $stmt->execute(['n' => $name, 'id' => $exceptId ?? 0]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** @param list<string> $labels */
    public static function create(string $name, array $labels, int $userId, ?int $parentId = null, ?int $brandId = null): int
    {
        return (int) Database::transaction(static function () use ($name, $labels, $userId, $parentId, $brandId): int {
            $pdo = Database::connection();
            // D-435: a sub-category carries its main category's brand.
            if ($parentId !== null) {
                $main = self::findOwn($parentId);
                $brandId = $main !== null && !empty($main['brand_id']) ? (int) $main['brand_id'] : null;
            }
            $pdo->prepare('INSERT INTO product_categories (name, is_system, is_active, sort_order, created_by, parent_id, brand_id) VALUES (:n, 0, 1, 10, :u, :p, :b)')
                ->execute(['n' => $name, 'u' => $userId, 'p' => $parentId, 'b' => $brandId]);
            $id = (int) $pdo->lastInsertId();
            self::writeLabels($id, $labels);
            return $id;
        });
    }

    /** D-435: a main category's brand (empty = company-wide); its sub-categories follow. */
    public static function setBrand(int $mainId, ?int $brandId): void
    {
        Database::connection()->prepare('UPDATE product_categories SET brand_id = :b WHERE id = :id OR parent_id = :id2')
            ->execute(['b' => $brandId, 'id' => $mainId, 'id2' => $mainId]);
    }

    /** @return list<array<string,mixed>> a main category's sub-categories */
    public static function children(int $mainId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM product_categories WHERE parent_id = :p ORDER BY sort_order, name');
        $stmt->execute(['p' => $mainId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<string> $labels */
    public static function update(int $id, string $name, array $labels, bool $active): void
    {
        Database::transaction(static function () use ($id, $name, $labels, $active): void {
            Database::connection()->prepare('UPDATE product_categories SET name = :n, is_active = :a WHERE id = :id AND is_system = 0')
                ->execute(['n' => $name, 'a' => $active ? 1 : 0, 'id' => $id]);
            Database::connection()->prepare('DELETE FROM product_category_attributes WHERE category_id = :id')->execute(['id' => $id]);
            self::writeLabels($id, $labels);
        });
    }

    /** @param list<string> $labels */
    private static function writeLabels(int $categoryId, array $labels): void
    {
        $insert = Database::connection()->prepare('INSERT INTO product_category_attributes (category_id, label, sort_order) VALUES (:c, :l, :s)');
        foreach (array_values($labels) as $i => $label) {
            $insert->execute(['c' => $categoryId, 'l' => $label, 's' => $i + 1]);
        }
    }

    /** @return array{0: list<string>, 1: ?string} the attribute labels, or the error */
    public static function parseLabels(array $raw): array
    {
        $labels = [];
        foreach ($raw as $value) {
            $label = trim((string) $value);
            if ($label === '') {
                continue;
            }
            if (mb_strlen($label) > 60) {
                return [[], "Attribute names can be at most 60 characters (\"{$label}\")."];
            }
            if (in_array(mb_strtolower($label), array_map('mb_strtolower', $labels), true)) {
                return [[], "\"{$label}\" is listed twice — each attribute once."];
            }
            $labels[] = $label;
        }
        if ($labels === []) {
            return [[], 'Give the category at least one attribute (e.g. Size, Grade, Colour).'];
        }
        if (count($labels) > self::MAX_ATTRIBUTES) {
            return [[], 'A category can have at most ' . self::MAX_ATTRIBUTES . ' attributes.'];
        }
        return [$labels, null];
    }

    /**
     * Owner decision D-257 Phase 0B (5 Nov 2026): the T&C clause sets a
     * category can name. Since Phase 1 the documents print a clause tagged
     * with a set only for orders whose categories use it (Natural Stone =
     * today's stone clauses); see TermsClauseRepository::inClauseSets().
     */
    public const TC_CLAUSE_SETS = [
        'natural_stone' => 'Natural stone clauses (today\'s)',
        'general_goods' => 'General goods clauses',
        'engineering'   => 'Engineering goods clauses',
    ];
    public const MAX_QUALITY_DOCUMENTS = 10;

    /** @return list<string> the units a category allows (upper case); [] = any unit */
    public static function allowedUnits(?array $category): array
    {
        $raw = trim((string) ($category['allowed_units'] ?? ''));
        return $raw === '' ? [] : array_values(array_filter(array_map(static fn ($u) => strtoupper(trim($u)), explode(',', $raw)), static fn ($u) => $u !== ''));
    }

    /** @return list<string> the quality documents a category asks for on an order; [] = none */
    public static function qualityDocuments(?array $category): array
    {
        $raw = trim((string) ($category['quality_documents'] ?? ''));
        return $raw === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/\R/', $raw) ?: []), static fn ($d) => $d !== ''));
    }

    /**
     * Reads the posted category settings.
     *
     * @param list<string> $knownUnits the active Units list
     * @param list<string> $packageTypes the active Package Types list
     * @return array{0: array<string,?string>, 1: ?string} the settings, or the error
     */
    public static function parseSettings(array $post, array $knownUnits, array $packageTypes): array
    {
        $known = array_map('strtoupper', $knownUnits);
        $allowed = [];
        foreach ((array) ($post['allowed_units'] ?? []) as $u) {
            $u = strtoupper(trim((string) $u));
            if ($u === '') {
                continue;
            }
            if (!in_array($u, $known, true)) {
                return [[], "Unit \"{$u}\" is not on the Units list."];
            }
            if (!in_array($u, $allowed, true)) {
                $allowed[] = $u;
            }
        }
        $default = strtoupper(trim((string) ($post['default_unit'] ?? '')));
        if ($default !== '' && !in_array($default, $known, true)) {
            return [[], "Unit \"{$default}\" is not on the Units list."];
        }
        if ($default !== '' && $allowed !== [] && !in_array($default, $allowed, true)) {
            return [[], "The default unit {$default} must be one of the allowed units."];
        }
        $hs = trim((string) ($post['default_hs_code'] ?? ''));
        if ($hs !== '' && !HsCodeRepository::isActiveCode($hs)) {
            return [[], "HS code \"{$hs}\" is not on the HS Code master list — add it there first (HS Codes, under Admin)."];
        }
        $packing = trim((string) ($post['packing_type'] ?? ''));
        if ($packing !== '' && !in_array($packing, $packageTypes, true)) {
            return [[], 'Choose the packing type from the Package Types list.'];
        }
        $docs = [];
        foreach (preg_split('/\R/', (string) ($post['quality_documents'] ?? '')) ?: [] as $d) {
            $d = trim($d);
            if ($d === '') {
                continue;
            }
            if (mb_strlen($d) > 120) {
                return [[], "A quality document name can be at most 120 characters (\"{$d}\")."];
            }
            if (in_array(mb_strtolower($d), array_map('mb_strtolower', $docs), true)) {
                return [[], "\"{$d}\" is listed twice — each quality document once."];
            }
            $docs[] = $d;
        }
        if (count($docs) > self::MAX_QUALITY_DOCUMENTS) {
            return [[], 'A category can ask for at most ' . self::MAX_QUALITY_DOCUMENTS . ' quality documents.'];
        }
        $tc = trim((string) ($post['tc_clause_set'] ?? ''));
        if ($tc !== '' && !array_key_exists($tc, self::TC_CLAUSE_SETS)) {
            return [[], 'Choose the T&C clause set from the list.'];
        }
        // D-270 (point 25): tonnes per CBM, for lines priced per Ton (stone 2.7).
        [$weight, $weightError] = self::weightInput($post['weight_t_per_cbm'] ?? '');
        if ($weightError !== null) {
            return [[], $weightError];
        }
        // D-402 (21 Nov 2026): the category's marine insurance rate (incl. breakage) and cover wording; empty = the defaults.
        $insRate = trim((string) ($post['insurance_rate_pct'] ?? ''));
        if ($insRate !== '' && (!preg_match('/^\d{1,2}(\.\d{1,4})?$/', $insRate) || (float) $insRate <= 0 || (float) $insRate > 5)) {
            return [[], 'Insurance rate: a % above 0 and up to 5, up to 4 decimals (e.g. 0.30), or leave it empty for the default rate.'];
        }
        $insWording = trim((string) ($post['insurance_cover_wording'] ?? ''));
        if (mb_strlen($insWording) > 80) {
            return [[], 'Cover wording: up to 80 characters (e.g. ICC (A) incl. breakage).'];
        }
        return [[
            'insurance_rate_pct' => $insRate !== '' ? number_format((float) $insRate, 4, '.', '') : null,
            'insurance_cover_wording' => $insWording !== '' ? $insWording : null,
            'weight_t_per_cbm' => $weight,
            'default_unit' => $default !== '' ? $default : null,
            'allowed_units' => $allowed !== [] ? implode(',', $allowed) : null,
            'default_hs_code' => $hs !== '' ? $hs : null,
            'packing_type' => $packing !== '' ? $packing : null,
            'quality_documents' => $docs !== [] ? implode("\n", $docs) : null,
            'tc_clause_set' => $tc !== '' ? $tc : null,
        ], null];
    }

    /** @param array<string,?string> $settings from parseSettings() */
    public static function updateSettings(int $id, array $settings): void
    {
        Database::connection()->prepare(
            'UPDATE product_categories SET default_unit = :du, allowed_units = :au, default_hs_code = :hs, packing_type = :pt, quality_documents = :qd, tc_clause_set = :tc, weight_t_per_cbm = :wt, insurance_rate_pct = :ir, insurance_cover_wording = :iw WHERE id = :id'
        )->execute([
            'wt' => $settings['weight_t_per_cbm'] ?? null,
            'ir' => $settings['insurance_rate_pct'] ?? null, 'iw' => $settings['insurance_cover_wording'] ?? null,
            'du' => $settings['default_unit'], 'au' => $settings['allowed_units'], 'hs' => $settings['default_hs_code'],
            'pt' => $settings['packing_type'], 'qd' => $settings['quality_documents'], 'tc' => $settings['tc_clause_set'], 'id' => $id,
        ]);
    }

    /** One line for the audit log: what the settings are. */
    public static function settingsSummary(array $c): string
    {
        return 'unit ' . (($c['default_unit'] ?? null) ?: 'as today') . ' (allowed: ' . (($c['allowed_units'] ?? null) ?: 'any') . ')'
            . '; HS ' . (($c['default_hs_code'] ?? null) ?: '-') . '; packing ' . (($c['packing_type'] ?? null) ?: '-')
            . '; quality documents: ' . (self::qualityDocuments($c) !== [] ? implode(', ', self::qualityDocuments($c)) : 'none')
            . '; T&C ' . (($c['tc_clause_set'] ?? null) ?: '-')
            . '; weight per CBM ' . (($c['weight_t_per_cbm'] ?? null) !== null ? rtrim(rtrim((string) $c['weight_t_per_cbm'], '0'), '.') . ' t' : '-')
            . '; insurance ' . (($c['insurance_rate_pct'] ?? null) !== null ? rtrim(rtrim((string) $c['insurance_rate_pct'], '0'), '.') . ' %' : 'default rate')
            . (($c['insurance_cover_wording'] ?? null) ? ' (' . $c['insurance_cover_wording'] . ')' : '');
    }

    /**
     * D-270 (point 25): a weight per CBM in tonnes (0.1 to 20, up to 3 decimals), or null when left empty.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function weightInput(mixed $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [null, null];
        }
        if (!preg_match('/^\d{1,2}(\.\d{1,3})?$/', $raw) || (float) $raw < 0.1 || (float) $raw > 20) {
            return [null, 'Weight per CBM: tonnes from 0.1 to 20, up to 3 decimals (e.g. 2.7), or leave it empty.'];
        }
        return [number_format((float) $raw, 3, '.', ''), null];
    }

    /**
     * D-257 0B: the attributes of a category's option on the order-line
     * form — its default HS code and unit (filled by app.js) and its allowed
     * units (checked by app.js). '' for Natural Stone, which stays as today.
     */
    public static function lineOptionAttributes(array $category): string
    {
        if ((int) ($category['is_system'] ?? 0) === 1) {
            // D-270 (point 25): Natural Stone's goods lines use its unit list (CBM, m², sq ft, PCS, Ton, RMT);
            // its HS code and unit defaults stay as today, and charge lines keep any unit.
            $allowed = self::allowedUnits($category);
            return $allowed !== [] ? ' data-allowed-units="' . htmlspecialchars(implode(',', $allowed), ENT_QUOTES) . '" data-allowed-goods-only="1"' : '';
        }
        $fills = array_filter(['hs_code' => (string) ($category['default_hs_code'] ?? ''), 'unit' => (string) ($category['default_unit'] ?? '')], static fn ($v) => $v !== '');
        $out = $fills !== [] ? ' data-fills="' . htmlspecialchars((string) json_encode($fills), ENT_QUOTES) . '"' : '';
        $allowed = self::allowedUnits($category);
        return $out . ($allowed !== [] ? ' data-allowed-units="' . htmlspecialchars(implode(',', $allowed), ENT_QUOTES) . '"' : '');
    }

    /**
     * D-257 0B: a new or edited order line in a category other than Natural
     * Stone takes the category's default HS code (goods) and unit when they
     * were left empty, and refuses a unit the category does not allow.
     * Natural Stone (and no category) is left exactly as today.
     *
     * @param array<string,mixed> $post the posted line (changed in place)
     * @return ?string the error, if any
     */
    public static function applyLineDefaults(array &$post): ?string
    {
        $categoryId = (int) ($post['category_id'] ?? 0);
        if ((string) ($post['line_type'] ?? 'goods') === 'service') {
            return null;
        }
        if ($categoryId === 0) {
            // D-270 (point 25): a Natural Stone goods line uses one of the category's units.
            $stone = ($sid = SpecRepository::systemCategoryId()) !== null ? self::find($sid) : null;
            $allowed = $stone !== null ? self::allowedUnits($stone) : [];
            $unit = strtoupper(trim((string) ($post['unit'] ?? '')));
            if ((string) ($post['line_type'] ?? 'goods') === 'goods' && $allowed !== [] && $unit !== '' && !in_array($unit, $allowed, true)) {
                return "Unit {$unit} is not one of the units for {$stone['name']} (" . implode(', ', $allowed) . ') — the MD can add it in Products › Categories.';
            }
            return null;
        }
        $category = self::find($categoryId);
        if ($category === null || (int) $category['is_system'] === 1) {
            return null;
        }
        if ((string) ($post['line_type'] ?? 'goods') === 'goods' && trim((string) ($post['hs_code'] ?? '')) === '' && !empty($category['default_hs_code'])) {
            $post['hs_code'] = (string) $category['default_hs_code'];
        }
        if (trim((string) ($post['unit'] ?? '')) === '' && !empty($category['default_unit'])) {
            $post['unit'] = (string) $category['default_unit'];
        }
        $allowed = self::allowedUnits($category);
        $unit = strtoupper(trim((string) ($post['unit'] ?? '')));
        if ($allowed !== [] && $unit !== '' && !in_array($unit, $allowed, true)) {
            return "Unit {$unit} is not one of the units for {$category['name']} (" . implode(', ', $allowed) . ').';
        }
        return null;
    }

    /**
     * Saves an order line's category and, for a non-stone category, its
     * attribute values (label => value, in the category's order).
     *
     * @param array<string,string>|null $values
     */
    public static function setLineCategory(int $orderProductId, ?int $categoryId, ?array $values): void
    {
        Database::connection()->prepare('UPDATE order_products SET category_id = :c, attribute_values = :v WHERE id = :id')
            ->execute(['c' => $categoryId, 'v' => $values === null ? null : json_encode($values, JSON_UNESCAPED_UNICODE), 'id' => $orderProductId]);
    }

    /**
     * What a document prints for the line's attributes: [] for a stone line
     * (it keeps Dimensions / Finish as today), else label => value with
     * "To Be Confirmed" for an empty value.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function documentAttributes(array $line): array
    {
        if (empty($line['category_id']) || empty($line['attribute_values'])) {
            return [];
        }
        $values = json_decode((string) $line['attribute_values'], true);
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $label => $value) {
            $out[] = ['label' => (string) $label, 'value' => trim((string) $value) !== '' ? (string) $value : 'To Be Confirmed'];
        }
        return $out;
    }
}
