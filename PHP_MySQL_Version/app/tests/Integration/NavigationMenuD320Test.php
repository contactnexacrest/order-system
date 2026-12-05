<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\AssociateAdminController;
use App\Controllers\DashboardController;
use App\Controllers\OrderController;
use App\Services\Navigation;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-320 (11 Nov 2026, point 26): the left menu goes from about
 * 60 entries to 13; every page of a section shows that section's menu bar;
 * the order page gets a sticky bar of action buttons. One config,
 * src/Config/navigation.json (the same file in the Node stack), drives both
 * menus. Node twin: tests/integration/navigationMenuD320.test.js.
 */
final class NavigationMenuD320Test extends DbTestCase
{
    /** Every page the old left menu linked to, plus the pages it only reached through links inside other pages. */
    private const OLD_MENU_PAGES = [
        '/approvals', '/getting-started', '/reference-docs', '/sop', '/gallery', '/my-tasks',
        '/ca', '/ca/zoho-sync', '/products', '/clients', '/associates', '/agreements', '/orders', '/orders/archived',
        '/client-intake', '/pi-intake-review', '/reorder-requests', '/disputes', '/complaints', '/procurement', '/import', '/merchant',
        '/reports', '/reports/freight-cost', '/reports/suppliers', '/incentives/payouts', '/my-incentives', '/cockpit', '/audit-log',
        '/admin/setup-checklist', '/settings', '/admin/email-settings', '/holidays', '/hs-codes', '/logistics-partners', '/suppliers',
        '/ports', '/payment-presets', '/compliance-task-types', '/admin/dropdown-options', '/email-templates',
        '/watermarks', '/company-assets', '/signatories', '/admin/divisions', '/admin/gst-rates', '/admin/import-duty-rates',
        '/admin/departments', '/admin/task-types', '/admin/permissions', '/users', '/admin/field-protection', '/incentives/settings',
        '/admin/overrides', '/sample-data', '/admin/data-export', '/admin/backups', '/super-admin',
        '/admin/self-approval', '/test-mode',
        // Reached before only from links inside pages (the TDS register had no link at all).
        '/associates/tds', '/associates/registrations', '/associates/price-requests', '/associates/ladder', '/associates/access-levels',
        '/associates/new', '/reports/associates', '/products/categories', '/pricing/commission-levels',
        '/pricing/specifications', '/pricing/markets', '/products/fix-hs-codes', '/procurement/suppliers', '/admin/sop-access',
        '/settings/document-cleanup', '/port-routes', '/settings/remittance-reasons', '/settings/associate-tds', '/clients/create',
    ];

    /**
     * Decided bar (D-320 register): Procurement & suppliers has no "+ Add" entry; + Add supplier stays a button on the
     * Suppliers page, which shows the section's bar.
     */
    private const PAGE_BUTTON_ONLY = ['/suppliers/create'];

    /** D-362 (13 Nov 2026): reached only from the Products screen's link bar, not from a menu. */
    private const PRODUCTS_LINK_BAR_ONLY = ['/pricing/settings', '/products/price-rules'];

    /**
     * D-361: "Link suppliers" was removed from the Products menu bar and page, and new products come from
     * Procurement › Suppliers › + Add product — both routes are kept, unlinked from the menus.
     */
    private const ROUTE_KEPT_UNLINKED = ['/products/link-suppliers', '/products/create'];

    /**
     * Settings audit mockup s1 (5 Dec 2026, owner "approve all"): UI templates left Settings › Documents ▾; it is reached
     * from the Company page's Screen layout tab and still shows the Settings bar.
     */
    private const SETTINGS_COMPANY_LINK_ONLY = ['/ui-templates'];

    /**
     * Sheet a00 (owner "approve all", 5 Dec 2026): Approvals › Documents and E-mails open those tabs of the Approvals page;
     * My Reviews and the e-mail approval page stay reachable from the Review buttons and still show the Approvals bar.
     */
    private const APPROVALS_REVIEW_BUTTON_ONLY = ['/reviews', '/email-approvals'];

    private const ALL_FLAGS = [
        'superAdmin' => true, 'sopOpen' => true, 'approver' => true, 'mod_supplier_purchase' => true, 'mod_import_stock' => true,
        'mod_merchant_trade' => true, 'mod_associates' => true, 'mod_team_incentive' => true, 'div_gst' => true, 'div_import_duty' => true,
    ];

    /** D-379: every report-access fact true (an effective Super Admin: All for every report). */
    private static function allFlags(): array
    {
        $flags = self::ALL_FLAGS + ['report:any' => true];
        foreach (array_keys(\App\Services\ReportAccess::REPORTS) as $key) {
            $flags['report:' . $key] = true;
            foreach (['own', 'department', 'all'] as $level) {
                $flags['report:' . $key . ':' . $level] = true;
            }
        }
        return $flags;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
        $_SESSION = [];
        $_GET = [];
        parent::tearDown();
    }

    /** @return list<array<string,mixed>> every link of every menu bar */
    private static function leaves(): array
    {
        $out = [];
        foreach (Navigation::config()['sections'] as $section) {
            foreach ($section['items'] as $item) {
                foreach ($item['children'] ?? [$item] as $leaf) {
                    $out[] = $leaf + ['section' => $section['key']];
                }
            }
        }
        return $out;
    }

    private static function pathOf(string $href): string
    {
        return explode('#', explode('?', $href)[0])[0];
    }

    private function render(int $userId, string $path, callable $action): string
    {
        $_SESSION = ['_auth_user_id' => $userId];
        $_SERVER['REQUEST_URI'] = $path;
        \App\Services\PermissionService::resetCache();
        ob_start();
        try {
            $action();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testTheConfigIsTheSameFileInBothStacks(): void
    {
        $node = dirname(__DIR__, 4) . '/NODE_MySQL_Version/app/src/config/navigation.json';
        if (!is_file($node)) {
            self::markTestSkipped('the Node stack is not next to this one');
        }
        self::assertSame(
            (string) file_get_contents(dirname(__DIR__, 2) . '/src/Config/navigation.json'),
            (string) file_get_contents($node),
            'parity: one menu config, the same in both stacks'
        );
    }

    /** D-379 (15 Nov 2026): the Overview group gets "Sales targets" after Reports — 14 entries for whoever may open every page. */
    public function testTheLeftMenuHasFourteenEntriesInTheDecidedOrder(): void
    {
        $sections = Navigation::config()['sections'];
        self::assertSame(
            ['dashboard', 'approvals', 'tasks', 'orders', 'clients', 'associates', 'products', 'procurement', 'finance', 'reports', 'sales_targets', 'help', 'users', 'settings'],
            array_column($sections, 'key')
        );
        self::assertSame(
            ['Dashboard', 'Approvals', 'My tasks', 'Orders', 'Clients', 'Associates', 'Products', 'Procurement & suppliers', 'Finance & accounts', 'Reports', 'Sales targets', 'Help & SOP', 'Users & roles', 'Settings'],
            array_column($sections, 'label')
        );
        $built = Navigation::build(static fn (): bool => true, self::allFlags(), [], '/', []);
        self::assertCount(14, $built['sidebar']);
        self::assertSame('overview', Navigation::config()['sections'][10]['group'], 'Sales targets sits in the Overview group, after Reports');
        self::assertSame(['Work', 'Overview', 'Help', 'Admin'], array_values(array_filter(array_column($built['sidebar'], 'heading'))));
    }

    public function testEveryOldMenuPageIsStillReachableFromAMenuAndShowsItsSectionBar(): void
    {
        // A section without a menu bar of its own (Dashboard, My tasks) is reached from its left-menu entry.
        $sectionEntries = array_map(static fn (array $s): string => self::pathOf((string) $s['href']), array_filter(Navigation::config()['sections'], static fn (array $s): bool => !empty($s['href'])));
        $linked = array_unique(array_merge(array_map(static fn (array $l): string => self::pathOf((string) $l['href']), self::leaves()), $sectionEntries));
        foreach (self::OLD_MENU_PAGES as $page) {
            self::assertContains($page, $linked, "{$page} is in a section menu bar");
            self::assertNotNull(Navigation::sectionKeyFor($page), "{$page} belongs to a section, so its pages show the bar");
        }
        foreach (self::PAGE_BUTTON_ONLY as $page) {
            self::assertNotContains($page, $linked, "{$page} is a button on its section's page, not a menu link");
            self::assertSame('procurement', Navigation::sectionKeyFor($page), "{$page} shows the Procurement & suppliers bar");
        }
        foreach (self::PRODUCTS_LINK_BAR_ONLY as $page) {
            self::assertNotContains($page, $linked, "{$page} is a link on the Products screen, not a menu link");
            self::assertSame('products', Navigation::sectionKeyFor($page), "{$page} keeps Products highlighted");
        }
        // QA 13 Nov 2026 (D-361 stale test): no longer in any menu bar, but still part of Products.
        foreach (self::ROUTE_KEPT_UNLINKED as $page) {
            self::assertNotContains($page, $linked, "{$page} was removed from the menu (D-361)");
            self::assertSame('products', Navigation::sectionKeyFor($page), "{$page} keeps Products highlighted");
        }
        foreach (self::APPROVALS_REVIEW_BUTTON_ONLY as $page) {
            self::assertNotContains($page, $linked, "{$page} is opened from a Review button on the Approvals page");
            self::assertSame('approvals', Navigation::sectionKeyFor($page), "{$page} keeps the Approvals bar");
        }
        foreach (self::SETTINGS_COMPANY_LINK_ONLY as $page) {
            self::assertNotContains($page, $linked, "{$page} is linked from the Company page, not from Documents ▾");
            self::assertSame('settings', Navigation::sectionKeyFor($page), "{$page} keeps the Settings bar");
        }
        self::assertSame('dashboard', Navigation::build(static fn (): bool => true, self::allFlags(), [], '/', [])['currentKey']);
    }

    /** A menu link is shown exactly to those its route lets in: the same permissions, or Super Admin. */
    public function testEveryMenuLinkNeedsExactlyWhatItsRouteNeeds(): void
    {
        $routes = OrderPageActionsMatchPermissionsTest::routes();
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public_html/index.php');
        foreach (self::leaves() as $leaf) {
            $path = self::pathOf((string) $leaf['href']);
            $route = null;
            foreach ($routes as $r) {
                if ($r['method'] === 'GET' && preg_match($r['regex'], $path)) {
                    $route = $r;
                    break;
                }
            }
            self::assertNotNull($route, "{$path} has a page");
            $menu = $leaf['when']['any'] ?? null;
            if (str_starts_with((string) $leaf['href'], '/approvals?tab=')) {
                self::assertNull($route['permissions'], 'the Approvals page is open to everyone; a tab shows only to those who approve that kind');
                continue;
            }
            $sorted = static function (?array $a): ?array {
                if ($a !== null) {
                    sort($a);
                }
                return $a;
            };
            self::assertSame($sorted($route['permissions']), $sorted($menu), "{$leaf['href']}: menu condition = route permissions");
            // D-379: and the same report-access gate (report key and lowest level).
            self::assertSame([$route['report'], $route['reportMin']], [$leaf['when']['report'] ?? null, $leaf['when']['reportMin'] ?? null], "{$leaf['href']}: menu report condition = route report gate");
            if (in_array('superAdmin', $leaf['when']['flags'] ?? [], true)) {
                self::assertMatchesRegularExpression('#\$router->get\(\'' . preg_quote($path, '#') . '\',[^\n]*SuperAdminOnly#', $source, "{$path} is Super Admin only");
            }
        }
    }

    public function testAnEntryShowsOnlyWhenThePersonCanOpenAPageInItAndLinksToTheFirstOne(): void
    {
        $only = static fn (string ...$keys): \Closure => static fn (string $p): bool => in_array($p, $keys, true);

        $nothing = Navigation::build($only(), [], [], '/', []);
        self::assertSame(['dashboard', 'approvals', 'help'], array_column($nothing['sidebar'], 'key'), 'everyone: Dashboard, Approvals (their own document reviews) and Help');
        self::assertSame(['/', '/approvals?tab=documents', '/reference-docs'], array_column($nothing['sidebar'], 'href'), 'the first page that opens in the same tab');

        $ports = Navigation::build($only('manage_ports'), [], [], '/', []);
        self::assertSame(['dashboard', 'approvals', 'help', 'settings'], array_column($ports['sidebar'], 'key'));
        self::assertSame('/ports', $ports['sidebar'][3]['href']);

        // D-379: the Reports entry also needs report access (the facts the layout takes from ReportAccess::navFlags()).
        $viewer = Navigation::build($only('view_orders', 'view_clients', 'view_reports', 'view_audit_log'), ['report:any' => true, 'report:audit_log' => true], [], '/', []);
        self::assertSame(['dashboard', 'approvals', 'tasks', 'orders', 'clients', 'reports', 'help'], array_column($viewer['sidebar'], 'key'));
        $noReports = Navigation::build($only('view_orders', 'view_clients', 'view_reports', 'view_audit_log'), [], [], '/', []);
        self::assertNotContains('reports', array_column($noReports['sidebar'], 'key'), 'view_reports alone no longer shows Reports: every report is Off');
        $targets = Navigation::build($only(), ['report:sales_targets:department' => true], [], '/', []);
        self::assertContains('sales_targets', array_column($targets['sidebar'], 'key'), 'Sales targets at the Department level');
        self::assertSame('/sales-targets', $targets['sidebar'][array_search('sales_targets', array_column($targets['sidebar'], 'key'), true)]['href']);
        self::assertNotContains('sales_targets', array_column(Navigation::build($only(), ['report:sales_targets:own' => true], [], '/', [])['sidebar'], 'key'), 'Own is the Dashboard box only');

        // A module switched off (D-257) hides its pages; a Super Admin page needs the Super Admin.
        $buyer = Navigation::build($only('view_purchase_prices'), ['mod_import_stock' => false, 'mod_merchant_trade' => false], [], '/', []);
        self::assertNotContains('procurement', array_column($buyer['sidebar'], 'key'));
        $buyer = Navigation::build($only('view_purchase_prices'), ['mod_merchant_trade' => true], [], '/merchant', []);
        self::assertSame('/merchant', $buyer['sidebar'][array_search('procurement', array_column($buyer['sidebar'], 'key'), true)]['href']);
        $admin = Navigation::build(static fn (): bool => true, ['superAdmin' => false] + self::allFlags(), [], '/users', []);
        $labels = array_column($admin['bar']['items'], 'label');
        self::assertNotContains('Self-approval rules', $labels);
        self::assertContains('Roles and permissions', $labels);
    }

    public function testTheBarMarksThePageShownAndCarriesTheCounts(): void
    {
        $all = static fn (): bool => true;
        $active = static function (array $built): array {
            $out = [];
            foreach ($built['bar']['items'] as $item) {
                if ($item['active']) {
                    $out[] = $item['label'];
                    foreach ($item['children'] ?? [] as $child) {
                        if ($child['active']) {
                            $out[] = $child['label'];
                        }
                    }
                }
            }
            return $out;
        };
        self::assertSame(['Active'], $active(Navigation::build($all, self::allFlags(), [], '/orders/12', [])));
        self::assertSame(['Archived'], $active(Navigation::build($all, self::allFlags(), [], '/orders/archived', [])));
        self::assertSame(['Report'], $active(Navigation::build($all, self::allFlags(), [], '/reports/associates', [])), 'the longest prefix wins');
        // D-362: Global pricing settings is reached only from the Products link bar — no menu item is marked.
        self::assertSame([], $active(Navigation::build($all, self::allFlags(), [], '/pricing/settings', [])));
        self::assertSame(['Prices'], $active(Navigation::build($all, self::allFlags(), [], '/approvals', ['tab' => 'prices'])));
        self::assertSame(['All'], $active(Navigation::build($all, self::allFlags(), [], '/approvals', [])));
        self::assertNull(Navigation::sectionKeyFor('/cafin'), '"/ca" never covers "/cafin"');
        // D-379 cosmetic follow-up (16 Nov 2026): a role's Reports tab, its preview and a person's report extras sit under Users & roles.
        foreach (['/admin/roles/3/reports', '/admin/roles/3/reports/preview', '/admin/roles/3/permissions', '/users/5/report-extras'] as $page) {
            self::assertSame('users', Navigation::sectionKeyFor($page), "{$page} highlights Users & roles");
        }

        $built = Navigation::build($all, self::ALL_FLAGS, ['associateRegistrations' => 2, 'approvals' => 5, 'myTasks' => 3, 'settingsExpiry' => 1], '/associates', []);
        $items = array_column($built['bar']['items'], 'count', 'label');
        self::assertSame(2, $items['Registrations']);
        $side = array_column($built['sidebar'], 'count', 'key');
        self::assertSame(5, $side['approvals']);
        self::assertSame(3, $side['tasks']);
        self::assertSame(1, $side['settings']);
        self::assertSame(0, $side['orders']);
    }

    public function testThePagesDrawTheMenusFromTheConfig(): void
    {
        $admin = $this->createTestUser('Admin');

        $dashboard = $this->render($admin, '/', static fn () => (new DashboardController())->index([]));
        self::assertSame(13, substr_count($dashboard, ' data-nav="'), 'the short left menu');
        self::assertStringNotContainsString('class="section-nav"', $dashboard, 'the dashboard has no section bar');
        self::assertStringNotContainsString('class="nav-group"', $dashboard, 'the old drop-down groups are gone');

        $associates = $this->render($admin, '/associates', static fn () => (new AssociateAdminController())->index([]));
        self::assertStringContainsString('<nav class="section-nav" aria-label="Associates menu" data-section="associates">', $associates);
        self::assertStringContainsString('href="/associates/tds">TDS register', $associates, 'the TDS register now has a link');
        self::assertStringContainsString('href="/associates" class="active" aria-current="page">All associates', $associates);
        self::assertStringContainsString('href="/associates" class="active" data-nav="associates"', $associates, 'the left-menu entry is marked too');

        $viewer = $this->createTestUser('Viewer / Auditor');
        $clients = $this->render($viewer, '/clients', static fn () => (new \App\Controllers\ClientController())->index([]));
        self::assertStringContainsString('data-section="clients"', $clients);
        self::assertStringNotContainsString('href="/clients/create"', $clients, 'Viewer cannot add a client, so no "+ Add client"');
    }

    public function testTheOrderPageHasAStickyActionBarInsteadOfTheGreyLink(): void
    {
        $admin = $this->createTestUser('Admin');
        $orderId = $this->createTestOrder($this->createTestClient());
        $page = $this->render($admin, '/orders/' . $orderId, static fn () => (new OrderController())->show(['id' => (string) $orderId]));
        $start = strpos($page, 'data-testid="order-action-bar"');
        self::assertNotFalse($start);
        $bar = substr($page, $start, (int) strpos($page, '<div class="card page-wide">', $start) - $start);
        self::assertStringContainsString('href="/orders/' . $orderId . '/edit">Edit order</a>', $bar);
        self::assertStringContainsString('href="#document-review-approval">Documents</a>', $bar);
        self::assertStringContainsString('href="/reports/order/' . $orderId . '">Full report</a>', $bar);
        self::assertStringContainsString('action="/orders/' . $orderId . '/duplicate"', $bar);
        self::assertStringContainsString('Request cancellation&hellip;</button>', $bar);
        self::assertStringContainsString('href="/orders/' . $orderId . '/audit-log">Audit trail</a>', $bar);
        self::assertStringNotContainsString('Edit Order Details', $page);
        self::assertSame(1, substr_count($page, 'action="/orders/' . $orderId . '/duplicate"'), 'Duplicate order lives in the bar only');
        self::assertStringContainsString('id="request-cancellation-btn"', $page, 'More › Request cancellation runs the existing request form');

        $viewer = $this->createTestUser('Viewer / Auditor');
        $page = $this->render($viewer, '/orders/' . $orderId, static fn () => (new OrderController())->show(['id' => (string) $orderId]));
        self::assertStringContainsString('data-testid="order-action-bar"', $page);
        self::assertStringNotContainsString('/edit">Edit order</a>', $page);
        self::assertStringNotContainsString('/duplicate"', $page);
        self::assertStringNotContainsString('Request cancellation&hellip;</button>', $page);
    }

    /** CSS: the bars stay at the top while scrolling (order page, client and associate pages). */
    public function testTheMainButtonsStickToTheTop(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public_html/assets/css/app.css');
        self::assertMatchesRegularExpression('/\.order-action-bar,\.sticky-actions\{position:sticky;top:0;/', $css);
        $views = dirname(__DIR__, 2) . '/views';
        self::assertStringContainsString('class="btn-row sticky-actions"', (string) file_get_contents($views . '/clients/show.php'));
        self::assertStringContainsString('class="page-header-row sticky-actions"', (string) file_get_contents($views . '/associates/show.php'));
    }

    /** D-487 (owner 4 Dec 2026): each left-menu section shows the total of its bar's counts — only what the person can open. */
    public function testEachSectionShowsTheTotalOfItsBar(): void
    {
        $counts = ['clientIntake' => 4, 'piIntake' => 1, 'reorderRequests' => 2, 'disputesOpen' => 1, 'complaintsOpen' => 3, 'associateRegistrations' => 2, 'priceRequests' => 5, 'approvals' => 7];
        $find = static fn (array $built, string $key): ?array => array_values(array_filter($built['sidebar'], static fn (array $e): bool => $e['key'] === $key))[0] ?? null;
        $all = Navigation::build(static fn (): bool => true, self::allFlags() + ['div_export' => true], $counts, '/', []);
        self::assertSame(11, $find($all, 'orders')['count'], '4 + 1 + 2 + 1 + 3');
        self::assertSame(7, $find($all, 'approvals')['count'], 'a section with its own count keeps it');
        self::assertSame(7, $find($all, 'associates')['count'], 'registrations 2 + price requests 5');
        self::assertSame(5, $find($all, 'products')['count']);
        self::assertSame(0, $find($all, 'clients')['count']);
        $sales = Navigation::build(static fn (string $p): bool => in_array($p, ['manage_orders', 'view_orders'], true), self::allFlags() + ['div_export' => true], $counts, '/', []);
        self::assertSame(7, $find($sales, 'orders')['count'], 'no dispute or complaint permission: 4 + 1 + 2 only');
    }

    /** @return list<string> the labels marked active in a section's bar for this page */
    private static function activeLabels(string $path, array $query = []): array
    {
        $bar = Navigation::build(static fn (): bool => true, self::allFlags() + ['div_export' => true], [], $path, $query)['bar'];
        $out = [];
        foreach ($bar['items'] ?? [] as $item) {
            foreach ($item['children'] ?? [$item] as $leaf) {
                if (!empty($leaf['active'])) {
                    $out[] = (string) $leaf['label'];
                }
            }
        }
        return $out;
    }

    /** Sheet a00 fixes (owner "approve all and fix all bugs too", 5 Dec 2026). */
    public function testApprovalsDocumentsAndEmailsOpenTheirTabsAndStayMarkedOnTheReviewPages(): void
    {
        $leaves = array_column(array_filter(self::leaves(), static fn (array $l): bool => $l['section'] === 'approvals'), 'href', 'label');
        self::assertSame('/approvals?tab=documents', $leaves['Documents']);
        self::assertSame('/approvals?tab=emails', $leaves['E-mails']);
        self::assertSame(['Documents'], self::activeLabels('/approvals', ['tab' => 'documents']));
        self::assertSame(['E-mails'], self::activeLabels('/approvals', ['tab' => 'emails']));
        self::assertSame(['All'], self::activeLabels('/approvals', []));
        self::assertSame(['Documents'], self::activeLabels('/reviews'), 'My Reviews (opened from a Review button) keeps Documents marked');
        self::assertSame(['E-mails'], self::activeLabels('/email-approvals'));
    }

    public function testAnOrdersDisputesAndComplaintsPagesMarkDisputesAndComplaintsNotActive(): void
    {
        self::assertSame(['Disputes'], self::activeLabels('/orders/42/disputes'));
        self::assertSame(['Complaints'], self::activeLabels('/orders/42/complaints'));
        self::assertSame(['Active'], self::activeLabels('/orders/42'));
        self::assertSame(['Active'], self::activeLabels('/orders'));
        self::assertSame(['Disputes'], self::activeLabels('/disputes'));
    }

    public function testAssociatesPayoutsOpensTheAssociatesTabOfThePayoutsPage(): void
    {
        $associates = array_column(array_filter(self::leaves(), static fn (array $l): bool => $l['section'] === 'associates'), 'href', 'label');
        self::assertSame('/incentives/payouts#payouts-associates', $associates['Payouts']);
        $finance = array_column(array_filter(self::leaves(), static fn (array $l): bool => $l['section'] === 'finance'), 'href', 'label');
        self::assertSame('/incentives/payouts', $finance['Incentive payouts']);
    }
}
