<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockup a11): Users & roles and My account.
 * Users: link tabs with counts, a Find box, "+ Add user" opens the create form at the top (#create-user), Edit + a red
 * outline Deactivate, a Protected badge instead of the long paragraph. User edit, Roles and permissions, Field protection
 * and My account: D-472 tabs, navy buttons only, every POST returns to its tab. Self-approval: one table.
 * Bug fix: Field protection showed the raw database key ("legal_name") as the field name.
 * Node twin: usersRolesRedesignA11.test.js.
 */
final class UsersRolesRedesignA11Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $md;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__a11-routes-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::router();
        $this->md = $this->createTestUser('Managing Director');
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        parent::tearDown();
    }

    private function get(string $path): string
    {
        Flash::pull();
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        $_GET = [];
        $q = parse_url($path, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $_GET);
        }
        http_response_code(200);
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch('GET', (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $body = (string) ob_get_clean();
        }
        return $body;
    }

    /** The page's own card (the layout's menu holds other buttons). */
    private static function main(string $html): string
    {
        $start = strpos($html, '<main');
        $end = strrpos($html, '</main>');
        return $start !== false && $end !== false ? substr($html, $start, $end - $start) : $html;
    }

    private static function assertNoOffStandardButtons(string $html): void
    {
        self::assertDoesNotMatchRegularExpression('/class="[^"]*\bbtn-(success|accent|warning)\b/', $html);
        self::assertDoesNotMatchRegularExpression('/class="[^"]*\bbtn-danger\b(?!-)/', $html, 'no filled red buttons');
    }

    public function testUsersListHasLinkTabsFindBoxAddUserFoldAndOutlineDeactivate(): void
    {
        $html = self::main($this->get('/users'));
        self::assertMatchesRegularExpression('/<a class="tab-btn" href="\/users\?status=active" aria-selected="true"[^>]*>Active <span class="portal-count">\d+<\/span>/', $html);
        self::assertStringContainsString('href="/users?status=inactive" aria-selected="false"', $html);
        self::assertStringContainsString('href="/users?status=archived" aria-selected="false"', $html);
        self::assertStringContainsString('data-table-filter="#users-list"', $html);
        // The menu's "+ Add user" goes to /users#create-user: that id is a fold at the top, which app.js opens.
        self::assertMatchesRegularExpression('/<details class="collapsible-section" id="create-user">/', $html);
        self::assertLessThan(strpos($html, 'id="users-list"'), strpos($html, 'id="create-user"'), 'the create form is above the list');
        self::assertStringContainsString('placeholder="e.g., +91-0000000000"', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Deactivate</button>', $html);
        self::assertStringContainsString('More &#9662;', $html);
        self::assertStringNotContainsString('Protected — cannot be edited', $html);
        self::assertNoOffStandardButtons($html);
    }

    public function testUserEditIsTabbedAndEveryPostReturnsToItsTab(): void
    {
        $clerk = $this->createTestUser('Export Executive');
        $html = self::main($this->get("/users/{$clerk}/edit"));
        foreach (['user-details' => 'Details', 'departments' => 'Departments', 'user-security' => 'Security'] as $id => $label) {
            self::assertStringContainsString('data-tab-target="' . $id . '"', $html);
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertStringContainsString('<div class="card page-wide" data-page-tabs data-user-edit>', $html);
        self::assertStringNotContainsString('Back to Users', $html);
        self::assertNoOffStandardButtons($html);
        // The redirects after each POST name an id inside its tab.
        $src = static fn (string $f): string => (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/' . $f);
        self::assertStringContainsString('/edit#user-security', $src('UserController.php'));
        self::assertStringContainsString('/edit#user-brand', $src('BrandController.php'));
        self::assertStringContainsString('/edit#user-division', $src('DivisionController.php'));
        self::assertStringContainsString('/edit#departments', $src('DepartmentAdminController.php'));
    }

    public function testRolesAndPermissionsHasTabsPlainNamesAndNoDeveloperNote(): void
    {
        $html = self::main($this->get('/admin/permissions'));
        foreach (['perm-roles', 'perm-matrix', 'perm-definitions', 'perm-extras'] as $id) {
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertStringContainsString('data-table-filter="#perm-matrix-table"', $html);
        self::assertStringContainsString('Manage users<span class="cell-sub">manage_users</span>', $html);
        self::assertStringNotContainsString('a developer still has to add a check', $html);
        self::assertStringContainsString('class="btn-sm btn-danger-outline">Delete</button>', $html);
        self::assertNoOffStandardButtons($html);
        $one = self::main($this->get('/admin/permissions?matrix_role=' . rawurlencode('Export Executive')));
        $matrix = substr($one, (int) strpos($one, 'id="perm-matrix-table"'));
        $matrix = substr($matrix, 0, (int) strpos($matrix, '</table>'));
        self::assertStringContainsString('<th>Export Executive</th>', $matrix);
        self::assertStringNotContainsString('<th>Managing Director</th>', $matrix);
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/PermissionAdminController.php');
        self::assertStringContainsString("/admin/permissions#perm-extras", $src);
        self::assertStringContainsString("/admin/permissions#perm-definitions", $src);
    }

    public function testFieldProtectionShowsPlainNamesNotDatabaseKeys(): void
    {
        $html = self::main($this->get('/admin/field-protection'));
        // Bug: the row printed "legal_name" as the field's name. Now the plain name, the key small and grey under it.
        self::assertStringContainsString('Legal company name<span class="cell-sub">legal_name</span>', $html);
        self::assertDoesNotMatchRegularExpression('/<td>legal_name<\/td>/', $html);
        // The POSTed record label stays the key, unchanged.
        self::assertStringContainsString('name="record_label" value="legal_name"', $html);
        foreach (['fp-pending', 'fp-company-settings', 'fp-tc-clauses', 'fp-payment-presets', 'fp-history'] as $id) {
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertStringNotContainsString('even at the database level', $html);
        self::assertStringNotContainsString('One shared mechanism', $html);
        self::assertMatchesRegularExpression('/<summary class="btn-sm btn-secondary">(Protect|Unprotect)…<\/summary>/', $html);
        self::assertNoOffStandardButtons($html);
    }

    public function testSelfApprovalIsOneTableWithTheSameFieldNamesAndNoDecisionNumbers(): void
    {
        \App\Config\Database::connection()->exec("UPDATE users SET is_super_admin = 1 WHERE id = {$this->md}");
        $html = self::main($this->get('/admin/self-approval'));
        self::assertStringContainsString('id="self-approval-matrix"', $html);
        self::assertSame(1, substr_count($html, '<table'), 'one table, not a grid per rule');
        self::assertMatchesRegularExpression('/<tr id="rule-payment_terms">/', $html);
        self::assertMatchesRegularExpression('/name="payment_terms\[\]" value="\d+"/', $html);
        self::assertDoesNotMatchRegularExpression('/\(D-\d+\)/', $html);
    }

    public function testMyAccountIsFullWidthWithTabsAndNavySaves(): void
    {
        $html = self::main($this->get('/account'));
        self::assertStringNotContainsString('card-narrow', $html);
        foreach (['account-signature', 'account-notifications', 'account-look', 'account-security'] as $id) {
            self::assertStringContainsString('id="' . $id . '" data-page-tab-panel', $html);
        }
        self::assertNoOffStandardButtons($html);
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/AccountController.php');
        foreach (['#account-signature', '#account-notifications', '#account-look', '#change-password'] as $frag) {
            self::assertStringContainsString("/account{$frag}'", $src);
        }
        self::assertStringNotContainsString("header('Location: /account');", $src);
    }

    public function testDepartmentsAndTaskTypesUseNavyButtons(): void
    {
        $dept = self::main($this->get('/admin/departments'));
        self::assertNoOffStandardButtons($dept);
        self::assertStringContainsString('<summary>How it works</summary>', $dept);
        self::assertNoOffStandardButtons(self::main($this->get('/admin/task-types')));
    }
}
