<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\ProductImageRepository;
use App\Repositories\ProductMiscChargeRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ProductSupplierRepository;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\ProductService;

/**
 * Product Interface — the product catalogue (docs/schema.sql Section U).
 * Products are picked on order lines and used for price checks; prices here
 * are internal and never shown to buyers. A used product is deactivated,
 * never deleted (owner, 12 Nov 2026 — see delete()).
 *
 * Two visibility boundaries are enforced SERVER-SIDE (not just hidden in
 * the view), because both are real information-disclosure boundaries:
 *  - browse_product_catalog: without it, a user with only
 *    view_product_catalog gets a search box and no full-list query ever
 *    runs for them (see index()).
 *  - view_product_pricing: without it, pricing/supplier/misc-charge data
 *    is stripped out of the arrays passed to the view, not merely hidden
 *    with CSS (see index() and show()).
 */
final class ProductController
{
    private const ALLOWED_MIME = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
    private const MAX_BYTES = 5 * 1024 * 1024; // 5MB

    private ProductService $service;

    public function __construct()
    {
        $this->service = new ProductService();
    }

    public function index(array $params): void
    {
        [$canBrowse, $canViewPricing, $canManage] = $this->perms();

        $query = trim((string) ($_GET['q'] ?? ''));
        $searched = $query !== '';
        // Owner (12 Nov 2026): "Active (n) · Inactive (n) · All (n)" — on the full list and on a search.
        $status = ProductRepository::statusFilter($_GET['status'] ?? 'active');
        $statusCounts = null;

        // D-435: a brand manager sees their brand's products and the company-wide ones; anyone may filter by brand and category.
        [$scopeSql, $catalogFilter] = self::catalogScope();
        if ($searched) {
            $statusCounts = ProductRepository::statusCounts($query, $scopeSql);
        } elseif ($canBrowse) {
            $statusCounts = ProductRepository::statusCounts(null, $scopeSql);
        }
        // D-362 (13 Nov 2026, owner request): a tab or filter chip with 0 products opens Active
        // instead (All when Active is 0 too); the flash message is kept for the next page.
        if ($statusCounts !== null && ($__open = ProductRepository::openTab($status, $statusCounts)) !== $status) {
            header('Location: /products?status=' . $__open . ($searched ? '&q=' . rawurlencode($query) : '') . $catalogFilter['qs']);
            return;
        }
        if ($searched) {
            $products = ProductRepository::search($query, $status, $scopeSql);
        } elseif ($canBrowse) {
            $products = ProductRepository::listing($status, null, $scopeSql);
        } else {
            // Search-only user with no query submitted yet — no full-list
            // query executes at all. This is the actual enforcement point;
            // everything else here is just what gets rendered.
            $products = [];
        }
        // An inactive product says where it is used, so it is clear whether it may be deleted.
        $__cats = [];
        $__catBrand = [];
        foreach (\App\Repositories\ProductCategoryRepository::tree() as $__c) {
            $__cats[(int) $__c['id']] = \App\Repositories\ProductCategoryRepository::displayName($__c) . (($__c['brand_name'] ?? '') !== '' ? ' · ' . $__c['brand_name'] : '');
            $__catBrand[(int) $__c['id']] = (string) ($__c['brand_name'] ?? '');
        }
        foreach ($products as &$product) {
            $product['brand_name'] = !empty($product['category_id']) ? ($__catBrand[(int) $product['category_id']] ?? '') : ''; // D-495
            $product['category_label'] = !empty($product['category_id']) ? ($__cats[(int) $product['category_id']] ?? '') : ''; // D-435
            if (empty($product['is_active'])) {
                $product['usage'] = ProductRepository::usage((int) $product['id']);
                $product['usage_text'] = ProductRepository::usageText($product['usage']);
                $product['delete_refusal'] = ProductRepository::deleteRefusal($product, $product['usage']);
            }
        }
        unset($product);

        // Owner decision D-245 (4 Nov 2026): the price build-up for MD/ED; the quote price and
        // lowest price for anyone who may see selling prices. Worked out before anything is stripped.
        [$canBuildup, $canStaffPrice] = $this->pricingPerms();
        if ($canBuildup || $canStaffPrice) {
            $__settings = \App\Services\PricingService::settings();
            $__program = \App\Services\PricingService::programOn();
            $__levels = \App\Repositories\PricingRepository::levels(true);
            foreach ($products as &$product) {
                $__p = \App\Services\PricingService::forProduct($product, $__levels, $__settings, $__program);
                $product['pricing'] = $canBuildup ? $__p : ['build' => $__p['build'] === null ? null : ['staff_quote' => $__p['build']['staff_quote'], 'staff_floor' => $__p['build']['staff_floor']]];
                // D-256: products with something to fix before they can be priced are flagged.
                $product['ready_to_fix'] = $canBuildup ? \App\Services\PricingService::readiness($product, $__settings)['to_fix'] : 0;
            }
            unset($product);
        }

        // D-361 (mockup products_now_vs_after.png): every row says where the product stands —
        // Configured / Not configured / No active supplier / No supplier yet — for everyone; the
        // supplier prices (count, lowest – highest, configured base price) only for people who may
        // see purchase prices.
        $canSeeHeadlineFob = $canViewPricing && \App\Services\MoneyVisibility::can('purchase');
        $__s = \App\Services\PricingService::settings();
        foreach ($products as &$product) {
            $row = \App\Services\SupplierOffers::productRow($product, $__s);
            $product['standing'] = $row['status'];
            if ($canSeeHeadlineFob) {
                $product['offers_view'] = $row;
            }
            // Not configured: no selling price is shown or offered yet (the USD columns show "—").
            if (!$row['status']['configured'] && !$row['status']['no_supplier_yet'] && isset($product['pricing'])) {
                $product['pricing']['build'] = null;
                $product['pricing']['missing'] = 'Not configured yet.';
            }
        }
        unset($product);
        if (!$canSeeHeadlineFob) {
            // Strip pricing data out of the response entirely — not just
            // hidden in the view — for roles without view_product_pricing.
            foreach ($products as &$product) {
                unset(
                    $product['default_factory_cost'],
                    $product['default_transportation_cost'],
                    $product['default_packing_cost'],
                    $product['default_loading_cost'],
                    $product['default_cha_cost'],
                    $product['configured_base_price_inr']
                );
            }
            unset($product);
        }
        $canLink = $this->can('manage_suppliers') && $this->can('record_market_prices');

        View::render('products/index', [
            'products'       => $products,
            'catalogFilter'  => $catalogFilter, // D-435: brand / category filter
            'moveGroups'     => \App\Repositories\ProductCategoryRepository::optionGroups(\App\Repositories\ProductCategoryRepository::pickable(\App\Services\AssociateBrands::userBrandId())), // D-491
            'query'          => $query,
            'searched'       => $searched,
            'status'         => $status,
            'statusCounts'   => $statusCounts,
            'canBrowse'      => $canBrowse,
            'canViewPricing' => $canSeeHeadlineFob,
            'canManage'      => $canManage,
            'canBuildup'     => $canBuildup,
            'canStaffPrice'  => $canStaffPrice,
            // D-304 (point 14): the rate line (build-up viewers) and "≈ USD" under the supplier price (product editors).
            'fx'             => $canBuildup || ($canSeeHeadlineFob && $canManage) ? \App\Services\FxRateService::current() : null,
            'canFixHs'       => $canManage,
            // D-361: "Link suppliers" is gone from this page (the old route still works); "Link these
            // prices (N)" while legacy supplier prices still need a supplier record; "Go to Suppliers".
            'canLinkPrices'  => $this->can('record_market_prices') || $this->can('manage_suppliers'),
            'unlinkedCount'  => $this->can('record_market_prices') || $this->can('manage_suppliers') ? \App\Services\SupplierOffers::unlinkedCount() : 0,
            'canGoSuppliers' => $this->can('manage_suppliers'),
            'canLinkSupplier' => $canLink,
            'canEditPrice'   => $this->can('record_market_prices'),
            'everCount'      => (int) \App\Config\Database::connection()->query('SELECT COUNT(*) FROM catalog_products')->fetchColumn(),
            'canPriceRules'  => $canBuildup || $this->can('manage_pricing'),
            'canPricingSettings' => $canBuildup || $this->can('manage_pricing'),
            // D-365: "Show all columns" — ?cols=all without JavaScript; remembered per user in the browser.
            'showAll'        => (string) ($_GET['cols'] ?? '') === 'all',
            'prefUser'       => (int) (AuthService::currentUser()['id'] ?? 0),
        ], 'layout/base');
    }

    public function create(array $params): void
    {
        View::render('products/create', [
            'product' => null,
            'referenceUnits' => \App\Repositories\LookupRepository::dropdownOptions('unit'),
        ] + $this->formExtras(null), 'layout/base');
    }

    /**
     * D-302 (point 11): the HS code is picked from the HS Code Master List, pre-filled with the
     * category's default; people with manage_hs_codes may add a code there. D-300: the product's
     * CHA + transport default and its own price rules.
     *
     * @return array<string,mixed>
     */
    private function formExtras(?array $product): array
    {
        $categoryId = $product !== null ? \App\Services\ProductSpecs::categoryIdFor($product) : \App\Repositories\SpecRepository::systemCategoryId();
        $category = $categoryId !== null ? \App\Repositories\ProductCategoryRepository::find($categoryId) : null;
        return [
            'hsCodes' => \App\Repositories\HsCodeRepository::active(),
            'categoryDefaultHs' => (string) ($category['default_hs_code'] ?? ''),
            // D-492: Edit details offers the category (grouped by brand, D-491); the brand follows it.
            'categoryGroups' => $product !== null ? \App\Repositories\ProductCategoryRepository::optionGroups(\App\Repositories\ProductCategoryRepository::choicesFor($categoryId), 'name') : [],
            'categoryName' => (string) ($category['name'] ?? ''),
            'categoryId' => $categoryId,
            'canManageHs' => $this->can('manage_hs_codes'),
            'canManagePricing' => $this->can('manage_pricing'),
            'categoryRules' => $category,
            // D-335: the price rules in effect for this product (category's, or its own) and the container.
            'productRules' => \App\Services\ThicknessPrices::rules($product ?? ['id' => 0, 'category_id' => $categoryId]),
        ];
    }

    /**
     * D-300: reads the CHA + transport default (anyone who edits products) and the product's own
     * price rules (MD only — manage_pricing). Returns [fields, error].
     *
     * @return array{0: array<string,?string>, 1: ?string}
     */
    private function readPriceRuleFields(): array
    {
        $out = [];
        $spec = ['cha_transport_per_container' => ['CHA + transport per container (₹)', 0, 9999999999, 2]];
        // D-335: "Use own rules for this product" switched off = the category's rules (own values cleared).
        if ($this->can('manage_pricing') && !empty($_POST['own_rules_shown']) && empty($_POST['own_rules'])) {
            $out = ['thick_k_factor' => null, 'container_cbm' => null, 'container_max_t' => null];
            $spec = ['cha_transport_per_container' => $spec['cha_transport_per_container']];
        } elseif ($this->can('manage_pricing')) {
            $spec += ['thick_k_factor' => ['50 mm and above: 20 mm price per SQM ×', 1, 1000, 3], 'container_cbm' => ['Container holds (CBM)', 0.5, 100, 2],
                'container_max_t' => ['Container maximum (tonnes)', 1, 100, 2]];
        }
        $packing = trim((string) ($_POST['packing_loading_cost'] ?? ''));
        if ($packing !== '' && (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $packing) !== 1)) {
            return [[], 'Packing + loading per unit (₹): enter a number with at most 2 decimals, or leave it empty.'];
        }
        foreach ($spec as $key => [$label, $min, $max, $dec]) {
            if (!array_key_exists($key, $_POST)) {
                continue;
            }
            $v = trim((string) $_POST[$key]);
            if ($v === '') {
                $out[$key] = null;
                continue;
            }
            if (!preg_match('/^\d{1,10}(\.\d{1,' . $dec . '})?$/', $v) || (float) $v < $min || (float) $v > $max) {
                return [[], "{$label}: enter a number from {$min} to {$max} with at most {$dec} decimals, or leave it empty for the category's value."];
            }
            $out[$key] = number_format((float) $v, $dec, '.', '');
        }
        return [$out, null];
    }

    public function store(array $params): void
    {
        $data = $this->readProductForm();
        [$ruleFields, $ruleError] = $this->readPriceRuleFields();
        $error = $this->validateProduct($data) ?? $this->applySellingUnit($data) ?? $ruleError;
        if ($error !== null) {
            Flash::set('error', $error);
            Flash::setOld($_POST);
            header('Location: /products/create');
            return;
        }

        $user = AuthService::currentUser();
        $id = ProductRepository::create($data, (int) $user['id']);
        ProductRepository::setPriceRuleFields($id, $ruleFields);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_CREATED', 'products', $id, null, null, $data['name']);
        \App\Services\ProductApproval::afterCreate($id, (int) $user['id'], $user); // D-435
        Flash::set('success', \App\Services\ProductApproval::needsApproval($user)
            ? 'Product added. It waits for approval (Approvals › New products) before it can be quoted or seen by associates.'
            : 'Product added to the catalog.');
        header("Location: /products/{$id}");
    }

    public function show(array $params): void
    {
        [, $canViewPricing, $canManage] = $this->perms();

        $id = (int) ($params['id'] ?? 0);
        $details = $this->service->getProductWithDetails($id);
        if (!$details['product']) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        // Owner decision D-245 (4 Nov 2026): see index().
        [$canBuildup, $canStaffPrice] = $this->pricingPerms();
        $pricingFull = null;
        $pricingStaff = null;
        if ($canBuildup || $canStaffPrice) {
            $__p = \App\Services\PricingService::forProduct($details['product']);
            if ($canBuildup) {
                $pricingFull = $__p;
            } else {
                $pricingStaff = ['build' => $__p['build'] === null ? null : ['staff_quote' => $__p['build']['staff_quote'], 'staff_floor' => $__p['build']['staff_floor']]];
            }
        }

        // Owner decision D-245: supplier prices are the cost the selling price is built from —
        // only people who may see purchase prices get the supplier list and misc charges.
        $canSeeSuppliers = $canViewPricing && \App\Services\MoneyVisibility::can('purchase');
        if (!$canSeeSuppliers) {
            $details['suppliers'] = [];
            $details['misc_charges'] = [];
        }
        if (!$canViewPricing) {
            unset(
                $details['product']['default_factory_cost'],
                $details['product']['default_transportation_cost'],
                $details['product']['default_packing_cost'],
                $details['product']['default_loading_cost'],
                $details['product']['default_cha_cost']
            );
            $details['suppliers'] = [];
            $details['misc_charges'] = [];
        }

        // Owner decision D-256 (5 Nov 2026): "Pricing ready?" (Procurement sees only the
        // supplier-price lines) and "Try a price" (people who may see the build-up).
        $readiness = null;
        $canTry = $canBuildup || $this->can('manage_pricing');
        if ($canTry || $this->can('record_market_prices')) {
            $readiness = \App\Services\PricingService::readiness($details['product']);
            if (!$canTry) {
                $readiness['items'] = array_values(array_filter($readiness['items'], static fn (array $i): bool => $i['supplier']));
                $readiness['to_fix'] = \App\Services\PricingService::countToFix($readiness['items']); // D-365: information lines never count
            }
        }
        $tryPrice = null;
        if ($canTry) {
            $__offered = \App\Services\ProductSpecs::offered($details['product']);
            $__sel = is_array($_GET['try'] ?? null) ? array_map('strval', $_GET['try']) : [];
            // The Thickness select starts on "Supplier's base price": no thickness chosen, so the
            // supplier row's own BASE is priced (D-335) — the same figure as the product list.
            $__thick = null;
            foreach ($__offered as $__sp) {
                if ($__sp['kind'] === 'thickness') {
                    $__thick = (int) $__sp['id'];
                    break;
                }
            }
            $__baseLabel = null;
            if ($__thick !== null) {
                if (($__sel[$__thick] ?? $__sel[(string) $__thick] ?? '') === '') {
                    $__sel[$__thick] = \App\Services\ProductSpecs::SUPPLIER_BASE;
                }
                $__ps = \App\Services\PricingService::pricingSupplier((int) $details['product']['id']);
                if ($__ps !== null && ($__ps['price_basis'] ?? '') === 'grid') {
                    $__rules = \App\Services\ThicknessPrices::rules($details['product']);
                    $__baseLabel = \App\Services\ThicknessPrices::label(\App\Services\ThicknessPrices::baseOf($__ps, $__rules), (int) $__rules['cbm_from']);
                }
            }
            $tryPrice = ['offered' => $__offered, 'thickSpec' => $__thick,
                'baseOption' => 'Supplier\'s base price' . ($__baseLabel !== null ? ' (' . $__baseLabel . ')' : ''),
                'p' => $__offered !== [] ? \App\Services\PricingService::forProduct($details['product'], null, null, null, $__sel) : null];
        }

        // Owner decision D-339: "Prices in other units" (read-only, nothing stored) — the supplier price for
        // people who may see purchase prices, the staff quote and floor for people who see selling prices,
        // every associate level for people who see the price build-up (MD / ED).
        $__unitMay = ['supplier' => $canSeeSuppliers, 'staff' => $canBuildup || $canStaffPrice, 'levels' => $canBuildup];
        $unitPrices = in_array(true, $__unitMay, true) ? \App\Services\UnitPrices::card($details['product'], $__unitMay) : null;

        $usage = ProductRepository::usage($id);
        View::render('products/show', [
            // D-358: "Copied from …" while a product made by Duplicate is still inactive.
            'copiedFrom'     => empty($details['product']['is_active']) ? \App\Services\ProductDuplicateService::copiedFrom($id) : null,
            'unitPrices'     => $unitPrices,
            'usage'          => $usage,
            'usageText'      => ProductRepository::usageText($usage),
            'deleteRefusal'  => ProductRepository::deleteRefusal($details['product'], $usage),
            'readiness'      => $readiness,
            'tryPrice'       => $tryPrice,
            'product'        => $details['product'],
            'images'         => $details['images'],
            'suppliers'      => $details['suppliers'],
            'miscCharges'    => $details['misc_charges'],
            'canViewPricing' => $canViewPricing,
            'canManage'      => $canManage && \App\Services\AssociateBrands::refusalForPath("/products/{$id}", 'POST') === null, // D-435: company-wide = view only for a brand manager
            'canSeeSuppliers' => $canSeeSuppliers,
            'pricingFull'    => $pricingFull,
            'pricingStaff'   => $pricingStaff,
            'canManagePricing' => $this->can('manage_pricing'),
            'canMarketPrices' => $this->can('record_market_prices') || $canBuildup,
            'approvalRefusal' => \App\Services\ProductApproval::refusal($details['product'], (int) (AuthService::currentUser()['id'] ?? 0), isset(AuthService::currentUser()['role_id']) ? (int) AuthService::currentUser()['role_id'] : null),
        ], 'layout/base');
    }

    /** D-435: POST /products/{id}/approval — approve, or refuse with a reason ("Approve new products"; never your own). */
    public function decideApproval(array $params): void
    {
        $product = ProductRepository::find((int) ($params['id'] ?? 0));
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        $user = AuthService::currentUser();
        [$ok, $msg] = \App\Services\ProductApproval::decide($product, ($_POST['decision'] ?? '') === 'approve', (string) ($_POST['reason'] ?? ''),
            (int) $user['id'], isset($user['role_id']) ? (int) $user['role_id'] : null);
        Flash::set($ok ? 'success' : 'error', $msg);
        header('Location: ' . ($ok ? '/approvals?tab=products' : "/products/{$product['id']}#approval"));
    }

    /** D-435: POST /products/{id}/resubmit — a product that was not approved, sent again after the changes. */
    public function resubmitApproval(array $params): void
    {
        $product = ProductRepository::find((int) ($params['id'] ?? 0));
        if (!$product || !\App\Services\AssociateBrands::inScope(['brand_id' => self::productBrandId($product)])) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        $ok = \App\Services\ProductApproval::resubmit($product, (int) AuthService::currentUser()['id']);
        Flash::set($ok ? 'success' : 'error', $ok ? 'Sent for approval again.' : 'This product is not waiting to be sent again.');
        header("Location: /products/{$product['id']}");
    }

    /**
     * D-435: the Products list's brand scope and filter. A brand manager: their brand's categories + products with no
     * category or a company-wide one. ?brand= (id or "none") and ?category= (a main category includes its sub-categories).
     *
     * @return array{0: ?string, 1: array{brand:string, category:string, qs:string, brands:list<array<string,mixed>>, categories:list<array<string,mixed>>, brandScope:?int}}
     */
    private static function catalogScope(): array
    {
        $mine = \App\Services\AssociateBrands::userBrandId();
        $tree = \App\Repositories\ProductCategoryRepository::tree(false, $mine);
        $conds = [];
        if ($mine !== null) {
            $conds[] = ProductRepository::categorySql(array_column($tree, 'id'), true);
        }
        $brand = (string) ($_GET['brand'] ?? '');
        if ($brand === 'none') {
            $conds[] = ProductRepository::categorySql(array_column(array_filter($tree, static fn (array $c): bool => empty($c['brand_id'])), 'id'), true);
        } elseif (ctype_digit($brand)) {
            $conds[] = ProductRepository::categorySql(array_column(array_filter($tree, static fn (array $c): bool => (int) ($c['brand_id'] ?? 0) === (int) $brand), 'id'));
        } else {
            $brand = '';
        }
        $category = ctype_digit((string) ($_GET['category'] ?? '')) ? (string) $_GET['category'] : '';
        if ($category !== '') {
            $conds[] = ProductRepository::categorySql(array_column(array_filter($tree, static fn (array $c): bool => (int) $c['id'] === (int) $category
                || (int) ($c['parent_id'] ?? 0) === (int) $category), 'id'));
        }
        $qs = ($brand !== '' ? '&brand=' . rawurlencode($brand) : '') . ($category !== '' ? '&category=' . $category : '');
        return [$conds === [] ? null : implode(' AND ', $conds), ['brand' => $brand, 'category' => $category, 'qs' => $qs,
            'brands' => array_values(array_filter(\App\Repositories\AssociateBrandRepository::usable(), static fn (array $b): bool => $mine === null || (int) $b['id'] === $mine)),
            'categories' => $tree, 'brandScope' => $mine]];
    }

    /** D-435: POST /products/move-category — ticked products into another category of the same brand (Audit Log per product). */
    public function moveCategory(array $params): void
    {
        $back = (string) ($_POST['return_to'] ?? '/products');
        $back = str_starts_with($back, '/products') ? $back : '/products';
        $target = \App\Repositories\ProductCategoryRepository::find((int) ($_POST['category_id'] ?? 0));
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['product_ids'] ?? [])))));
        $mine = \App\Services\AssociateBrands::userBrandId();
        if ($target === null || !in_array((int) $target['id'], array_map('intval', array_column(\App\Repositories\ProductCategoryRepository::pickable($mine), 'id')), true)) {
            Flash::set('error', 'Choose the category to move the products to.');
            header('Location: ' . $back);
            return;
        }
        if ($ids === []) {
            Flash::set('error', 'Tick the products to move first.');
            header('Location: ' . $back);
            return;
        }
        $targetBrand = !empty($target['brand_id']) ? (int) $target['brand_id'] : null;
        // D-495 (owner 4 Dec 2026, "A"): moving to another brand's category is allowed for staff who see all brands, with a
        // reason (Audit Log); a brand manager never moves a product out of their brand (D-435 (4)).
        $allBrands = \App\Services\AssociateBrands::userBrandId() === null;
        $moveReason = trim((string) ($_POST['move_reason'] ?? ''));
        if ($allBrands) {
            foreach ($ids as $__pid) {
                $__p = ProductRepository::find($__pid);
                if ($__p !== null && self::productBrandId($__p) !== $targetBrand && (int) ($__p['category_id'] ?? 0) !== (int) $target['id'] && mb_strlen($moveReason) < 10) {
                    Flash::set('error', 'Give a reason for moving products to another brand (at least 10 characters) — their prices and who may quote them change.');
                    header('Location: ' . $back);
                    return;
                }
            }
        }
        $toBrand = \App\Repositories\ProductCategoryRepository::brandLabel((string) ($target['brand_name'] ?? \App\Repositories\ProductCategoryRepository::brandOf((int) $target['id'])['name']));
        $crossed = [];
        $userId = (int) AuthService::currentUserId();
        $moved = 0;
        $refused = [];
        $already = []; // owner 4 Dec 2026: say which products were already in the category, instead of a bare "0 moved"
        foreach ($ids as $pid) {
            $p = ProductRepository::find($pid);
            if ($p === null) {
                continue;
            }
            $from = self::productBrandId($p);
            $mayChange = \App\Services\AssociateBrands::refusalForPath("/products/{$pid}", 'POST') === null;
            if (!$mayChange || ($from !== $targetBrand && !$allBrands)) { // D-495: only staff who see all brands cross brands
                $refused[] = (string) $p['name'];
                continue;
            }
            if ((int) ($p['category_id'] ?? 0) === (int) $target['id']) {
                $already[] = (string) $p['name'];
                continue;
            }
            // Active or inactive makes no difference: any ticked product moves (owner 4 Dec 2026).
            \App\Config\Database::connection()->prepare('UPDATE catalog_products SET category_id = :c, updated_by = :u WHERE id = :id')
                ->execute(['c' => (int) $target['id'], 'u' => $userId, 'id' => $pid]);
            $__brandMove = $from !== $targetBrand;
            AuditLogRepository::log($userId, 'PRODUCT_CATEGORY_MOVED', 'catalog_products', $pid, 'category_id', (string) ($p['category_id'] ?? ''), (string) $target['id'], $__brandMove ? $moveReason : null);
            if ($__brandMove) {
                $crossed[] = (string) $p['name'];
            }
            $moved++;
        }
        $name = \App\Repositories\ProductCategoryRepository::displayName($target);
        $list = static fn (array $n): string => implode(', ', array_slice($n, 0, 10)) . (count($n) > 10 ? '…' : '');
        Flash::set($refused === [] && $moved > 0 ? 'success' : 'error', "{$moved} product(s) moved to {$name}."
            . ($already !== [] ? " Already in {$name}, so not moved: " . $list($already) . '.' : '')
            . ($crossed !== [] ? ' Now in the brand ' . $toBrand . ': ' . $list($crossed) . ' — priced with its margin and buffer from now on; quotes already sent keep their prices.' : '')
            . ($refused !== [] ? ' Not moved (another brand — only staff who see all brands may move a product to another brand — or view only for you): ' . implode(', ', array_slice($refused, 0, 10)) . (count($refused) > 10 ? '…' : '') . '.' : ''));
        header('Location: ' . $back);
    }

    /** D-435: the brand a product belongs to (through its category); null = company-wide. */
    public static function productBrandId(array $product): ?int
    {
        if (empty($product['category_id'])) {
            return null;
        }
        $c = \App\Repositories\ProductCategoryRepository::find((int) $product['category_id']);
        return !empty($c['brand_id']) ? (int) $c['brand_id'] : null;
    }

    public function edit(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        View::render('products/edit', [
            'product' => $product,
            'referenceUnits' => \App\Repositories\LookupRepository::dropdownOptions('unit'),
        ] + $this->formExtras($product), 'layout/base');
    }

    public function update(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        $data = $this->readProductForm($product);
        [$ruleFields, $ruleError] = $this->readPriceRuleFields();
        [$newCategory, $categoryReason, $categoryError] = self::readCategoryChange($product); // D-492
        $error = $this->validateProduct($data) ?? $this->applySellingUnit($data) ?? $ruleError ?? $categoryError;
        if ($error !== null) {
            Flash::set('error', $error);
            header("Location: /products/{$id}/edit");
            return;
        }

        $user = AuthService::currentUser();
        ProductRepository::update($id, $data, (int) $user['id']);
        if ($newCategory !== null) { // D-492: the category (and so the brand) changed on Edit details, with a reason
            \App\Config\Database::connection()->prepare('UPDATE catalog_products SET category_id = :c, updated_by = :u WHERE id = :id')
                ->execute(['c' => $newCategory, 'u' => (int) $user['id'], 'id' => $id]);
            AuditLogRepository::log((int) $user['id'], 'PRODUCT_CATEGORY_MOVED', 'catalog_products', $id, 'category_id', (string) ($product['category_id'] ?? ''), (string) $newCategory, $categoryReason);
        }
        foreach ($ruleFields as $k => $v) {
            $old = $product[$k] ?? null;
            if (($old === null) !== ($v === null) || ($old !== null && (float) $old !== (float) $v)) {
                AuditLogRepository::log((int) $user['id'], 'PRODUCT_PRICE_RULE_CHANGED', 'products', $id, $k, $old === null ? 'category' : (string) $old, $v ?? 'category');
            }
        }
        ProductRepository::setPriceRuleFields($id, $ruleFields);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_UPDATED', 'products', $id, null, null, $data['name']);
        Flash::set('success', 'Product updated.');
        header("Location: /products/{$id}");
    }

    /**
     * D-492 (owner 4 Dec 2026): the category posted by Edit details. Unchanged or not posted = [null, null, null].
     * A change needs a category the person may use (a brand manager: their brand's, D-435) and a reason of 10+ characters.
     *
     * @return array{0: ?int, 1: ?string, 2: ?string} [new category id, reason, error]
     */
    public static function readCategoryChange(array $product): array
    {
        if (!isset($_POST['category_id'])) {
            return [null, null, null];
        }
        $new = (int) $_POST['category_id'];
        $current = \App\Services\ProductSpecs::categoryIdFor($product);
        if ($new === (int) ($current ?? 0)) {
            return [null, null, null];
        }
        $allowed = array_map(static fn (array $c): int => (int) $c['id'], \App\Repositories\ProductCategoryRepository::choicesFor($current));
        if ($new <= 0 || !in_array($new, $allowed, true)) {
            return [null, null, 'Choose one of the categories in the list.'];
        }
        // D-495: within the same brand a change is free; to another brand it needs a reason (Audit Log).
        $reason = trim((string) ($_POST['category_reason'] ?? ''));
        $crosses = \App\Repositories\ProductCategoryRepository::brandOf($current)['id'] !== \App\Repositories\ProductCategoryRepository::brandOf($new)['id'];
        if ($crosses && mb_strlen($reason) < 10) {
            return [null, null, 'Give a reason for moving this product to another brand (at least 10 characters).'];
        }
        return [$new, $reason !== '' ? $reason : null, null];
    }

    /**
     * Owner decision D-358 (13 Nov 2026): GET /products/{id}/duplicate — the confirm screen: the
     * name of the copy (pre-filled "<name> (copy)"), what is copied (with real counts), what is not,
     * and that the copy starts as Inactive.
     */
    public function duplicateForm(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        $this->renderDuplicate($product, \App\Services\ProductDuplicateService::proposedName((string) $product['name']), null);
    }

    /** D-358: POST /products/{id}/duplicate — copies the product and every row that belongs to it, in one transaction. */
    public function duplicate(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $error = \App\Services\ProductDuplicateService::nameError($name);
        if ($error !== null) {
            http_response_code(422);
            $this->renderDuplicate($product, $name, $error);
            return;
        }
        $user = AuthService::currentUser();
        try {
            $newId = \App\Services\ProductDuplicateService::duplicate($id, $name, (int) $user['id']);
            \App\Services\ProductApproval::afterCreate($newId, (int) $user['id'], $user); // D-435
        } catch (\Throwable $e) {
            error_log('PRODUCT_DUPLICATE_FAILED: ' . $e->getMessage());
            http_response_code(500);
            $this->renderDuplicate($product, $name, 'The copy could not be made — nothing was saved. Please try again.');
            return;
        }
        Flash::set('success', 'Copy "' . $name . '" created as Inactive.');
        header("Location: /products/{$newId}");
    }

    private function renderDuplicate(array $product, string $name, ?string $error): void
    {
        View::render('products/duplicate', [
            'product' => $product,
            'name' => $name,
            'nameError' => $error,
            'counts' => \App\Services\ProductDuplicateService::counts((int) $product['id']),
            'takenNames' => \App\Services\ProductDuplicateService::allNames(),
        ], 'layout/base');
    }

    public function delete(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        // Owner (12 Nov 2026): only an inactive product that is not used anywhere is deleted —
        // checked here, not only by hiding the button.
        $refusal = ProductRepository::deleteRefusal($product, ProductRepository::usage($id));
        if ($refusal !== null) {
            Flash::set('error', 'Not deleted: ' . $refusal);
            header("Location: /products/{$id}");
            return;
        }

        $user = AuthService::currentUser();
        ProductRepository::delete($id);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_DELETED', 'products', $id, null, $product['name'], null);
        Flash::set('success', 'Product "' . $product['name'] . '" deleted.');
        header('Location: /products?status=inactive');
    }

    /** Owner (12 Nov 2026): POST /products/{id}/reactivate — back in the active list and the order-line picker. */
    public function reactivate(array $params): void
    {
        $this->setActive($params, true);
    }

    /** Owner (12 Nov 2026): POST /products/{id}/deactivate — hidden from the active list and the order-line picker; nothing is deleted. */
    public function deactivate(array $params): void
    {
        $this->setActive($params, false);
    }

    private function setActive(array $params, bool $active): void
    {
        $id = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($id);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }
        // D-362: from the list, back to the tab the user was on (posted as status / q).
        $fromList = ($_POST['return_to'] ?? '') === 'list';
        $tab = ProductRepository::statusFilter($_POST['status'] ?? ($active ? 'inactive' : 'active'));
        $q = trim((string) ($_POST['q'] ?? ''));
        $back = $fromList ? '/products?status=' . $tab . ($q !== '' ? '&q=' . rawurlencode($q) : '') : "/products/{$id}";
        if ((bool) $product['is_active'] === $active) {
            Flash::set('success', 'Product "' . $product['name'] . '" is already ' . ($active ? 'active' : 'inactive') . '.');
            header("Location: {$back}");
            return;
        }
        // D-361 (plan rule 4): a product is switched Active only when it is configured with at least
        // one active supplier offer, or it is a product from before 13b with no supplier yet.
        if ($active && !($st = \App\Services\SupplierOffers::status($product))['can_activate']) {
            Flash::set('error', 'Product "' . $product['name'] . '" cannot be switched Active yet: ' . $st['reason']);
            header("Location: {$back}");
            return;
        }
        $user = AuthService::currentUser();
        ProductRepository::setActive($id, $active, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], $active ? 'PRODUCT_REACTIVATED' : 'PRODUCT_DEACTIVATED', 'products', $id, 'is_active', $active ? '0' : '1', $active ? '1' : '0');
        Flash::set('success', $active
            ? 'Product "' . $product['name'] . '" is active again — it shows in the list and can be picked on order lines.'
            : 'Product "' . $product['name'] . '" is deactivated — it is hidden from the active list and cannot be picked on new order lines.');
        if ($fromList) {
            // D-362 (13 Nov 2026, owner request): when the tab the user was on is now empty, open the
            // tab that now holds the product — Active after Reactivate, Inactive after Deactivate.
            $counts = ProductRepository::statusCounts($q !== '' ? $q : null);
            if ((int) ($counts[$tab] ?? 0) === 0) {
                $to = $active ? 'active' : 'inactive';
                $to = (int) ($counts[$to] ?? 0) > 0 ? $to : ProductRepository::openTab($tab, $counts);
                $back = '/products?status=' . $to . ($q !== '' ? '&q=' . rawurlencode($q) : '');
            }
        }
        header("Location: {$back}");
    }

    public function uploadImage(array $params): void
    {
        $productId = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($productId);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            Flash::set('error', \App\Services\FileUploadService::missingFileMessage('image')); // QA R11-N13: Node's wording for a file under another field
            header("Location: /products/{$productId}");
            return;
        }

        $file = $_FILES['image'];
        if ($file['size'] > self::MAX_BYTES) {
            Flash::set('error', 'File too large (max 5MB).');
            header("Location: /products/{$productId}");
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!isset(self::ALLOWED_MIME[$mime])) {
            Flash::set('error', 'Unsupported file type. Use PNG or JPG.');
            header("Location: /products/{$productId}");
            return;
        }

        $ext = self::ALLOWED_MIME[$mime];
        $storageBase = Env::storageBasePath();
        $targetDir = $storageBase . '/products/' . $productId . '/images';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filename = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetPath = $targetDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            Flash::set('error', 'Could not save the uploaded file.');
            header("Location: /products/{$productId}");
            return;
        }

        $user = AuthService::currentUser();
        $imageId = ProductImageRepository::create($productId, $targetPath, $mime, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_IMAGE_UPLOADED', 'product_images', $imageId, null, null, $targetPath);
        Flash::set('success', 'Image uploaded.');
        header("Location: /products/{$productId}");
    }

    public function deleteImage(array $params): void
    {
        $imageId = (int) ($params['imageId'] ?? 0);
        $image = ProductImageRepository::find($imageId);
        if (!$image) {
            Flash::set('error', 'Image not found.');
            header('Location: /products');
            return;
        }

        $productId = (int) $image['product_id'];
        $user = AuthService::currentUser();
        ProductImageRepository::delete($imageId);
        if (is_file($image['server_path'])) {
            @unlink($image['server_path']);
        }
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_IMAGE_DELETED', 'product_images', $imageId, null, $image['server_path'], null);
        Flash::set('success', 'Image removed.');
        header("Location: /products/{$productId}");
    }

    /** Streams a product image file — storage lives outside the web root, exactly like AssetController::preview(). */
    public function viewImage(array $params): void
    {
        $imageId = (int) ($params['imageId'] ?? 0);
        $image = ProductImageRepository::find($imageId);
        if (!$image || !is_file($image['server_path'])) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . ($image['mime_type'] ?: 'application/octet-stream'));
        header('Cache-Control: private, max-age=60');
        readfile($image['server_path']);
    }

    public function addSupplier(array $params): void
    {
        $productId = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($productId);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        $data = $this->readSupplierForm();
        $data['product_id'] = $productId;
        $error = $this->validateSupplier($data, null);
        if ($error !== null) {
            Flash::set('error', $error);
            header("Location: /products/{$productId}");
            return;
        }

        $user = AuthService::currentUser();
        $supplierId = ProductSupplierRepository::create($data, (int) $user['id']);
        if (!empty($data['is_primary'])) {
            $this->service->setPrimarySupplier($productId, $supplierId, (int) $user['id']);
        }
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_SUPPLIER_ADDED', 'product_suppliers', $supplierId, null, null, $data['supplier_name']);
        Flash::set('success', 'Supplier added.');
        header("Location: /products/{$productId}");
    }

    public function updateSupplier(array $params): void
    {
        $supplierId = (int) ($params['supplierId'] ?? 0);
        $existing = ProductSupplierRepository::find($supplierId);
        if (!$existing) {
            Flash::set('error', 'Supplier not found.');
            header('Location: /products');
            return;
        }
        $productId = (int) $existing['product_id'];

        $data = $this->readSupplierForm($existing);
        $data['product_id'] = $productId;
        $error = $this->validateSupplier($data, $existing);
        if ($error !== null) {
            Flash::set('error', $error);
            header("Location: /products/{$productId}");
            return;
        }

        $user = AuthService::currentUser();
        ProductSupplierRepository::update($supplierId, $data, (int) $user['id']);
        if (!empty($data['is_primary'])) {
            $this->service->setPrimarySupplier($productId, $supplierId, (int) $user['id']);
        }
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_SUPPLIER_UPDATED', 'product_suppliers', $supplierId, null, null, $data['supplier_name']);
        Flash::set('success', 'Supplier updated.');
        header("Location: /products/{$productId}");
    }

    public function deleteSupplier(array $params): void
    {
        $supplierId = (int) ($params['supplierId'] ?? 0);
        $existing = ProductSupplierRepository::find($supplierId);
        if (!$existing) {
            Flash::set('error', 'Supplier not found.');
            header('Location: /products');
            return;
        }
        $productId = (int) $existing['product_id'];

        $user = AuthService::currentUser();
        ProductSupplierRepository::delete($supplierId);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_SUPPLIER_DELETED', 'product_suppliers', $supplierId, null, $existing['supplier_name'], null);
        Flash::set('success', 'Supplier removed.');
        header("Location: /products/{$productId}");
    }

    public function setPrimarySupplier(array $params): void
    {
        $supplierId = (int) ($params['supplierId'] ?? 0);
        $existing = ProductSupplierRepository::find($supplierId);
        if (!$existing) {
            Flash::set('error', 'Supplier not found.');
            header('Location: /products');
            return;
        }
        $productId = (int) $existing['product_id'];

        $user = AuthService::currentUser();
        $this->service->setPrimarySupplier($productId, $supplierId, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_SUPPLIER_SET_PRIMARY', 'product_suppliers', $supplierId);
        Flash::set('success', 'Primary supplier updated.');
        header("Location: /products/{$productId}");
    }

    public function addMiscCharge(array $params): void
    {
        $productId = (int) ($params['id'] ?? 0);
        $product = ProductRepository::find($productId);
        if (!$product) {
            http_response_code(404);
            echo 'Product not found.';
            return;
        }

        $label = trim((string) ($_POST['label'] ?? ''));
        $amountRaw = trim((string) ($_POST['amount'] ?? ''));
        if ($label === '' || $amountRaw === '' || !is_numeric($amountRaw)) {
            Flash::set('error', 'A label and a numeric amount are required for a misc charge.');
            header("Location: /products/{$productId}");
            return;
        }
        if (abs((float) $amountRaw) > 999999999999.99) { // QA R11 (R10-N03): DECIMAL(14,2) — a plain message, never a database error
            Flash::set('error', 'The amount is too large — the most allowed is 999,999,999,999.99.');
            header("Location: /products/{$productId}");
            return;
        }

        $user = AuthService::currentUser();
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $chargeId = ProductMiscChargeRepository::create($productId, $label, (float) $amountRaw, $notes !== '' ? $notes : null, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_MISC_CHARGE_ADDED', 'product_misc_charges', $chargeId, null, null, "{$label}: {$amountRaw}");
        Flash::set('success', 'Misc charge added.');
        header("Location: /products/{$productId}");
    }

    public function deleteMiscCharge(array $params): void
    {
        $chargeId = (int) ($params['chargeId'] ?? 0);
        $charge = ProductMiscChargeRepository::find($chargeId);
        if (!$charge) {
            Flash::set('error', 'Misc charge not found.');
            header('Location: /products');
            return;
        }
        $productId = (int) $charge['product_id'];

        $user = AuthService::currentUser();
        ProductMiscChargeRepository::delete($chargeId);
        AuditLogRepository::log((int) $user['id'], 'PRODUCT_MISC_CHARGE_DELETED', 'product_misc_charges', $chargeId, null, $charge['label'] . ': ' . $charge['amount'], null);
        Flash::set('success', 'Misc charge removed.');
        header("Location: /products/{$productId}");
    }

    private function can(string $key): bool
    {
        $user = AuthService::currentUser();
        return $user !== null && PermissionService::can((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null, $key);
    }

    /**
     * Owner decision D-245: [sees the full build-up, sees only the quote and lowest price].
     * The build-up needs view_price_buildup; the two prices need the selling-price money class.
     *
     * @return array{0: bool, 1: bool}
     */
    private function pricingPerms(): array
    {
        $full = $this->can('view_price_buildup');
        return [$full, !$full && \App\Services\MoneyVisibility::can('selling')];
    }

    /** @return array{0: bool, 1: bool, 2: bool} [canBrowse, canViewPricing, canManage] */
    private function perms(): array
    {
        $user = AuthService::currentUser();
        $roleId = $user && $user['role_id'] !== null ? (int) $user['role_id'] : null;
        $userId = (int) $user['id'];
        return [
            PermissionService::can($userId, $roleId, 'browse_product_catalog'),
            // Owner points 6/15: prices only for people who may also see selling prices (MoneyVisibility).
            PermissionService::can($userId, $roleId, 'view_product_pricing') && \App\Services\MoneyVisibility::can('selling'),
            PermissionService::can($userId, $roleId, 'manage_product_catalog'),
        ];
    }

    /**
     * D-335: the form no longer has the default factory / transportation / CHA cost (the columns
     * stay, kept as they are); "Packing + loading per unit" is stored in default_packing_cost
     * (default_loading_cost then empty — the two are still added up where they are read).
     *
     * @return array<string,mixed>
     */
    private function readProductForm(?array $existing = null): array
    {
        $keep = static fn (string $k): ?float => $existing !== null && ($existing[$k] ?? null) !== null ? (float) $existing[$k] : null;
        $hasPacking = array_key_exists('packing_loading_cost', $_POST);
        return [
            'name'                        => trim((string) ($_POST['name'] ?? '')),
            'specifications'              => trim((string) ($_POST['specifications'] ?? '')),
            'hs_code'                     => trim((string) ($_POST['hs_code'] ?? '')),
            'origin'                      => $this->nullableString($_POST['origin'] ?? ''),
            'default_factory_cost'        => array_key_exists('default_factory_cost', $_POST) ? $this->nullableDecimal($_POST['default_factory_cost']) : $keep('default_factory_cost'),
            'default_transportation_cost' => array_key_exists('default_transportation_cost', $_POST) ? $this->nullableDecimal($_POST['default_transportation_cost']) : $keep('default_transportation_cost'),
            'default_packing_cost'        => $hasPacking ? $this->nullableDecimal($_POST['packing_loading_cost']) : (array_key_exists('default_packing_cost', $_POST) ? $this->nullableDecimal($_POST['default_packing_cost']) : $keep('default_packing_cost')),
            'default_loading_cost'        => $hasPacking ? null : (array_key_exists('default_loading_cost', $_POST) ? $this->nullableDecimal($_POST['default_loading_cost']) : $keep('default_loading_cost')),
            'default_cha_cost'            => array_key_exists('default_cha_cost', $_POST) ? $this->nullableDecimal($_POST['default_cha_cost']) : $keep('default_cha_cost'),
            'is_active'                   => isset($_POST['is_active']) ? 1 : 0,
        ];
    }

    /** hs_code (and name/specifications, both NOT NULL columns) validated server-side — never trusted from client-side only. */
    private function validateProduct(array $data): ?string
    {
        if ($data['name'] === '') {
            return 'Product name is required.';
        }
        if ($data['specifications'] === '') {
            return 'Specifications are required.';
        }
        if ($data['hs_code'] === '') {
            return 'HS Code is required.';
        }
        // D-302 (point 11): only a code from the HS Code Master List — so an order line can always use it.
        if (!\App\Repositories\HsCodeRepository::isActiveCode($data['hs_code'])) {
            return "HS code \"{$data['hs_code']}\" is not on the HS Code Master List — pick one from the list" . ($this->can('manage_hs_codes') ? ', or add it with "+ Add a new HS code".' : ' (ask someone who manages HS codes to add it).');
        }
        return null;
    }

    /** Owner decision D-245 P2: the product's selling unit (from the unit list), filled into an order line. */
    private function applySellingUnit(array &$data): ?string
    {
        $unit = trim((string) ($_POST['reference_unit'] ?? ''));
        $units = array_column(\App\Repositories\LookupRepository::dropdownOptions('unit'), 'option_value');
        if ($unit !== '' && !in_array($unit, $units, true)) {
            return 'Choose the selling unit from the list.';
        }
        $data['reference_unit'] = $unit !== '' ? $unit : null;
        return null;
    }

    /**
     * Owner decision D-338 (2a): a new supplier price is always one typed price ("direct");
     * "add up the cost parts" ("computed") is kept only for a price already saved that way.
     * The cost parts are read only when the form sends them — a form without them (a typed
     * price) keeps what the row holds, so nothing is lost.
     *
     * @return array<string,mixed>
     */
    private function readSupplierForm(?array $existing = null): array
    {
        $fobSource = (string) ($_POST['fob_source'] ?? ($existing['fob_source'] ?? 'direct'));
        if (!in_array($fobSource, ['direct', 'computed'], true)) {
            $fobSource = 'direct';
        }
        $part = fn (string $k): ?float => array_key_exists($k, $_POST) ? $this->nullableDecimal($_POST[$k]) : ($existing !== null && $existing[$k] !== null ? (float) $existing[$k] : null);
        return [
            'supplier_name'       => trim((string) ($_POST['supplier_name'] ?? '')),
            'location'            => $this->nullableString($_POST['location'] ?? ''),
            'contact_person'      => $this->nullableString($_POST['contact_person'] ?? ''),
            'contact_phone'       => $this->nullableString($_POST['contact_phone'] ?? ''),
            'contact_email'       => $this->nullableString($_POST['contact_email'] ?? ''),
            'fob_source'          => $fobSource,
            'fob_value'           => $this->nullableDecimal($_POST['fob_value'] ?? ''),
            'factory_cost'        => $part('factory_cost'),
            'transportation_cost' => $part('transportation_cost'),
            'packing_cost'        => $part('packing_cost'),
            'loading_cost'        => $part('loading_cost'),
            'cha_cost'            => $part('cha_cost'),
            'is_primary'          => isset($_POST['is_primary']) ? 1 : 0,
            'notes'               => $this->nullableString($_POST['notes'] ?? ''),
        ];
    }

    private function validateSupplier(array $data, ?array $existing): ?string
    {
        if ($data['supplier_name'] === '') {
            return 'Supplier name is required.';
        }
        // R10-N06 (QA Round 10): the same checks on the server as in the browser — nothing wrong is stored.
        if (($data['contact_phone'] ?? null) !== null && $data['contact_phone'] !== '' && !preg_match(self::PHONE_PATTERN, $data['contact_phone'])) {
            return self::PHONE_MESSAGE;
        }
        if (($data['contact_email'] ?? null) !== null && $data['contact_email'] !== '' && !filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL)) {
            return 'Contact email: enter a valid email address, e.g. name@company.com, or leave it blank.';
        }
        foreach (['fob_value' => 'FOB value', 'factory_cost' => 'Factory cost', 'transportation_cost' => 'Transportation cost',
            'packing_cost' => 'Packing cost', 'loading_cost' => 'Loading cost', 'cha_cost' => 'CHA cost'] as $k => $label) {
            $raw = trim(str_replace(',', '', (string) ($_POST[$k] ?? '')));
            if ($raw !== '' && (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 9999999999.99)) {
                return $label . ': a number of 0 or more, e.g. 4500.00.';
            }
        }
        // D-338 (2a): only a price already saved as "add up the cost parts" may stay so.
        if ($data['fob_source'] === 'computed' && ($existing === null || ($existing['fob_source'] ?? 'direct') !== 'computed')) {
            return self::COST_PARTS_REFUSAL;
        }
        return null;
    }

    /** R10-N06: the phone rule of the main supplier form (digits, spaces or dashes, with the country code). */
    public const PHONE_PATTERN = '/^\+?[0-9][0-9 \-]{6,18}$/';
    public const PHONE_MESSAGE = 'Contact phone: digits, spaces or dashes, with the country code, e.g. +91-0000000000.';

    /** D-338 (2a): the refusal for a new "add up the cost parts" price (the same wording on both stacks). */
    public const COST_PARTS_REFUSAL = 'Adding up the cost parts is no longer offered for a new price — type the supplier\'s price in FOB Value (₹). Prices saved that way earlier keep working.';

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function nullableDecimal(mixed $value): ?float
    {
        $value = trim((string) $value);
        return ($value === '' || !is_numeric($value)) ? null : (float) $value;
    }
}
