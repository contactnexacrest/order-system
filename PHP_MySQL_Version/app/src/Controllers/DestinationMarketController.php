<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Helpers\Flash;
use App\Helpers\MarkdownLite;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\PricingRepository;
use App\Services\AuthService;
use App\Services\DestinationMarkets;
use App\Services\PermissionService;
use App\Services\PricingService;

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): Pricing › Destination markets (MD / ED; changes: "Manage pricing").
 *  - the market %, each market's own margin, the lowest margin allowed and whether quotations offer a market choice;
 *  - the countries and their market (World Bank FY2027 groups + the owner's lists), each change with a reason;
 *  - a category's or a product's own % and margin (company → category → product);
 *  - the research report the bands come from ("Why these %").
 * Every change is in the Audit Log with its reason. Node twin: src/controllers/destinationMarketController.js.
 */
final class DestinationMarketController
{
    private const REPORT = '/docs/research/2026-11-27-market-price-bands-by-destination.md';

    private static function user(): array
    {
        return AuthService::currentUser() ?? [];
    }

    private static function can(string $key): bool
    {
        $u = self::user();
        return $u !== [] && PermissionService::can((int) $u['id'], $u['role_id'] !== null ? (int) $u['role_id'] : null, $key);
    }

    public function index(array $params): void
    {
        $counts = [];
        foreach (Database::connection()->query('SELECT market, COUNT(*) AS n FROM destination_countries GROUP BY market')->fetchAll() as $r) {
            $counts[(string) $r['market']] = (int) $r['n'];
        }
        View::render('pricing/markets', [
            'markets' => DestinationMarkets::markets(), 'counts' => $counts,
            'standardMargin' => (float) PricingService::settings()['margin_pct'],
            'lowestMargin' => DestinationMarkets::lowestMargin(), 'quoteChoice' => DestinationMarkets::quoteChoice(),
            'canManage' => self::can('manage_pricing'),
            // D-492: everything set differently from the company values, in one list.
            'overrides' => DestinationMarkets::overrideList(\App\Services\AssociateBrands::userBrandId()),
            'overrideFilter' => in_array($_GET['ov'] ?? '', ['category', 'product'], true) ? (string) $_GET['ov'] : 'all',
        ]);
    }

    public function save(array $params): void
    {
        $u = self::user();
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $back = static function (string $msg): void {
            Flash::set('error', $msg);
            header('Location: /pricing/markets');
        };
        $markets = DestinationMarkets::markets();
        $low = trim((string) ($_POST['market_lowest_margin_pct'] ?? ''));
        if (!DestinationMarkets::isPct($low) || (float) $low < 0 || (float) $low >= 100) {
            $back(DestinationMarkets::tooManyDecimals($low) ? 'Lowest margin allowed: use at most 2 decimals.' : 'Enter the lowest margin allowed for any market as 0 to 99 %.');
            return;
        }
        $changes = [];
        $values = [];
        foreach ($markets as $code => $m) {
            if ($code === DestinationMarkets::STANDARD) {
                continue;
            }
            $p = trim((string) ($_POST['price_pct'][$code] ?? ''));
            $g = trim((string) ($_POST['margin_pct'][$code] ?? ''));
            if (DestinationMarkets::tooManyDecimals($p) || DestinationMarkets::tooManyDecimals($g)) {
                $back("{$m['name']}: use at most 2 decimals for the %.");
                return;
            }
            if ($p === '' || !DestinationMarkets::isPct($p) || (float) $p < -50 || (float) $p > 50) {
                $back("{$m['name']}: enter the price % between −50 and +50.");
                return;
            }
            if ((float) $m['sort_order'] > 0 && (float) $p < 0 || (float) $m['sort_order'] < 0 && (float) $p > 0) {
                $back("{$m['name']}: a market above Standard has a positive %, a market below it a negative % (0 in the middle).");
                return;
            }
            if (abs((float) $p - (float) $m['price_pct']) > 5.0001) {
                $back("{$m['name']}: a review moves a market by at most 5 points at a time (D-441).");
                return;
            }
            if ($g !== '' && (!DestinationMarkets::isPct($g) || (float) $g < (float) $low || (float) $g >= 100)) {
                $back("{$m['name']}: the margin must be at least the lowest margin allowed ({$low}%) and below 100 %, or empty (the Standard margin).");
                return;
            }
            $values[$code] = [number_format((float) $p, 2, '.', ''), $g === '' ? null : number_format((float) $g, 2, '.', '')];
            if ($values[$code][0] !== number_format((float) $m['price_pct'], 2, '.', '') || $values[$code][1] !== ($m['margin_pct'] !== null ? number_format((float) $m['margin_pct'], 2, '.', '') : null)) {
                $changes[] = $m['name'] . ': ' . DestinationMarkets::pctLabel((float) $m['price_pct']) . ' / margin ' . ($m['margin_pct'] ?? 'Standard')
                    . ' → ' . DestinationMarkets::pctLabel((float) $values[$code][0]) . ' / margin ' . ($values[$code][1] ?? 'Standard');
            }
        }
        $settings = PricingRepository::settings();
        $choice = !empty($_POST['market_quote_choice']) ? '1' : '0';
        $lowStr = number_format((float) $low, 2, '.', '');
        if ($lowStr !== number_format((float) ($settings['market_lowest_margin_pct'] ?? 5), 2, '.', '')) {
            $changes[] = 'lowest margin allowed → ' . $lowStr . '%';
        }
        if ($choice !== (string) ($settings['market_quote_choice'] ?? '0')) {
            $changes[] = 'market choice on quotations → ' . ($choice === '1' ? 'on' : 'off');
        }
        if ($changes === []) {
            Flash::set('success', 'Nothing changed.');
            header('Location: /pricing/markets');
            return;
        }
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            $back('Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
            return;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('UPDATE destination_markets SET price_pct = :p, margin_pct = :g, updated_by = :u WHERE code = :c');
        foreach ($values as $code => [$p, $g]) {
            $stmt->execute(['p' => $p, 'g' => $g, 'u' => (int) $u['id'], 'c' => $code]);
        }
        PricingRepository::setSetting('market_lowest_margin_pct', $lowStr, (int) $u['id']);
        PricingRepository::setSetting('market_quote_choice', $choice, (int) $u['id']);
        AuditLogRepository::log((int) $u['id'], 'DESTINATION_MARKETS_CHANGED', 'destination_markets', null, null, null, implode('; ', $changes), $reason);
        DestinationMarkets::reset();
        Flash::set('success', 'Destination markets saved: ' . implode('; ', $changes) . '. New prices use them; orders with an approved Quotation keep theirs.');
        header('Location: /pricing/markets');
    }

    public function countries(array $params): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $market = (string) ($_GET['market'] ?? '');
        $changed = !empty($_GET['changed']);
        $sql = 'SELECT * FROM destination_countries WHERE 1 = 1';
        $args = [];
        if ($q !== '') {
            $sql .= ' AND country LIKE :q';
            $args['q'] = '%' . $q . '%';
        }
        if (isset(DestinationMarkets::markets()[$market])) {
            $sql .= ' AND market = :m';
            $args['m'] = $market;
        }
        if ($changed) {
            $sql .= ' AND market <> start_market';
        }
        $stmt = Database::connection()->prepare($sql . ' ORDER BY country');
        $stmt->execute($args);
        View::render('pricing/market_countries', [
            'rows' => $stmt->fetchAll(), 'markets' => DestinationMarkets::markets(), 'q' => $q, 'market' => $market, 'changed' => $changed,
            'canManage' => self::can('manage_pricing'),
        ]);
    }

    public function saveCountry(array $params): void
    {
        $u = self::user();
        $country = (string) ($_POST['country'] ?? '');
        $market = (string) ($_POST['market'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $stmt = Database::connection()->prepare('SELECT * FROM destination_countries WHERE country = :c');
        $stmt->execute(['c' => $country]);
        $row = $stmt->fetch();
        $back = '/pricing/markets/countries?q=' . urlencode($country);
        // D-443: the "Value only on secure terms" tick (only when the form showed it).
        $secure = $row !== false ? (isset($_POST['secure_terms_shown']) ? (!empty($_POST['secure_terms']) ? 1 : 0) : (int) $row['secure_terms']) : 0;
        $moved = $row !== false && $market !== $row['market'];
        $secureChanged = $row !== false && $secure !== (int) $row['secure_terms'];
        if ($row === false || !isset(DestinationMarkets::markets()[$market])) {
            Flash::set('error', 'Choose a country and a market.');
        } elseif (!$moved && !$secureChanged) {
            Flash::set('success', 'Nothing changed.');
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 255) {
            Flash::set('error', 'Give the reason for the change to ' . $country . ' (10 to 255 characters) — it is kept in the Audit Log.');
        } else {
            Database::connection()->prepare('UPDATE destination_countries SET market = :m, secure_terms = :s, reason = :r, updated_by = :u WHERE country = :c')
                ->execute(['m' => $market, 's' => $secure, 'r' => $reason, 'u' => (int) $u['id'], 'c' => $country]);
            if ($moved) {
                AuditLogRepository::log((int) $u['id'], 'DESTINATION_COUNTRY_MOVED', 'destination_countries', null, 'market',
                    $country . ': ' . DestinationMarkets::name((string) $row['market']), $country . ': ' . DestinationMarkets::name($market), $reason);
            }
            if ($secureChanged) {
                AuditLogRepository::log((int) $u['id'], 'DESTINATION_COUNTRY_SECURE_TERMS', 'destination_countries', null, 'secure_terms',
                    $country . ': ' . ((int) $row['secure_terms'] === 1 ? 'yes' : 'no'), $country . ': ' . ($secure === 1 ? 'yes' : 'no'), $reason);
            }
            DestinationMarkets::reset();
            Flash::set('success', $country . ' saved: ' . DestinationMarkets::name($market) . ' market' . ($secure === 1 ? ', Value only on secure payment terms.' : '.'));
        }
        header('Location: ' . $back);
    }

    /** A category's or a product's own % and margin per market (empty = the level above). */
    public function saveOverride(array $params): void
    {
        $u = self::user();
        $scope = (string) ($_POST['scope'] ?? '');
        $id = (int) ($_POST['scope_id'] ?? 0);
        $back = $scope === 'category' ? '/products/categories/' . $id . '?tab=markets#destination-markets' : '/products/' . $id . '?tab=pricing#destination-markets';
        if (!in_array($scope, ['category', 'product'], true) || $id <= 0) {
            Flash::set('error', 'Unknown category or product.');
            header('Location: /products');
            return;
        }
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $pdo = Database::connection();
        $before = DestinationMarkets::overrides($scope, $id);
        $changes = [];
        $rows = [];
        foreach (DestinationMarkets::markets() as $code => $m) {
            if ($code === DestinationMarkets::STANDARD) {
                continue;
            }
            $p = trim((string) ($_POST['price_pct'][$code] ?? ''));
            $g = trim((string) ($_POST['margin_pct'][$code] ?? ''));
            if (($err = DestinationMarkets::validate($p, $g, (string) $m['name'])) !== null) {
                Flash::set('error', $err);
                header('Location: ' . $back);
                return;
            }
            $np = $p === '' ? null : (float) $p;
            $ng = $g === '' ? null : (float) $g;
            $op = $before[$code]['price_pct'] ?? null;
            $og = $before[$code]['margin_pct'] ?? null;
            if ($np !== $op || $ng !== $og) {
                $changes[] = $m['name'] . ': ' . ($op === null ? 'empty' : DestinationMarkets::pctLabel($op)) . ' / ' . ($og ?? 'empty') . ' → '
                    . ($np === null ? 'empty' : DestinationMarkets::pctLabel($np)) . ' / ' . ($ng ?? 'empty');
            }
            $rows[$code] = [$np, $ng];
        }
        if ($changes === []) {
            Flash::set('success', 'Nothing changed.');
            header('Location: ' . $back);
            return;
        }
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
            header('Location: ' . $back);
            return;
        }
        $del = $pdo->prepare('DELETE FROM destination_market_overrides WHERE scope = :s AND scope_id = :i AND market = :m');
        $put = $pdo->prepare('INSERT INTO destination_market_overrides (scope, scope_id, market, price_pct, margin_pct, updated_by) VALUES (:s, :i, :m, :p, :g, :u)
                              ON DUPLICATE KEY UPDATE price_pct = VALUES(price_pct), margin_pct = VALUES(margin_pct), updated_by = VALUES(updated_by)');
        foreach ($rows as $code => [$p, $g]) {
            if ($p === null && $g === null) {
                $del->execute(['s' => $scope, 'i' => $id, 'm' => $code]);
            } else {
                $put->execute(['s' => $scope, 'i' => $id, 'm' => $code, 'p' => $p, 'g' => $g, 'u' => (int) $u['id']]);
            }
        }
        AuditLogRepository::log((int) $u['id'], 'DESTINATION_MARKET_OVERRIDE_CHANGED', $scope === 'category' ? 'product_categories' : 'catalog_products', $id, null, null, implode('; ', $changes), $reason);
        DestinationMarkets::reset();
        Flash::set('success', 'Destination markets saved: ' . implode('; ', $changes) . '.');
        header('Location: ' . $back);
    }

    /** The research report the bands come from (MD / ED). */
    public function research(array $params): void
    {
        $file = dirname(__DIR__, 3) . self::REPORT;
        $text = is_file($file) ? (string) file_get_contents($file) : '# Research report not found';
        View::render('pricing/market_research', ['html' => MarkdownLite::toHtml($text)]);
    }
}
