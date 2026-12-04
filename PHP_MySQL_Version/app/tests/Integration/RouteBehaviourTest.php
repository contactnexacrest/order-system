<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;
use App\Tests\Support\PricingFixtures;

/**
 * QA Round 6, Batch 5 (R5-14): QA found 124 routes that no PHPUnit, Jest or
 * e2e test exercised. RouteMatrixTest already proves every one of them
 * refuses a user without the permission; this drives each of them through
 * the real Router and middleware as a user who holds the permission and
 * checks what the route actually does — the record changed, the audit row
 * written, the page shown — and that a missing id is answered as not found
 * with nothing written. The Node suite has the same test
 * (routeBehaviour.test.js).
 */
final class RouteBehaviourTest extends DbTestCase
{
    use PricingFixtures;

    private static ?Router $router = null;
    private int $holder;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__route-behaviour-build__';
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
        // A Super Admin holds every permission (PermissionService), so one
        // user reaches every route below.
        $this->holder = $this->createTestUser('Admin');
        Database::connection()->exec("UPDATE users SET is_super_admin = 1, name = 'Route Holder' WHERE id = {$this->holder}");
        $this->signIn($this->holder);
    }

    protected function tearDown(): void
    {
        Flash::pull();
        Flash::pullOld();
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_FILES = [];
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        http_response_code(200);
        self::resetPricingSettings();
        parent::tearDown();
    }

    private function signIn(int $userId): void
    {
        $_SESSION = ['_auth_user_id' => $userId, '_session_version' => AuthService::sessionVersion() ?? 0];
        PermissionService::resetCache();
    }

    /**
     * One request through the real Router.
     *
     * @return array{code: int, body: string, flash: ?string, type: ?string}
     */
    private function call(string $method, string $path, array $post = []): array
    {
        Flash::pull();
        $_SESSION['_auth_user_id'] ??= $this->holder;
        $_POST = $method === 'POST' ? $post + ['_csrf' => Csrf::token()] : [];
        $_GET = [];
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        http_response_code(200);
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch($method, (string) parse_url($path, PHP_URL_PATH));
        } finally {
            $body = (string) ob_get_clean();
        }
        $flash = Flash::pull()[0] ?? null;
        return ['code' => (int) http_response_code(), 'body' => $body, 'flash' => $flash['message'] ?? null, 'type' => $flash['type'] ?? null];
    }

    private function value(string $sql): mixed
    {
        $v = Database::connection()->query($sql)->fetchColumn();
        return $v === false ? null : $v;
    }

    private function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        Database::connection()->prepare("INSERT INTO {$table} (" . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')')->execute($row);
        return (int) Database::connection()->lastInsertId();
    }

    private function audits(string $action, ?int $entityId = null): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM audit_log WHERE action_type = '{$action}'" . ($entityId === null ? '' : " AND entity_id = {$entityId}"));
    }

    private function assertPage(array $r, string $marker, string $route): void
    {
        self::assertSame(200, $r['code'], $route);
        self::assertStringContainsString($marker, $r['body'], $route);
    }

    private function assertDone(array $r, string $route, string $flashContains = ''): void
    {
        self::assertLessThan(400, $r['code'], "{$route}: {$r['body']}");
        self::assertSame('success', $r['type'], "{$route}: {$r['flash']}");
        if ($flashContains !== '') {
            self::assertStringContainsString($flashContains, (string) $r['flash'], $route);
        }
    }

    private function tmpFile(string $ext, string $bytes): string
    {
        $path = sys_get_temp_dir() . '/route-behaviour-' . bin2hex(random_bytes(4)) . '.' . $ext;
        file_put_contents($path, $bytes);
        return $path;
    }

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

    // ---------------------------------------------------------------- ports, routes, presets

    public function testPortsAndPortRoutes(): void
    {
        $port = $this->insert('ports', ['name' => 'Route Test Port', 'city' => 'Testcity', 'country' => 'India', 'port_role' => 'loading', 'is_active' => 1]);
        $this->assertPage($this->call('GET', '/ports/create'), 'name="port_role"', 'GET /ports/create');
        $this->assertPage($this->call('GET', "/ports/{$port}/edit"), 'Route Test Port', 'GET /ports/{id}/edit');

        $r = $this->call('POST', "/ports/{$port}/update", ['name' => 'Route Test Port B', 'city' => 'Testcity', 'country' => 'India', 'port_role' => 'loading']);
        $this->assertDone($r, 'POST /ports/{id}/update');
        self::assertSame('Route Test Port B', $this->value("SELECT name FROM ports WHERE id = {$port}"));
        self::assertSame(1, $this->audits('PORT_UPDATED', $port));

        $this->assertDone($this->call('POST', "/ports/{$port}/toggle"), 'POST /ports/{id}/toggle');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM ports WHERE id = {$port}"));
        self::assertSame(1, $this->audits('PORT_DEACTIVATED', $port));
        $this->call('POST', "/ports/{$port}/toggle");

        $defaults = Database::connection()->query('SELECT id FROM ports WHERE is_default = 1')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertDone($this->call('POST', "/ports/{$port}/set-default"), 'POST /ports/{id}/set-default');
        self::assertSame(1, (int) $this->value("SELECT is_default FROM ports WHERE id = {$port}"));
        self::assertSame(1, $this->audits('PORT_DEFAULT_CHANGED', $port));
        // Later tests create orders with the seeded default ports.
        Database::connection()->exec('UPDATE ports SET is_default = 0');
        if ($defaults !== []) {
            Database::connection()->exec('UPDATE ports SET is_default = 1 WHERE id IN (' . implode(',', array_map('intval', $defaults)) . ')');
        }

        $discharge = $this->insert('ports', ['name' => 'Route Test Discharge', 'port_role' => 'discharge', 'is_active' => 1]);
        $route = $this->insert('port_routes', ['port_of_loading_id' => $port, 'port_of_discharge_id' => $discharge, 'sailing_days_min' => 10, 'sailing_days_max' => 14]);
        $this->assertPage($this->call('GET', '/port-routes/create'), 'name="port_of_loading_id"', 'GET /port-routes/create');
        $this->assertPage($this->call('GET', "/port-routes/{$route}/edit"), 'Route Test Discharge', 'GET /port-routes/{id}/edit');
        $r = $this->call('POST', "/port-routes/{$route}/update", ['port_of_loading_id' => $port, 'port_of_discharge_id' => $discharge, 'sailing_days_min' => '12', 'sailing_days_max' => '16']);
        $this->assertDone($r, 'POST /port-routes/{id}/update');
        self::assertSame(16, (int) $this->value("SELECT sailing_days_max FROM port_routes WHERE id = {$route}"));
        self::assertSame(1, $this->audits('PORT_ROUTE_UPDATED', $route));
    }

    public function testPaymentPresets(): void
    {
        $currency = (int) $this->value("SELECT id FROM currencies WHERE code = 'USD'");
        $form = static fn (string $name): array => [
            'preset_name' => $name, 'advance_trigger_text' => 'On order confirmation', 'payment_method' => 'CASH_ADVANCE',
            'balance_trigger_option' => 'A_BEFORE_SHIPMENT', 'balance_trigger_wording' => 'Balance {days} days before shipment',
            'advance_pct' => '30', 'balance_pct' => '70', 'balance_days' => '7', 'currency_id' => (string) $currency,
        ];
        $this->assertPage($this->call('GET', '/payment-presets'), 'Standard', 'GET /payment-presets');
        $this->assertPage($this->call('GET', '/payment-presets/create'), 'name="preset_name"', 'GET /payment-presets/create');

        $r = $this->call('POST', '/payment-presets', $form('Route Test Preset'));
        $this->assertDone($r, 'POST /payment-presets', '30% advance');
        $id = (int) $this->value("SELECT id FROM payment_presets WHERE preset_name = 'Route Test Preset'");
        self::assertGreaterThan(0, $id);
        self::assertSame(1, $this->audits('PAYMENT_PRESET_ADDED', $id));

        $this->assertPage($this->call('GET', "/payment-presets/{$id}/edit"), 'Route Test Preset', 'GET /payment-presets/{id}/edit');
        $this->assertDone($this->call('POST', "/payment-presets/{$id}/update", $form('Route Test Preset B')), 'POST /payment-presets/{id}/update');
        self::assertSame('Route Test Preset B', $this->value("SELECT preset_name FROM payment_presets WHERE id = {$id}"));
        self::assertSame(1, $this->audits('PAYMENT_PRESET_UPDATED', $id));

        $this->assertDone($this->call('POST', "/payment-presets/{$id}/toggle"), 'POST /payment-presets/{id}/toggle');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM payment_presets WHERE id = {$id}"));
        self::assertSame(1, $this->audits('PAYMENT_PRESET_DEACTIVATED', $id));
    }

    // ---------------------------------------------------------------- directories and lists

    public function testLogisticsPartnersComplianceTaskTypesAndHolidays(): void
    {
        $partner = $this->insert('logistics_partners', ['partner_name' => 'Route Test Freight Co', 'service_type' => 'freight_forwarder', 'is_active' => 1]);
        $this->assertPage($this->call('GET', "/logistics-partners/{$partner}/edit"), 'Route Test Freight Co', 'GET /logistics-partners/{id}/edit');
        $this->assertDone($this->call('POST', "/logistics-partners/{$partner}/toggle"), 'POST /logistics-partners/{id}/toggle');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM logistics_partners WHERE id = {$partner}"));
        self::assertSame(1, $this->audits('LOGISTICS_PARTNER_DEACTIVATED', $partner));
        $this->assertDone($this->call('POST', "/logistics-partners/{$partner}/delete"), 'POST /logistics-partners/{id}/delete');
        self::assertNull($this->value("SELECT id FROM logistics_partners WHERE id = {$partner}"));
        self::assertSame(1, $this->audits('LOGISTICS_PARTNER_DELETED', $partner));

        $task = $this->insert('compliance_task_types', ['name' => 'Route Test Task', 'is_active' => 1]);
        $this->assertPage($this->call('GET', '/compliance-task-types/create'), 'name="name"', 'GET /compliance-task-types/create');
        $this->assertPage($this->call('GET', "/compliance-task-types/{$task}/edit"), 'Route Test Task', 'GET /compliance-task-types/{id}/edit');
        $this->assertDone($this->call('POST', "/compliance-task-types/{$task}/update", ['name' => 'Route Test Task B']), 'POST /compliance-task-types/{id}/update');
        self::assertSame('Route Test Task B', $this->value("SELECT name FROM compliance_task_types WHERE id = {$task}"));
        self::assertSame(1, $this->audits('COMPLIANCE_TASK_TYPE_UPDATED', $task));
        $this->assertDone($this->call('POST', "/compliance-task-types/{$task}/delete"), 'POST /compliance-task-types/{id}/delete');
        self::assertNull($this->value("SELECT id FROM compliance_task_types WHERE id = {$task}"));
        self::assertSame(1, $this->audits('COMPLIANCE_TASK_TYPE_DELETED', $task));

        $holiday = $this->insert('company_holidays', ['holiday_date' => '2031-01-26', 'description' => 'Route Test Day']);
        $this->assertDone($this->call('POST', "/holidays/{$holiday}/update", ['holiday_date' => '2031-01-27', 'description' => 'Route Test Day B']), 'POST /holidays/{id}/update');
        self::assertSame('2031-01-27', $this->value("SELECT holiday_date FROM company_holidays WHERE id = {$holiday}"));
        $this->assertDone($this->call('POST', "/holidays/{$holiday}/delete"), 'POST /holidays/{id}/delete');
        self::assertNull($this->value("SELECT id FROM company_holidays WHERE id = {$holiday}"));
        self::assertSame(1, $this->audits('HOLIDAY_REMOVED', $holiday));
    }

    public function testHsCodes(): void
    {
        $code = $this->insert('hs_codes', ['code' => '99887766', 'description' => 'Route test goods', 'is_active' => 1]);
        $this->assertDone($this->call('POST', "/hs-codes/{$code}/toggle"), 'POST /hs-codes/{id}/toggle');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM hs_codes WHERE id = {$code}"));
        self::assertSame(1, $this->audits('HS_CODE_TOGGLED', $code));
        $this->assertDone($this->call('POST', "/hs-codes/{$code}/delete"), 'POST /hs-codes/{id}/delete');
        self::assertNull($this->value("SELECT id FROM hs_codes WHERE id = {$code}"));
        self::assertSame(1, $this->audits('HS_CODE_DELETED', $code));

        $this->call('POST', '/hs-codes/bulk-import', ['bulk_codes' => "99887711, Route bulk one\n99887712, Route bulk two"]);
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM hs_codes WHERE code IN ('99887711', '99887712')"));
        self::assertSame(1, $this->audits('HS_CODE_BULK_IMPORTED'));

        $this->call('POST', '/hs-codes/product-guide', ['bulk_guide' => "Route guide product\t99887711\ta note"]);
        $guide = (int) $this->value("SELECT id FROM hs_code_product_examples WHERE product_description = 'Route guide product'");
        self::assertGreaterThan(0, $guide);
        self::assertSame(1, $this->audits('HS_CODE_GUIDE_IMPORTED'));
        $this->assertDone($this->call('POST', "/hs-codes/product-guide/{$guide}/delete"), 'POST /hs-codes/product-guide/{id}/delete');
        self::assertNull($this->value("SELECT id FROM hs_code_product_examples WHERE id = {$guide}"));
        self::assertSame(1, $this->audits('HS_CODE_GUIDE_DELETED', $guide));
    }

    public function testReferenceLibrary(): void
    {
        $category = $this->insert('reference_library_categories', ['name' => 'Route Test Category']);
        $this->assertDone($this->call('POST', "/reference-docs/categories/{$category}/update", ['name' => 'Route Test Category B', 'required_permission' => '']), 'POST /reference-docs/categories/{id}/update');
        self::assertSame('Route Test Category B', $this->value("SELECT name FROM reference_library_categories WHERE id = {$category}"));
        self::assertSame(1, $this->audits('REFERENCE_LIBRARY_CATEGORY_UPDATED', $category));
        $this->assertDone($this->call('POST', "/reference-docs/categories/{$category}/delete"), 'POST /reference-docs/categories/{id}/delete');
        self::assertNull($this->value("SELECT id FROM reference_library_categories WHERE id = {$category}"));
        self::assertSame(1, $this->audits('REFERENCE_LIBRARY_CATEGORY_DELETED', $category));

        $doc = $this->insert('reference_library_documents', ['title' => 'Route Test Reference', 'content' => 'Body text']);
        $this->assertPage($this->call('GET', '/reference-docs/custom/create'), 'name="title"', 'GET /reference-docs/custom/create');
        $this->assertPage($this->call('GET', "/reference-docs/custom/{$doc}/edit"), 'Route Test Reference', 'GET /reference-docs/custom/{id}/edit');
        $this->assertDone($this->call('POST', "/reference-docs/custom/{$doc}/delete"), 'POST /reference-docs/custom/{id}/delete');
        self::assertNull($this->value("SELECT id FROM reference_library_documents WHERE id = {$doc}"));
        self::assertSame(1, $this->audits('REFERENCE_LIBRARY_DOC_DELETED', $doc));
    }

    // ---------------------------------------------------------------- users, roles, permissions

    public function testUsers(): void
    {
        $role = (int) $this->value("SELECT id FROM roles WHERE name = 'Logistics Executive'");
        $r = $this->call('POST', '/users/create', ['name' => 'Route Test Person', 'email' => 'route-test-person@nexacrest.test', 'phone' => '', 'role_id' => (string) $role]);
        $this->assertDone($r, 'POST /users/create', 'temporary password');
        $user = (int) $this->value("SELECT id FROM users WHERE email = 'route-test-person@nexacrest.test'");
        self::assertSame(1, $this->audits('USER_CREATED', $user));

        $this->assertPage($this->call('GET', "/users/{$user}/edit"), 'route-test-person@nexacrest.test', 'GET /users/{id}/edit');
        $this->assertDone($this->call('POST', "/users/{$user}/update", ['name' => 'Route Test Person B', 'email' => 'route-test-person@nexacrest.test', 'phone' => '', 'role_id' => (string) $role]), 'POST /users/{id}/update');
        self::assertSame('Route Test Person B', $this->value("SELECT name FROM users WHERE id = {$user}"));

        $this->assertDone($this->call('POST', "/users/{$user}/toggle-active"), 'POST /users/{id}/toggle-active');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM users WHERE id = {$user}"));

        Database::connection()->exec("UPDATE users SET is_archived = 1 WHERE id = {$user}");
        $this->assertDone($this->call('POST', "/users/{$user}/unarchive"), 'POST /users/{id}/unarchive');
        self::assertSame(0, (int) $this->value("SELECT is_archived FROM users WHERE id = {$user}"));
        self::assertSame(1, $this->audits('USER_UNARCHIVED', $user));

        $r = $this->call('POST', "/users/{$this->holder}/toggle-active");
        self::assertSame("You can't deactivate your own account.", $r['flash'], 'own account refused');
    }

    public function testRolesAndPermissions(): void
    {
        $pdo = Database::connection();
        $role = $this->insert('roles', ['name' => 'Route Test Role', 'description' => 'Test only', 'is_system_role' => 0]);
        $this->assertPage($this->call('GET', "/admin/roles/{$role}/edit"), 'Route Test Role', 'GET /admin/roles/{id}/edit');
        $this->assertDone($this->call('POST', "/admin/roles/{$role}/delete"), 'POST /admin/roles/{id}/delete');
        self::assertNull($this->value("SELECT id FROM roles WHERE id = {$role}"));
        self::assertSame(1, $this->audits('ROLE_DELETED', $role));

        $permission = $this->insert('permissions', ['permission_key' => 'route_test_permission', 'name' => 'Route Test Permission', 'is_system_permission' => 0]);
        $this->assertPage($this->call('GET', "/admin/permission-definitions/{$permission}/edit"), 'Route Test Permission', 'GET /admin/permission-definitions/{id}/edit');
        $this->assertDone($this->call('POST', "/admin/permission-definitions/{$permission}/delete"), 'POST /admin/permission-definitions/{id}/delete');
        self::assertNull($this->value("SELECT id FROM permissions WHERE id = {$permission}"));
        self::assertSame(1, $this->audits('PERMISSION_DELETED', $permission));

        $other = $this->createTestUser('Logistics Executive');
        $permId = (int) $this->value("SELECT id FROM permissions WHERE permission_key = 'view_reports'");
        $pdo->prepare('INSERT INTO user_permissions (user_id, permission_id, is_enabled) VALUES (:u, :p, 1)')->execute(['u' => $other, 'p' => $permId]);
        $override = (int) $pdo->lastInsertId();
        $this->assertDone($this->call('POST', "/admin/permissions/{$override}/remove"), 'POST /admin/permissions/{id}/remove');
        self::assertNull($this->value("SELECT id FROM user_permissions WHERE id = {$override}"));
        self::assertSame(1, $this->audits('USER_PERMISSION_REVOKED', $override));
    }

    public function testFieldProtectionAndOverrides(): void
    {
        $preset = $this->insert('payment_presets', [
            'preset_name' => 'Route Protected Preset', 'advance_pct' => 30, 'advance_trigger_text' => 'On order confirmation', 'payment_method' => 'CASH_ADVANCE',
            'balance_pct' => 70, 'balance_trigger_option' => 'A_BEFORE_SHIPMENT', 'balance_days' => 7, 'balance_trigger_wording' => 'Balance {days} days before shipment',
            'currency_id' => (int) $this->value("SELECT id FROM currencies WHERE code = 'USD'"), 'is_active' => 1, 'is_protected' => 1,
        ]);
        $request = function () use ($preset): int {
            $before = (int) $this->value('SELECT COALESCE(MAX(id), 0) FROM field_protection_requests');
            $r = $this->call('POST', '/admin/field-protection/request', ['table_name' => 'payment_presets', 'record_id' => (string) $preset, 'record_label' => 'Route test preset', 'action' => 'unlock', 'reason' => 'Route behaviour test of the protection request']);
            $this->assertDone($r, 'POST /admin/field-protection/request');
            return (int) $this->value("SELECT id FROM field_protection_requests WHERE id > {$before}");
        };
        $first = $request();
        self::assertSame('pending', $this->value("SELECT status FROM field_protection_requests WHERE id = {$first}"));
        self::assertSame(1, $this->audits('PROTECTION_FLAG_REQUESTED', $preset));

        // A different privileged user resolves it (maker-checker).
        $checker = $this->createTestUser('Admin');
        Database::connection()->exec("UPDATE users SET is_super_admin = 1 WHERE id = {$checker}");
        $this->signIn($checker);
        $this->assertDone($this->call('POST', "/admin/field-protection/{$first}/reject", ['resolved_reason' => 'Not needed for this route test']), 'POST /admin/field-protection/{id}/reject');
        self::assertSame('rejected', $this->value("SELECT status FROM field_protection_requests WHERE id = {$first}"));

        $this->signIn($this->holder);
        $second = $request();
        $this->signIn($checker);
        $this->assertDone($this->call('POST', "/admin/field-protection/{$second}/approve", ['resolved_reason' => 'Approved for this route test']), 'POST /admin/field-protection/{id}/approve');
        self::assertSame('approved', $this->value("SELECT status FROM field_protection_requests WHERE id = {$second}"));
        self::assertSame(0, (int) $this->value("SELECT is_protected FROM payment_presets WHERE id = {$preset}"), 'the approved unlock is applied');
        $this->signIn($this->holder);

        // Overrides: one document type's minimum reviewers, the now-unprotected preset's advance text.
        $type = Database::connection()->query("SELECT id, ref_format, min_reviewers_default FROM document_types WHERE code = 'ANNEXA'")->fetch(\PDO::FETCH_ASSOC);
        $newMin = (int) $type['min_reviewers_default'] + 1;
        $r = $this->call('POST', '/admin/overrides/document-types', ['reason' => 'Route behaviour test override', 'ref_format' => [$type['id'] => $type['ref_format']], 'min_reviewers' => [$type['id'] => (string) $newMin]]);
        $this->assertDone($r, 'POST /admin/overrides/document-types', '1 document type');
        self::assertSame($newMin, (int) $this->value("SELECT min_reviewers_default FROM document_types WHERE id = {$type['id']}"));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM audit_log WHERE action_type = 'FIELD_EDIT' AND entity_type = 'document_types' AND entity_id = {$type['id']}"));
        Database::connection()->exec("UPDATE document_types SET min_reviewers_default = {$type['min_reviewers_default']} WHERE id = {$type['id']}");

        $open = Database::connection()->query("SELECT * FROM payment_presets WHERE id = {$preset}")->fetch(\PDO::FETCH_ASSOC);
        $id = (int) $open['id'];
        $r = $this->call('POST', '/admin/overrides/payment-presets', [
            'reason' => 'Route behaviour test override',
            'advance_pct' => [$id => (string) $open['advance_pct']], 'balance_pct' => [$id => (string) $open['balance_pct']],
            'advance_trigger_text' => [$id => 'Route test advance wording'], 'balance_trigger_option' => [$id => $open['balance_trigger_option']],
            'balance_days' => [$id => (string) $open['balance_days']],
        ]);
        $this->assertDone($r, 'POST /admin/overrides/payment-presets', '1 payment preset');
        self::assertSame('Route test advance wording', $this->value("SELECT advance_trigger_text FROM payment_presets WHERE id = {$id}"));
    }

    // ---------------------------------------------------------------- company settings pages

    public function testSettingsPagesAndSignatories(): void
    {
        $this->assertPage($this->call('GET', '/ui-templates'), '<form', 'GET /ui-templates');
        $this->assertPage($this->call('GET', '/watermarks'), '<form', 'GET /watermarks');
        $template = (int) $this->value('SELECT id FROM email_templates ORDER BY id LIMIT 1');
        $this->assertPage($this->call('GET', "/email-templates/{$template}/edit"), 'name="subject"', 'GET /email-templates/{id}/edit');

        $designation = (int) $this->value('SELECT id FROM designations ORDER BY id LIMIT 1');
        $person = $this->createTestUser('Admin');
        $this->assertDone($this->call('POST', "/signatories/users/{$person}/eligibility", ['eligible' => '1', 'designation_id' => (string) $designation]), 'POST /signatories/users/{id}/eligibility');
        self::assertSame(1, (int) $this->value("SELECT is_signatory_eligible FROM users WHERE id = {$person}"));
        $previousDefault = $this->value('SELECT user_id FROM company_default_signatory WHERE id = 1');
        $this->assertDone($this->call('POST', '/signatories/global-default', ['user_id' => (string) $person]), 'POST /signatories/global-default');
        self::assertSame($person, (int) $this->value('SELECT user_id FROM company_default_signatory WHERE id = 1'));
        if ($previousDefault !== null) {
            // Later tests generate documents signed by the seeded default.
            Database::connection()->exec('UPDATE company_default_signatory SET user_id = ' . (int) $previousDefault . ' WHERE id = 1');
        }

        $asset = $this->insert('user_signature_assets', ['user_id' => $person, 'asset_kind' => 'signature', 'label' => 'Route test signature', 'server_path' => $this->tmpFile('png', self::PNG), 'mime_type' => 'image/png', 'is_active' => 1]);
        $r = $this->call('GET', "/signatories/user-assets/{$asset}/preview");
        self::assertSame(200, $r['code']);
        self::assertSame(self::PNG, $r['body'], 'the stored image is served');

        $old = $this->insert('assets', ['asset_type' => 'logo', 'name' => 'Route test old logo', 'server_path' => $this->tmpFile('png', self::PNG), 'mime_type' => 'image/png', 'is_active' => 0]);
        $this->assertDone($this->call('POST', "/company-assets/{$old}/delete"), 'POST /company-assets/{id}/delete');
        self::assertNull($this->value("SELECT id FROM assets WHERE id = {$old}"));
        self::assertSame(1, $this->audits('ASSET_DELETED', $old));
    }

    public function testSampleDataTestModeAndSuperAdmin(): void
    {
        $this->assertPage($this->call('GET', '/sample-data'), 'name="_csrf"', 'GET /sample-data');
        $this->assertDone($this->call('POST', '/sample-data/load'), 'POST /sample-data/load', 'Sample data loaded');
        self::assertSame(10, (int) $this->value('SELECT COUNT(*) FROM orders WHERE is_sample_data = 1'));
        $this->assertDone($this->call('POST', '/sample-data/clear'), 'POST /sample-data/clear', 'Sample data cleared');
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM orders WHERE is_sample_data = 1'));

        $this->assertPage($this->call('GET', '/test-mode'), 'Test Mode', 'GET /test-mode');

        $target = $this->createTestUser('Admin');
        $r = $this->call('POST', '/super-admin/set-permanent', ['target_id' => (string) $target, 'is_super_admin' => '1', 'reason' => 'Route behaviour test promotion']);
        $this->assertDone($r, 'POST /super-admin/set-permanent', 'promoted');
        self::assertSame(1, (int) $this->value("SELECT is_super_admin FROM users WHERE id = {$target}"));
    }

    // ---------------------------------------------------------------- product catalogue

    public function testProductCatalogue(): void
    {
        $hs = (string) $this->value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
        $form = static fn (string $name): array => ['name' => $name, 'specifications' => '1200 x 600 mm', 'hs_code' => $hs, 'origin' => 'India', 'is_active' => '1'];
        $this->assertDone($this->call('POST', '/products/create', $form('Route Test Granite')), 'POST /products/create');
        $product = (int) $this->value("SELECT id FROM catalog_products WHERE name = 'Route Test Granite'");
        self::assertSame(1, $this->audits('PRODUCT_CREATED', $product));

        $this->assertPage($this->call('GET', "/products/{$product}"), 'Route Test Granite', 'GET /products/{id}');
        $this->assertPage($this->call('GET', "/products/{$product}/edit"), 'Route Test Granite', 'GET /products/{id}/edit');
        $this->assertDone($this->call('POST', "/products/{$product}/update", $form('Route Test Granite B')), 'POST /products/{id}/update');
        self::assertSame('Route Test Granite B', $this->value("SELECT name FROM catalog_products WHERE id = {$product}"));

        $this->assertDone($this->call('POST', "/products/{$product}/misc-charges/add", ['label' => 'Route crating', 'amount' => '250']), 'POST /products/{id}/misc-charges/add');
        $charge = (int) $this->value("SELECT id FROM catalog_product_misc_charges WHERE product_id = {$product}");
        $this->assertDone($this->call('POST', "/products/misc-charges/{$charge}/delete"), 'POST /products/misc-charges/{id}/delete');
        self::assertNull($this->value("SELECT id FROM catalog_product_misc_charges WHERE id = {$charge}"));
        self::assertSame(1, $this->audits('PRODUCT_MISC_CHARGE_DELETED', $charge));

        $supplier = ['supplier_name' => 'Route Quarry One', 'fob_source' => 'direct', 'fob_value' => '40'];
        $this->assertDone($this->call('POST', "/products/{$product}/suppliers/add", $supplier), 'POST /products/{id}/suppliers/add');
        $this->assertDone($this->call('POST', "/products/{$product}/suppliers/add", ['supplier_name' => 'Route Quarry Two'] + $supplier), 'second supplier');
        [$one, $two] = array_map('intval', Database::connection()->query("SELECT id FROM catalog_product_suppliers WHERE product_id = {$product} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertDone($this->call('POST', "/products/suppliers/{$two}/update", ['supplier_name' => 'Route Quarry Two B'] + $supplier), 'POST /products/suppliers/{id}/update');
        self::assertSame('Route Quarry Two B', $this->value("SELECT supplier_name FROM catalog_product_suppliers WHERE id = {$two}"));
        $this->assertDone($this->call('POST', "/products/suppliers/{$two}/set-primary"), 'POST /products/suppliers/{id}/set-primary');
        self::assertSame(1, (int) $this->value("SELECT is_primary FROM catalog_product_suppliers WHERE id = {$two}"));
        self::assertSame(0, (int) $this->value("SELECT is_primary FROM catalog_product_suppliers WHERE id = {$one}"));
        $this->assertDone($this->call('POST', "/products/suppliers/{$one}/delete"), 'POST /products/suppliers/{id}/delete');
        self::assertNull($this->value("SELECT id FROM catalog_product_suppliers WHERE id = {$one}"));

        // An image upload needs a real HTTP upload; without one it is refused and nothing is stored.
        $r = $this->call('POST', "/products/{$product}/images/upload");
        self::assertSame('No file was uploaded, or the upload failed.', $r['flash']);
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM catalog_product_images WHERE product_id = {$product}"));
        $image = $this->insert('catalog_product_images', ['product_id' => $product, 'server_path' => $this->tmpFile('png', self::PNG), 'mime_type' => 'image/png']);
        $r = $this->call('GET', "/products/images/{$image}/view");
        self::assertSame(self::PNG, $r['body'], 'GET /products/images/{id}/view serves the image');
        $this->assertDone($this->call('POST', "/products/images/{$image}/delete"), 'POST /products/images/{id}/delete');
        self::assertNull($this->value("SELECT id FROM catalog_product_images WHERE id = {$image}"));

        // Owner (12 Nov 2026): an active product is deactivated before it can be deleted.
        $this->assertDone($this->call('POST', "/products/{$product}/deactivate"), 'POST /products/{id}/deactivate');
        self::assertSame(1, $this->audits('PRODUCT_DEACTIVATED', $product));
        $this->assertDone($this->call('POST', "/products/{$product}/delete"), 'POST /products/{id}/delete');
        self::assertSame(1, $this->audits('PRODUCT_DELETED', $product));
    }

    // ---------------------------------------------------------------- clients, suppliers, associates

    public function testClientsSuppliersAndAssociates(): void
    {
        $client = $this->createTestClient();
        $this->assertPage($this->call('GET', "/clients/{$client}/edit"), 'PHPUnit Test Buyer Ltd', 'GET /clients/{id}/edit');
        $r = $this->call('POST', "/clients/{$client}/override-unique-number", ['client_unique_number' => 'RT-OVERRIDE-1', 'reason' => 'Route behaviour test override']);
        $this->assertDone($r, 'POST /clients/{id}/override-unique-number', 'RT-OVERRIDE-1');
        self::assertSame('RT-OVERRIDE-1', $this->value("SELECT client_unique_number FROM clients WHERE id = {$client}"));

        $inactive = $this->createTestClient();
        Database::connection()->exec("UPDATE clients SET company_legal_name = 'Route Dormant Buyer', is_active = 0 WHERE id = {$inactive}");
        $this->assertPage($this->call('GET', '/clients/inactive'), 'Route Dormant Buyer', 'GET /clients/inactive');

        $supplier = $this->insert('suppliers', ['supplier_legal_name' => 'Route Test Supplier']);
        $r = $this->call('POST', "/suppliers/{$supplier}/details-link");
        $this->assertDone($r, 'POST /suppliers/{id}/details-link', 'Vendor Details Link');
        self::assertSame(1, $this->audits('VENDOR_DETAILS_LINK_GENERATED', $supplier));

        $associate = $this->insert('associates', ['name' => 'Route Test Associate', 'status' => 'active']);
        $this->assertDone($this->call('POST', "/associates/{$associate}/clients", ['client_id' => (string) $client, 'registered_on' => date('Y-m-d'), 'reason' => 'Met the buyer at a fair.']), 'POST /associates/{id}/clients');
        self::assertSame($associate, (int) $this->value("SELECT associate_id FROM clients WHERE id = {$client}"));
        $this->assertDone($this->call('POST', "/associates/{$associate}/clients/{$client}/unlink", ['reason' => 'Route behaviour test: link removed.']), 'POST /associates/{id}/clients/{clientId}/unlink');
        self::assertNull($this->value("SELECT associate_id FROM clients WHERE id = {$client}"));
        self::assertSame(1, $this->audits('ASSOCIATE_CLIENT_UNLINKED', $client));
    }

    /** Owner decision 1 Nov 2026 (D-221): Admin → Self-approval rules, through the real router (the holder is a Super Admin). */
    public function testSelfApprovalRulesPage(): void
    {
        $this->assertPage($this->call('GET', '/admin/self-approval'), 'Self-approval rules', 'GET /admin/self-approval');
        $before = \App\Services\SelfApprovalRules::roleIds('email_send');
        $md = (string) $this->value("SELECT id FROM roles WHERE name = 'Managing Director'");
        try {
            // Every rule is posted as it stands (the page holds seven since QA Round 8), only e-mail sends change.
            $post = [];
            foreach (array_keys(\App\Services\SelfApprovalRules::RULES) as $rule) {
                $post[$rule] = \App\Services\SelfApprovalRules::roleIds($rule);
            }
            $r = $this->call('POST', '/admin/self-approval', ['email_send' => [$md]] + $post);
            $this->assertDone($r, 'POST /admin/self-approval', 'Self-approval rules saved.');
            self::assertSame([(int) $md], \App\Services\SelfApprovalRules::roleIds('email_send'));
        } finally {
            \App\Services\SelfApprovalRules::set('email_send', $before);
        }
    }

    /** Owner decision 1 Nov 2026: the associate system's staff routes, through the real router. */
    public function testAssociateStaffRoutes(): void
    {
        $this->assertPage($this->call('GET', '/associates?view=list'), 'Associates', 'GET /associates');
        $this->assertPage($this->call('GET', '/associates/new'), 'Add an associate', 'GET /associates/new');
        $email = 'route-assoc-' . bin2hex(random_bytes(4)) . '@nexacrest.test';
        $r = $this->call('POST', '/associates', ['name' => 'Route Associate', 'based_in' => 'india', 'country' => 'India', 'phone' => '+91-0000000000', 'address' => 'Demo residence, 2 Demo Street, Pune 411001, India', 'currency_code' => 'INR', 'email' => $email, 'commission_mode' => 'ladder']);
        $this->assertDone($r, 'POST /associates', 'Associate "Route Associate" added.');
        $id = (int) $this->value("SELECT id FROM associates WHERE email = '{$email}'");
        $this->assertPage($this->call('GET', "/associates/{$id}"), 'Route Associate', 'GET /associates/{id}');
        $this->assertPage($this->call('GET', "/associates/{$id}/edit"), 'Edit Route Associate', 'GET /associates/{id}/edit');
        $this->assertDone($this->call('POST', "/associates/{$id}/update", ['name' => 'Route Associate', 'based_in' => 'india', 'country' => 'India', 'phone' => '+91-0000000000', 'address' => 'Demo residence, 2 Demo Street, Pune 411001, India', 'currency_code' => 'INR', 'email' => $email, 'notes' => 'Route notes', 'commission_mode' => 'ladder']), 'POST /associates/{id}/update');
        self::assertSame('Route notes', $this->value("SELECT notes FROM associates WHERE id = {$id}"));
        $this->assertPage($this->call('GET', '/associates/ladder'), 'When commission is paid', 'GET /associates/ladder');
        $payoutBefore = array_intersect_key(\App\Repositories\IncentiveRepository::settings(), array_flip(['associate_payout_run', 'associate_payout_day', 'associate_payout_cutoff_day', 'associate_payout_holiday_rule'])); // put back after the save, for the tests that follow
        $this->assertDone($this->call('POST', '/associates/ladder', ['associate_tds_pct' => '2.00', 'associate_bank_wait_days' => '7', 'associate_commission_due_days' => '30', 'associate_claim_hold' => '1',
            'associate_payout_run' => 'monthly', 'associate_payout_cutoff_day' => '1', 'associate_payout_day' => '5', 'associate_counting_threshold_inr' => (string) (\App\Repositories\IncentiveRepository::settings()['associate_counting_threshold_inr'] ?? '1300000'), // QA R11: the current minimum is sent, so the save does not ask for a ladder reason (D-442)
            'associate_protection_months' => '6', 'associate_gst_pct' => '18', 'associate_portal_commission_months' => '12',
            'payout_reason' => 'Route test: pay on the 5th.']), 'POST /associates/ladder'); // D-292: a payment-run change needs a reason
        foreach ($payoutBefore as $k => $v) {
            \App\Repositories\IncentiveRepository::setSetting((string) $k, (string) $v, $this->holder);
        }
        $this->assertPage($this->call('GET', '/reports/associates'), 'TDS register', 'GET /reports/associates');

        $r = $this->call('POST', "/associates/{$id}/status", ['status' => 'active', 'reason' => 'Route test activation']);
        self::assertSame('An associate becomes Active once they have confirmed their bank details and NexaCrest has verified them.', $r['flash'], 'POST /associates/{id}/status');
        $r = $this->call('POST', "/associates/{$id}/bank", ['holder_name' => 'Route Associate', 'account_number' => '123456789012', 'account_number_confirm' => '123456789012', 'ifsc' => 'HDFC0001234', 'bank_name' => 'HDFC Bank', 'account_currency' => 'INR']);
        self::assertSame('Attach a cancelled cheque or a bank letter (PDF or image).', $r['flash'], 'POST /associates/{id}/bank');
        $bank = \App\Repositories\AssociateBankRepository::request($id, ['holder_name' => 'Route Associate', 'account_number' => '123456789012', 'ifsc' => 'HDFC0001234', 'swift' => '', 'bank_name' => 'HDFC Bank', 'bank_branch_address' => '', 'intermediary_bank' => '', 'account_currency' => 'INR'], true, null);
        // D-293: one person verifies (default setting) — "First check" is for the two-people setting; at least two ticks.
        $r = $this->call('POST', "/associates/{$id}/bank/{$bank}/check", ['check_bank_proof' => '1', 'check_phone' => '1']);
        self::assertSame('One person verifies bank details — use Verify.', $r['flash'], 'POST /associates/{id}/bank/{bankId}/check');
        $r = $this->call('POST', "/associates/{$id}/bank/{$bank}/verify", ['check_bank_proof' => '1']);
        self::assertSame('Tick at least two of the ways you checked the bank details.', $r['flash'], 'POST /associates/{id}/bank/{bankId}/verify');
        $this->assertDone($this->call('POST', "/associates/{$id}/bank/{$bank}/verify", ['check_bank_proof' => '1', 'check_phone' => '1']), 'POST /associates/{id}/bank/{bankId}/verify', 'Verified.');
        $r = $this->call('GET', "/associates/{$id}/bank/{$bank}/number");
        $this->assertPage($r, '123456789012', 'GET /associates/{id}/bank/{bankId}/number');
        self::assertSame(1, $this->audits('ASSOCIATE_BANK_NUMBER_VIEWED', $bank));
        $second = \App\Repositories\AssociateBankRepository::request($id, ['holder_name' => 'Route Associate', 'account_number' => '555566667777', 'ifsc' => 'HDFC0001234', 'swift' => '', 'bank_name' => 'HDFC Bank', 'bank_branch_address' => '', 'intermediary_bank' => '', 'account_currency' => 'INR'], true, null);
        $this->assertDone($this->call('POST', "/associates/{$id}/bank/{$second}/reject", ['reason' => 'Name does not match the PAN.']), 'POST /associates/{id}/bank/{bankId}/reject');
        // D-293: "Remind associate" while new details wait for the associate's confirmation.
        $third = \App\Repositories\AssociateBankRepository::request($id, ['holder_name' => 'Route Associate', 'account_number' => '777788889999', 'ifsc' => 'HDFC0001234', 'swift' => '', 'bank_name' => 'HDFC Bank', 'bank_branch_address' => '', 'intermediary_bank' => '', 'account_currency' => 'INR'], true, null);
        \App\Repositories\AssociateBankRepository::markAwaiting($third, $id, date('Y-m-d H:i:s', strtotime('+7 days')));
        $this->assertDone($this->call('POST', "/associates/{$id}/bank/{$third}/remind"), 'POST /associates/{id}/bank/{bankId}/remind', 'Reminder e-mailed to the associate.');
        // D-291: the MD's commission rule page.
        $this->assertPage($this->call('GET', "/associates/{$id}/commission-rule"), 'Commission rule — Route Associate', 'GET /associates/{id}/commission-rule');
        $this->assertDone($this->call('POST', "/associates/{$id}/commission-rule", ['rule' => 'ladder', 'reason' => 'Route test: keep the standard ladder.', 'confirmed' => '1', 'checked' => '1']), 'POST /associates/{id}/commission-rule', 'Nothing changed.');
        $this->completeAssociateKyc($id); // D-459: an Invited associate becomes Active only after KYC and his accepted signed agreement
        $this->assertDone($this->call('POST', "/associates/{$id}/status", ['status' => 'active', 'reason' => 'Route test activation']), 'POST /associates/{id}/status');

        $this->assertDone($this->call('POST', "/associates/{$id}/portal/invite"), 'POST /associates/{id}/portal/invite', 
            // D-280/D-282: the set-password link; the flash says honestly that no e-mail went (no SMTP in tests) and shows the link to copy.
            "The \"set your password\" e-mail could NOT be sent to {$email} — copy this link and send it yourself");
        $this->assertDone($this->call('POST', "/associates/{$id}/code", ['readable' => 'ROUTE']), 'POST /associates/{id}/code', 'Personal code set to NXA-ROUTE-');
        $this->assertDone($this->call('POST', "/associates/{$id}/portal/disable"), 'POST /associates/{id}/portal/disable');
        $this->assertDone($this->call('POST', "/associates/{$id}/messages", ['body' => 'Route test message.']), 'POST /associates/{id}/messages');
        $r = $this->call('POST', "/associates/{$id}/documents", ['kind' => 'pan']);
        self::assertSame('error', $r['type'], 'POST /associates/{id}/documents without a file');
        $file = $this->createTestFile();
        $doc = \App\Repositories\AssociateDocumentRepository::add($id, 'pan', $file, null, null, false, $this->holder);
        $path = (string) $this->value("SELECT server_path FROM file_store WHERE id = {$file}");
        file_put_contents($path, '%PDF-1.4 PAN');
        $this->assertPage($this->call('GET', "/associates/{$id}/documents/{$doc}"), '%PDF-1.4 PAN', 'GET /associates/{id}/documents/{docId}');
        self::assertSame(404, $this->call('GET', "/associates/{$id}/agreement")['code'], 'GET /associates/{id}/agreement: none on file');

        $client = $this->createTestClient();
        $order = $this->createTestOrder($client);
        $payout = $this->insert('incentive_payouts', ['order_id' => $order, 'payee_kind' => 'associate', 'associate_id' => $id, 'role' => 'associate', 'amount_inr' => 1000, 'incentive_month' => '2026-11']);
        $this->assertDone($this->call('POST', "/associates/payouts/{$payout}/hold", ['reason' => 'Waiting for the invoice.']), 'POST /associates/payouts/{payoutId}/hold');
        $this->assertDone($this->call('POST', "/associates/payouts/{$payout}/release"), 'POST /associates/payouts/{payoutId}/release');
        Database::connection()->exec("UPDATE incentive_payouts SET status = 'paid', paid_inr = 1000, paid_on = CURDATE(), paid_reference = 'UTR1' WHERE id = {$payout}");
        $this->assertDone($this->call('POST', "/associates/payouts/{$payout}/clawback", ['amount_inr' => '250', 'reason' => 'Breach: dealt with a competitor.', 'takeback_kind' => 'breach']), 'POST /associates/payouts/{payoutId}/clawback');
        self::assertSame('-250.00', $this->value("SELECT amount_inr FROM incentive_payouts WHERE clawback_of_payout_id = {$payout}"));

        \App\Repositories\AssociateRepository::setFields($id, ['portal_enabled' => 1]);
        $r = $this->call('GET', "/associates/{$id}/view-as");
        self::assertSame(302, $r['code'], 'GET /associates/{id}/view-as');
        self::assertSame($id, (int) ($_SESSION['_associate_portal_id'] ?? 0));
        self::assertSame($this->holder, (int) ($_SESSION['_associate_portal_view_as_staff_id'] ?? 0));
    }

    // ---------------------------------------------------------------- orders

    public function testOrderPaymentRecordsAndSettings(): void
    {
        $pdo = Database::connection();
        $order = $this->createTestOrder($this->createTestClient());

        $this->assertDone($this->call('POST', "/orders/{$order}/dispute-visibility", ['dispute_button_visible_to_client' => '1']), 'POST /orders/{id}/dispute-visibility');
        self::assertSame(1, (int) $this->value("SELECT dispute_button_visible_to_client FROM orders WHERE id = {$order}"));

        $pdo->exec("INSERT IGNORE INTO order_payment_status (order_id) VALUES ({$order})");
        $pdo->exec("UPDATE order_payment_status SET advance_amount = 1000, advance_remittance_received_at = NOW(), advance_inr_actual = 83000,
                    balance_amount = 2000, balance_remittance_received_at = NOW(), balance_inr_actual = 166000,
                    freight_amount = 300, freight_remittance_received_at = NOW() WHERE order_id = {$order}");

        $this->assertDone($this->call('POST', "/orders/{$order}/payment/balance/firc", ['balance_firc_reference' => 'RT-FIRC-B', 'balance_firc_received_at' => date('Y-m-d')]), 'POST /orders/{id}/payment/balance/firc');
        self::assertSame('RT-FIRC-B', $this->value("SELECT balance_firc_reference FROM order_payment_status WHERE order_id = {$order}"));
        $this->assertDone($this->call('POST', "/orders/{$order}/payment/freight/firc", ['freight_firc_reference' => 'RT-FIRC-F', 'freight_firc_received_at' => date('Y-m-d')]), 'POST /orders/{id}/payment/freight/firc');
        self::assertSame('RT-FIRC-F', $this->value("SELECT freight_firc_reference FROM order_payment_status WHERE order_id = {$order}"));

        $this->assertDone($this->call('POST', "/orders/{$order}/payment/freight/inr-actual", ['freight_inr_actual' => '24900']), 'POST /orders/{id}/payment/freight/inr-actual');
        self::assertSame(24900.0, (float) $this->value("SELECT freight_inr_actual FROM order_payment_status WHERE order_id = {$order}"));

        foreach (['advance', 'balance', 'freight'] as $leg) {
            $this->assertDone($this->call('POST', "/orders/{$order}/payment/{$leg}/inr-actual/delete"), "POST /orders/{id}/payment/{$leg}/inr-actual/delete");
            self::assertNull($this->value("SELECT {$leg}_inr_actual FROM order_payment_status WHERE order_id = {$order}"), $leg);
        }
        self::assertSame(3, $this->audits('CA_INR_ACTUAL_DELETED', $order));

        $this->assertPage($this->call('GET', "/orders/{$order}/zoho-check"), 'Zoho', 'GET /orders/{id}/zoho-check');

        $archived = $this->createTestOrder($this->createTestClient());
        $pdo->exec("UPDATE orders SET is_archived = 1, order_reference = 'RT-ARCHIVED-1' WHERE id = {$archived}");
        $this->assertPage($this->call('GET', '/orders/archived'), 'RT-ARCHIVED-1', 'GET /orders/archived');
    }

    public function testOrderProductLinesAndPiSkip(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $hs = (string) $this->value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
        $line = $this->insert('order_products', ['order_id' => $order, 'line_no' => 1, 'description' => 'Route line', 'quantity' => 10, 'unit' => 'pcs', 'unit_price' => 12, 'hs_code' => $hs]);

        // D-245 P2: on a USD order a goods line is picked from Products — D-361: from a configured
        // product with an active supplier offer (₹100 a piece, so USD 15 is well above its floor);
        // D-348: with its Thickness / Size chosen.
        $picked = \App\Repositories\ProductRepository::create(['name' => 'Route Picked Granite ' . bin2hex(random_bytes(3)), 'specifications' => 'Slab', 'hs_code' => $hs, 'reference_unit' => 'pcs'], $this->holder);
        $offer = \App\Repositories\ProductSupplierRepository::create(['product_id' => $picked, 'supplier_name' => 'Route Quarry', 'location' => null, 'contact_person' => null, 'contact_phone' => null, 'contact_email' => null,
            'fob_source' => 'direct', 'fob_value' => 100, 'factory_cost' => null, 'transportation_cost' => null, 'packing_cost' => null, 'loading_cost' => null, 'cha_cost' => null, 'is_primary' => 1, 'notes' => null], $this->holder);
        \App\Repositories\PricingRepository::setSupplierDates($offer, date('Y-m-d'), null);
        self::configureProductForQuoting($picked, $this->holder);
        // D-385: with its Sold as (Monument slab: per piece, so the piece's length and width too).
        $r = $this->call('POST', "/orders/{$order}/products/{$line}", self::soldAs('Monument slab') + ['catalog_product_id' => (string) $picked, 'description' => 'Route edited line', 'hs_code' => $hs, 'quantity' => '12', 'unit' => 'pcs', 'unit_price' => '15',
            'piece_length_cm' => '180', 'piece_width_cm' => '80', 'spec_json' => self::baseSpecJson($picked), 'reason' => 'Route behaviour test edit']);
        $this->assertDone($r, 'POST /orders/{id}/products/{productId}');
        self::assertSame('Route edited line', $this->value("SELECT description FROM order_products WHERE id = {$line}"));

        $this->assertDone($this->call('POST', "/orders/{$order}/products/{$line}/duplicate", ['reason' => 'Route behaviour test copy']), 'POST /orders/{id}/products/{productId}/duplicate');
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM order_products WHERE order_id = {$order} AND description LIKE 'Route edited line%'"));

        $this->assertDone($this->call('POST', "/orders/{$order}/products/{$line}/delete", ['reason' => 'Route behaviour test removal']), 'POST /orders/{id}/products/{productId}/delete');
        self::assertSame(0, (int) $this->value("SELECT is_active FROM order_products WHERE id = {$line}"), 'removed from the order (kept for history)');

        $r = $this->call('POST', "/orders/{$order}/pi-form/skip", ['skip_reason' => '']);
        self::assertSame('error', $r['type'], 'a skip needs its reason');
        self::assertNull($this->value("SELECT pi_form_skipped_at FROM orders WHERE id = {$order}"));
        $this->assertDone($this->call('POST', "/orders/{$order}/pi-form/skip", ['skip_reason' => 'Buyer sent all PI details by e-mail already']), 'POST /orders/{id}/pi-form/skip');
        self::assertNotNull($this->value("SELECT pi_form_skipped_at FROM orders WHERE id = {$order}"));
        self::assertSame(1, $this->audits('PI_FORM_SKIPPED', $order));
    }

    public function testOrderCommentAttachmentVendorBillAndReorder(): void
    {
        $pdo = Database::connection();
        $client = $this->createTestClient();
        $order = $this->createTestOrder($client);

        $comment = $this->insert('order_comments', ['order_id' => $order, 'author_type' => 'client', 'author_client_id' => $client, 'body' => 'See attached']);
        $file = $this->createTestFile($order, $client);
        $path = $this->tmpFile('pdf', '%PDF-1.4 route test');
        $pdo->exec("UPDATE file_store SET server_path = " . $pdo->quote($path) . ", file_size_bytes = 19 WHERE id = {$file}");
        $this->insert('order_comment_attachments', ['comment_id' => $comment, 'file_store_id' => $file]);
        $r = $this->call('GET', "/orders/{$order}/comment-attachments/{$file}/download");
        self::assertSame(200, $r['code']);
        self::assertSame('%PDF-1.4 route test', $r['body'], 'GET /orders/{id}/comment-attachments/{fileId}/download');

        $bill = $this->insert('order_vendor_bills', ['order_id' => $order, 'vendor_kind' => 'logistics', 'bill_for' => 'freight', 'bill_no' => 'RT-BILL-1', 'bill_date' => date('Y-m-d'), 'taxable_inr' => 1000, 'total_inr' => 1000, 'created_by' => $this->holder]);
        $r = $this->call('POST', "/orders/{$order}/vendor-bills/{$bill}/delete");
        self::assertLessThan(400, $r['code'], 'POST /orders/{id}/vendor-bills/{billId}/delete');
        self::assertNull($this->value("SELECT id FROM order_vendor_bills WHERE id = {$bill}"));
        self::assertSame(1, $this->audits('VENDOR_BILL_REMOVED', $bill));

        $request = $this->insert('order_reorder_requests', ['client_id' => $client, 'source_order_id' => $order, 'status' => 'pending']);
        $hs = (string) $this->value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
        $r = $this->call('POST', "/reorder-requests/{$request}/approve", ['description' => ['Route reorder line'], 'hs_code' => [$hs], 'quantity' => ['5'], 'unit' => ['pcs'], 'unit_price' => ['20']]);
        $this->assertDone($r, 'POST /reorder-requests/{id}/approve', 'new order created');
        $newOrder = (int) $this->value("SELECT new_order_id FROM order_reorder_requests WHERE id = {$request}");
        self::assertGreaterThan(0, $newOrder);
        self::assertSame('Route reorder line', $this->value("SELECT description FROM order_products WHERE order_id = {$newOrder}"));
    }

    public function testSupplierPoDownloadByLink(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $pdo = Database::connection();
        $token = bin2hex(random_bytes(16));
        $file = $this->createTestFile($order);
        $pdo->exec("UPDATE file_store SET server_path = " . $pdo->quote($this->tmpFile('pdf', '%PDF-1.4 supplier po')) . ", file_size_bytes = 20 WHERE id = {$file}");
        $supplier = $this->insert('suppliers', ['supplier_legal_name' => 'Route PO Supplier']);
        $po = $this->insert('order_supplier_po', ['order_id' => $order, 'supplier_id' => $supplier, 'supplier_legal_name' => 'Route PO Supplier', 'supplier_po_reference' => 'RT-SPO-1', 'supplier_action_token_hash' => hash('sha256', $token), 'supplier_action_token_expires_at' => date('Y-m-d H:i:s', time() + 86400)]);
        $this->createTestDocument($order, 'SUPPO', 'sent', $file);

        $_SESSION = [];
        $r = $this->call('GET', "/supplier-action/{$token}/po-document");
        self::assertSame(200, $r['code']);
        self::assertSame('%PDF-1.4 supplier po', $r['body'], 'GET /supplier-action/{token}/po-document');
        $r = $this->call('GET', '/supplier-action/' . str_repeat('0', 32) . '/po-document');
        self::assertStringNotContainsString('%PDF', $r['body'], 'an unknown link serves no file');
        self::assertStringContainsString('expired', strtolower($r['body']));
    }

    // ---------------------------------------------------------------- documents, reviews, amendments, e-mail

    public function testReviewsAndCrossVerification(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $doc = $this->createTestDocument($order, 'QT', 'draft');
        $reviewer = $this->createTestUser('Managing Director');
        $r = $this->call('POST', "/documents/{$doc}/reviewers", ['reviewer_ids' => [(string) $reviewer]]);
        $this->assertDone($r, 'POST /documents/{id}/reviewers', 'in review');
        $review = (int) $this->value("SELECT id FROM document_reviews WHERE document_id = {$doc} AND reviewer_id = {$reviewer}");
        self::assertGreaterThan(0, $review);

        $this->signIn($reviewer);
        $this->assertDone($this->call('POST', "/reviews/{$review}/approve", ['comments' => 'Looks right']), 'POST /reviews/{id}/approve');
        self::assertSame('approved', $this->value("SELECT status FROM document_reviews WHERE id = {$review}"));

        $this->signIn($this->holder);
        $this->assertDone($this->call('POST', "/documents/{$doc}/cross-verify", ['result' => 'pass', 'comments' => 'Figures match']), 'POST /documents/{id}/cross-verify');
        self::assertSame('pass', $this->value("SELECT result FROM document_cross_verifications WHERE document_id = {$doc}"));
    }

    public function testAmendmentOverrideAndSignedCopy(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $amendment = $this->insert('amendments', ['amendment_reference' => 'RT-AMD-1', 'order_id' => $order, 'reason' => 'Route test', 'requested_by' => 'exporter', 'original_terms_snapshot' => '{}', 'status' => 'md_approved']);
        $r = $this->call('POST', "/amendments/{$amendment}/override-reference", ['amendment_reference' => 'RT-AMD-2', 'reason' => 'Route behaviour test override']);
        $this->assertDone($r, 'POST /amendments/{id}/override-reference', 'RT-AMD-2');
        self::assertSame('RT-AMD-2', $this->value("SELECT amendment_reference FROM amendments WHERE id = {$amendment}"));

        // The signed copy needs a real HTTP upload; without one it is refused and the amendment stays as it was.
        $r = $this->call('POST', "/amendments/{$amendment}/signed-copy");
        self::assertSame('error', $r['type'], 'POST /amendments/{id}/signed-copy without a file');
        self::assertSame('md_approved', $this->value("SELECT status FROM amendments WHERE id = {$amendment}"));
        self::assertNull($this->value("SELECT signed_copy_file_id FROM amendments WHERE id = {$amendment}"));
    }

    public function testQueuedEmails(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $requester = $this->createTestUser('Export Executive');
        $queue = fn (string $status, int $by): int => $this->insert('email_log', ['order_id' => $order, 'recipient_email' => 'buyer@route.test', 'subject' => 'Route test', 'body_snapshot' => 'Hello', 'status' => $status, 'requested_by' => $by]);

        $toReject = $queue('pending_approval', $requester);
        $this->assertDone($this->call('POST', "/email-log/{$toReject}/reject", ['reason' => 'Wrong attachment for this buyer']), 'POST /email-log/{id}/reject');
        self::assertSame('rejected', $this->value("SELECT status FROM email_log WHERE id = {$toReject}"));
        self::assertSame(1, $this->audits('EMAIL_SEND_REJECTED', $toReject));

        $toCancel = $queue('pending_approval', $this->holder);
        $this->assertDone($this->call('POST', "/email-log/{$toCancel}/cancel", ['order_id' => (string) $order, 'reason' => 'Buyer asked us to wait a day']), 'POST /email-log/{id}/cancel');
        self::assertSame('cancelled', $this->value("SELECT status FROM email_log WHERE id = {$toCancel}"));

        // Send now: mail sending is off in the test database, so the attempt is made and reported as failed.
        $toSend = $queue('approved', $requester);
        $r = $this->call('POST', "/email-log/{$toSend}/send-now");
        self::assertNotNull($r['flash'], 'POST /email-log/{id}/send-now');
        self::assertSame(1, $this->audits('EMAIL_SEND_FORCED_NOW', $toSend));
        self::assertNotSame('approved', $this->value("SELECT status FROM email_log WHERE id = {$toSend}"));
    }

    // ---------------------------------------------------------------- CA module and incentives

    public function testCaBankLinesExpensesAndExportBenefits(): void
    {
        $expense = $this->insert('ca_expenses', ['zoho_expense_id' => 'RT-EXP-1', 'category' => 'Freight', 'amount' => 1180, 'expense_date' => date('Y-m-d')]);
        $line = $this->insert('ca_bank_statement_lines', ['line_hash' => bin2hex(random_bytes(16)), 'transaction_date' => date('Y-m-d'), 'description' => 'Route test debit', 'debit_amount' => 1180]);

        $this->assertDone($this->call('POST', "/ca/bank-statement/{$line}/match-expense", ['expense_id' => (string) $expense]), 'POST /ca/bank-statement/{id}/match-expense');
        self::assertSame($expense, (int) $this->value("SELECT matched_expense_id FROM ca_bank_statement_lines WHERE id = {$line}"));
        $this->assertDone($this->call('POST', "/ca/bank-statement/{$line}/unmatch"), 'POST /ca/bank-statement/{id}/unmatch');
        self::assertNull($this->value("SELECT matched_expense_id FROM ca_bank_statement_lines WHERE id = {$line}"));

        $this->assertDone($this->call('POST', "/ca/expenses/{$expense}/tds", ['is_tds_applicable' => '1', 'tds_amount' => '18']), 'POST /ca/expenses/{id}/tds');
        self::assertSame(18.0, (float) $this->value("SELECT tds_amount FROM ca_expenses WHERE id = {$expense}"));

        $claim = $this->insert('ca_export_benefits', ['scheme_name' => 'RoDTEP', 'claimed_amount' => 5000, 'claimed_at' => date('Y-m-d'), 'recorded_by' => $this->holder]);
        $this->assertDone($this->call('POST', "/ca/export-benefits/{$claim}/mark-received", ['received_amount' => '4900', 'received_at' => date('Y-m-d'), 'received_reference' => 'ESCRIP-0002']), 'POST /ca/export-benefits/{id}/mark-received');
        self::assertSame(4900.0, (float) $this->value("SELECT received_amount FROM ca_export_benefits WHERE id = {$claim}"));
        self::assertSame(1, $this->audits('CA_EXPORT_BENEFIT_RECEIVED', $claim));
    }

    /** Owner decision 2026-10-31 (option A): CA → GST refunds (LUT) — the page, a claim, a bank credit, removing a credit not yet in Zoho. */
    public function testGstRefundsLut(): void
    {
        $arn = 'RT' . strtoupper(bin2hex(random_bytes(5)));
        $this->assertDone($this->call('POST', '/ca/gst-refunds', ['period_from' => '2026-04-01', 'period_to' => '2026-06-30', 'claim_arn' => $arn, 'filed_on' => date('Y-m-d'), 'amount_claimed' => '206000']), 'POST /ca/gst-refunds');
        $claim = (int) $this->value("SELECT id FROM gst_refund_claims WHERE claim_arn = '{$arn}'");
        self::assertSame(1, $this->audits('GST_REFUND_CLAIM_RECORDED', $claim));
        $this->assertPage($this->call('GET', '/ca/gst-refunds'), $arn, 'GET /ca/gst-refunds');

        $this->assertDone($this->call('POST', "/ca/gst-refunds/{$claim}/credits", ['amount' => '185400', 'credited_on' => date('Y-m-d'), 'bank_reference' => 'RFD05-RT-0001', 'part' => 'provisional']), 'POST /ca/gst-refunds/{id}/credits');
        $credit = (int) $this->value("SELECT id FROM gst_refund_credits WHERE claim_id = {$claim}");
        self::assertSame(1, $this->audits('GST_REFUND_CREDITED', $credit));
        $this->assertDone($this->call('POST', "/ca/gst-refunds/credits/{$credit}/delete", []), 'POST /ca/gst-refunds/credits/{creditId}/delete');
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM gst_refund_credits WHERE claim_id = {$claim}"));
    }

    public function testIncentivePayoutsPaid(): void
    {
        $order = $this->createTestOrder($this->createTestClient());
        $month = date('Y-m');
        $payout = fn (): int => $this->insert('incentive_payouts', ['order_id' => $order, 'payee_kind' => 'staff', 'user_id' => $this->holder, 'role' => 'sales', 'amount_inr' => 5000, 'incentive_month' => $month, 'status' => 'due']);

        $one = $payout();
        $this->assertDone($this->call('POST', "/incentives/payouts/{$one}/paid", ['month' => $month, 'paid_on' => date('Y-m-d'), 'paid_inr' => '5000', 'tds_inr' => '500', 'paid_via' => 'salary', 'paid_reference' => 'Payroll TEST']), 'POST /incentives/payouts/{id}/paid');
        self::assertSame('paid', $this->value("SELECT status FROM incentive_payouts WHERE id = {$one}"));
        self::assertSame(500.0, (float) $this->value("SELECT tds_inr FROM incentive_payouts WHERE id = {$one}"));

        [$a, $b] = [$payout(), $payout()];
        $r = $this->call('POST', '/incentives/payouts/paid-all', ['month' => $month, 'paid_on' => date('Y-m-d'), 'payout_ids' => [(string) $a, (string) $b], 'paid_via' => 'salary', 'paid_reference' => 'Payroll TEST']);
        $this->assertDone($r, 'POST /incentives/payouts/paid-all', '2 payments recorded');
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM incentive_payouts WHERE id IN ({$a}, {$b}) AND status = 'paid'"));
    }

    // ---------------------------------------------------------------- reports

    public function testReportAndCaPagesOpen(): void
    {
        $this->createTestOrder($this->createTestClient());
        $pages = [
            '/reports/ageing', '/reports/aggregate', '/reports/amendments', '/reports/conversion', '/reports/disputes',
            '/reports/order-profitability', '/reports/payments', '/reports/performance', '/reports/products', '/reports/queues',
            '/reports/staff', '/reports/suppliers', '/reports/trends',
            '/reports/incentives', '/reports/incentives/to-pay', '/reports/incentives/owed', '/reports/incentives/statement',
            '/ca/bank-statement', '/ca/export-benefits', '/ca/fy-locks', '/ca/reconciliation', '/ca/reports', '/ca/tds-summary',
            '/email-approvals', '/admin/permissions',
        ];
        foreach ($pages as $page) {
            $r = $this->call('GET', $page);
            self::assertSame(200, $r['code'], "GET {$page}");
            self::assertStringContainsString('<h1', $r['body'], "GET {$page} shows its page");
            self::assertStringNotContainsString('Warning:', $r['body'], "GET {$page}");
        }

        $scheme = (string) $this->value("SELECT option_value FROM dropdown_options WHERE list_key = 'export_benefit_scheme' ORDER BY id LIMIT 1");
        $r = $this->call('POST', '/ca/export-benefits', ['scheme_name' => $scheme, 'claimed_amount' => '1250', 'claimed_at' => date('Y-m-d'), 'reference_number' => 'RT-CLAIM-1']);
        $this->assertDone($r, 'POST /ca/export-benefits', 'claim recorded');
        $claim = (int) $this->value("SELECT id FROM ca_export_benefits WHERE reference_number = 'RT-CLAIM-1'");
        self::assertSame(1, $this->audits('CA_EXPORT_BENEFIT_RECORDED', $claim));
    }

    public function testAssociateAndPartnerEditsExchangeRateAndReviewRejection(): void
    {
        $associate = $this->insert('associates', ['name' => 'Route Test Associate', 'based_in' => 'india', 'currency_code' => 'INR', 'status' => 'active']);
        $rates = [];
        $r = $this->call('POST', "/associates/{$associate}/update", ['name' => 'Route Test Associate B', 'based_in' => 'india', 'country' => 'India', 'email' => 'd461-' . bin2hex(random_bytes(4)) . '@email.com', 'phone' => '+91-0000000000', 'address' => 'Demo residence, 2 Demo Street, Pune 411001, India', 'currency_code' => 'INR', 'status' => 'active', 'commission_mode' => 'ladder'] + $rates);
        $this->assertDone($r, 'POST /associates/{id}/update');
        self::assertSame('Route Test Associate B', $this->value("SELECT name FROM associates WHERE id = {$associate}"));
        self::assertSame(1, $this->audits('ASSOCIATE_UPDATED', $associate));

        $partner = $this->insert('logistics_partners', ['partner_name' => 'Route Test CHA', 'service_type' => 'cha', 'is_active' => 1]);
        $this->assertDone($this->call('POST', "/logistics-partners/{$partner}/update", ['partner_name' => 'Route Test CHA B', 'service_type' => 'cha']), 'POST /logistics-partners/{id}/update');
        self::assertSame('Route Test CHA B', $this->value("SELECT partner_name FROM logistics_partners WHERE id = {$partner}"));
        self::assertSame(1, $this->audits('LOGISTICS_PARTNER_UPDATED', $partner));
        $this->assertDone($this->call('POST', "/logistics-partners/{$partner}/details-link"), 'POST /logistics-partners/{id}/details-link', 'Vendor Details Link');
        self::assertSame(1, $this->audits('VENDOR_DETAILS_LINK_GENERATED', $partner));

        $order = $this->createTestOrder($this->createTestClient());
        Database::connection()->exec("INSERT IGNORE INTO order_payment_status (order_id) VALUES ({$order})");
        Database::connection()->exec("UPDATE order_payment_status SET balance_amount = 2000, balance_remittance_received_at = NOW() WHERE order_id = {$order}");
        $this->assertDone($this->call('POST', "/orders/{$order}/payment/balance/exchange-rate", ['balance_inr_unknown' => '1', 'balance_exchange_rate' => '83.25']), 'POST /orders/{id}/payment/balance/exchange-rate');
        self::assertSame(83.25, (float) $this->value("SELECT balance_exchange_rate FROM order_payment_status WHERE order_id = {$order}"));
        self::assertSame(1, $this->audits('CA_EXCHANGE_RATE_RECORDED', $order));

        $doc = $this->createTestDocument($order, 'QT', 'draft');
        $reviewer = $this->createTestUser('Managing Director');
        $this->assertDone($this->call('POST', "/documents/{$doc}/reviewers", ['reviewer_ids' => [(string) $reviewer]]), 'assign a reviewer');
        $review = (int) $this->value("SELECT id FROM document_reviews WHERE document_id = {$doc} AND reviewer_id = {$reviewer}");
        $this->signIn($reviewer);
        $this->assertDone($this->call('POST', "/reviews/{$review}/reject", ['comments' => 'The freight figure is wrong']), 'POST /reviews/{id}/reject', 'sent back');
        self::assertSame('rejected', $this->value("SELECT status FROM document_reviews WHERE id = {$review}"));
    }

    // ---------------------------------------------------------------- routes Jest tested and PHPUnit did not

    /**
     * QA's route search also showed routes that Jest tests and PHPUnit did
     * not (R5-14: "keep PHPUnit and Jest suites in step route by route").
     * PHP cannot complete a real file upload inside PHPUnit (it needs
     * move_uploaded_file on an HTTP upload), so for the upload routes this
     * checks the refusal and that nothing is stored; Jest covers the upload
     * itself.
     */
    public function testRoutesJestCoveredAndPhpunitDidNot(): void
    {
        $pdo = Database::connection();
        $holderEmail = (string) $this->value("SELECT email FROM users WHERE id = {$this->holder}");
        $this->assertPage($this->call('GET', '/account'), $holderEmail, 'GET /account');
        $role = (int) $this->value("SELECT id FROM roles WHERE name = 'Viewer / Auditor'");
        $this->assertPage($this->call('GET', "/admin/roles/{$role}/permissions"), 'Viewer / Auditor', 'GET /admin/roles/{id}/permissions');
        $this->assertPage($this->call('GET', '/reference-docs/categories'), 'name="name"', 'GET /reference-docs/categories');

        $client = $this->createTestClient('route-parity-buyer@example.test');
        $order = $this->createTestOrder($client);
        $this->assertPage($this->call('GET', "/orders/{$order}/email/compose"), 'name="template_key"', 'GET /orders/{id}/email/compose');

        $type = (int) $this->value("SELECT id FROM document_types WHERE code = 'PI'");
        $previous = $pdo->query("SELECT document_type_id, user_id, use_designation_seal FROM document_type_signatories WHERE document_type_id = {$type}")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertDone($this->call('POST', "/signatories/document-types/{$type}", ['user_id' => (string) $this->holder, 'use_designation_seal' => '0']), 'POST /signatories/document-types/{id}');
        self::assertSame($this->holder, (int) $this->value("SELECT user_id FROM document_type_signatories WHERE document_type_id = {$type}"));
        // Later tests generate PIs signed by the seeded signatory.
        $pdo->exec("DELETE FROM document_type_signatories WHERE document_type_id = {$type}");
        foreach ($previous as $row) {
            $this->insert('document_type_signatories', $row);
        }

        $person = $this->createTestUser('Export Executive');
        $r = $this->call('POST', "/users/{$person}/force-reset-password", ['reason' => 'They are locked out before a buyer call']);
        $this->assertDone($r, 'POST /users/{id}/force-reset-password', 'temporary password');
        self::assertSame(1, $this->audits('PASSWORD_ADMIN_RESET', $person));
        self::assertSame(1, (int) $this->value("SELECT force_password_change FROM users WHERE id = {$person}"));

        $requester = $this->createTestUser('Export Executive');
        $pending = $this->insert('email_log', ['order_id' => $order, 'recipient_email' => 'buyer@route.test', 'subject' => 'Route test', 'body_snapshot' => 'Hello', 'status' => 'pending_approval', 'requested_by' => $requester]);
        $this->assertDone($this->call('POST', "/email-log/{$pending}/approve"), 'POST /email-log/{id}/approve');
        self::assertSame('approved', $this->value("SELECT status FROM email_log WHERE id = {$pending}"));
        self::assertSame(1, $this->audits('EMAIL_SEND_APPROVED', $pending));

        // Upload routes: refused without a file, nothing stored.
        $dispute = $this->insert('disputes', ['order_id' => $order, 'notice_date' => date('Y-m-d'), 'description' => 'Route test dispute', 'status' => 'open']);
        $product = $this->insert('order_annexure_products', ['order_id' => $order, 'name' => 'Route annexure line']);
        $supplier = $this->insert('suppliers', ['supplier_legal_name' => 'Route Upload Supplier']);
        $this->insert('order_supplier_po', ['order_id' => $order, 'supplier_id' => $supplier, 'supplier_legal_name' => 'Route Upload Supplier', 'supplier_po_reference' => 'RT-SPO-UP']);
        $filesBefore = (int) $this->value('SELECT COUNT(*) FROM file_store');
        $uploads = [
            ['/company-assets/replace', ['asset_type' => 'logo', 'name' => 'Route logo']],
            ["/disputes/{$dispute}/documents", []],
            ["/orders/{$order}/annexure/products/{$product}/images", []],
            ["/orders/{$order}/bl-copy", []],
            ["/orders/{$order}/buyer-po/documents", []],
            ["/orders/{$order}/supplier-po/documents", []],
            ["/signatories/users/{$this->holder}/upload", ['asset_kind' => 'signature', 'label' => 'Route']],
        ];
        foreach ($uploads as [$path, $fields]) {
            $r = $this->call('POST', $path, $fields);
            self::assertLessThan(500, $r['code'], "POST {$path}");
            self::assertSame('error', $r['type'], "POST {$path}");
            self::assertStringContainsString('No file was uploaded', (string) $r['flash'], "POST {$path}");
        }
        self::assertSame($filesBefore, (int) $this->value('SELECT COUNT(*) FROM file_store'), 'nothing stored');
    }

    public function testLetterOfCreditLeg(): void
    {
        $order = $this->createTestOrder($this->createTestClient('route-lc-buyer@example.test'), 'FOB', 'Irrevocable Letter of Credit at Sight');
        \App\Repositories\OrderPaymentStatusRepository::initializeForOrder($order);
        foreach ([1, 2] as $stage) {
            \App\Services\StageGateService::passAndUnlockNext($order, $stage, null);
        }
        $r = $this->call('POST', "/orders/{$order}/payment/lc/confirm-usable");
        self::assertSame('error', $r['type'], 'POST /orders/{id}/payment/lc/confirm-usable before the LC details');

        $this->assertDone($this->call('POST', "/orders/{$order}/payment/lc", ['lc_bank_name' => 'Route Test Bank', 'lc_number' => 'LC-ROUTE-001', 'lc_amount' => '10000', 'lc_charges_amount' => '150']), 'POST /orders/{id}/payment/lc');
        self::assertSame(10000.0, (float) $this->value("SELECT lc_amount FROM order_lc_details WHERE order_id = {$order}"));
        self::assertNull($this->value("SELECT lc_confirmed_at FROM order_lc_details WHERE order_id = {$order}"));

        $this->createTestDocument($order, 'PI', 'sent');
        $this->assertDone($this->call('POST', "/orders/{$order}/payment/lc/confirm-usable"), 'POST /orders/{id}/payment/lc/confirm-usable');
        self::assertNotNull($this->value("SELECT lc_confirmed_at FROM order_lc_details WHERE order_id = {$order}"));
        self::assertTrue(\App\Services\StageGateService::isUnlocked($order, 4), 'a usable LC opens Stage 4');
    }

    public function testBuyerSupplierAndClientPortalFiles(): void
    {
        $pdo = Database::connection();
        $client = $this->createTestClient();
        $order = $this->createTestOrder($client);
        $pdf = function (string $text) use ($order, $client, $pdo): int {
            $file = $this->createTestFile($order, $client);
            $pdo->exec("UPDATE file_store SET server_path = " . $pdo->quote($this->tmpFile('pdf', $text)) . ', file_size_bytes = ' . strlen($text) . " WHERE id = {$file}");
            return $file;
        };

        // The buyer's no-login link serves the issued Proforma Invoice.
        $token = \App\Repositories\OrderRepository::generateBuyerActionToken($order);
        $doc = $this->createTestDocument($order, 'PI', 'sent', $pdf('%PDF-1.4 route PI'));
        $_SESSION = [];
        $r = $this->call('GET', "/buyer-action/{$token}/proforma-invoice");
        self::assertSame('%PDF-1.4 route PI', $r['body'], 'GET /buyer-action/{token}/proforma-invoice');

        // The supplier's no-login link refuses an acknowledgment without a file.
        $supplierToken = bin2hex(random_bytes(16));
        $supplier = $this->insert('suppliers', ['supplier_legal_name' => 'Route Ack Supplier']);
        $po = $this->insert('order_supplier_po', ['order_id' => $order, 'supplier_id' => $supplier, 'supplier_legal_name' => 'Route Ack Supplier', 'supplier_po_reference' => 'RT-SPO-ACK', 'supplier_action_token_hash' => hash('sha256', $supplierToken), 'supplier_action_token_expires_at' => date('Y-m-d H:i:s', time() + 86400)]);
        $r = $this->call('POST', "/supplier-action/{$supplierToken}/acknowledgment");
        self::assertLessThan(500, $r['code'], 'POST /supplier-action/{token}/acknowledgment');
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM order_supplier_po_documents WHERE order_supplier_po_id = {$po}"), 'nothing stored without a file');

        // The client portal: account page, a message attachment and a payment screenshot.
        $this->insert('client_logins', ['client_id' => $client, 'password_hash' => 'x', 'is_active' => 1, 'force_password_change' => 0]);
        $_SESSION = ['_client_portal_client_id' => $client];
        $this->assertPage($this->call('GET', '/client/account'), 'PHPUnit Test Buyer Ltd', 'GET /client/account');
        $comment = $this->insert('order_comments', ['order_id' => $order, 'author_type' => 'staff', 'author_user_id' => $this->holder, 'body' => 'Attached']);
        $file = $pdf('%PDF-1.4 route attachment');
        $this->insert('order_comment_attachments', ['comment_id' => $comment, 'file_store_id' => $file]);
        $r = $this->call('GET', "/client/orders/{$order}/comment-attachments/{$file}/download");
        self::assertSame('%PDF-1.4 route attachment', $r['body'], 'GET /client/orders/{id}/comment-attachments/{fileId}/download');
        $shot = $pdf('%PDF-1.4 route screenshot');
        $report = $this->insert('client_payment_reports', ['order_id' => $order, 'payment_type' => 'advance', 'transaction_ref' => 'UTR-ROUTE', 'amount' => 100, 'payment_date' => date('Y-m-d'), 'screenshot_file_id' => $shot, 'status' => 'new']);
        $r = $this->call('GET', "/client/orders/{$order}/payment-reports/{$report}/screenshot");
        self::assertSame('%PDF-1.4 route screenshot', $r['body'], 'GET /client/orders/{id}/payment-reports/{reportId}/screenshot');
        unset($doc);
    }

    // ---------------------------------------------------------------- missing ids

    /** The routes QA listed (plus five found since) whose path carries a record id. */
    private const ID_ROUTES = [
        ['POST', '/admin/field-protection/{id}/approve'], ['POST', '/admin/field-protection/{id}/reject'],
        ['POST', '/admin/permission-definitions/{id}/delete'], ['GET', '/admin/permission-definitions/{id}/edit'],
        ['POST', '/admin/permissions/{id}/remove'], ['POST', '/admin/roles/{id}/delete'], ['GET', '/admin/roles/{id}/edit'],
        ['POST', '/amendments/{id}/override-reference'], ['POST', '/amendments/{id}/signed-copy'],
        ['POST', '/associates/{id}/clients'], ['POST', '/associates/{id}/clients/{id}/unlink'], ['POST', '/associates/{id}/update', self::VALID_ASSOCIATE],
        ['POST', '/ca/bank-statement/{id}/match-expense'], ['POST', '/ca/bank-statement/{id}/unmatch'],
        ['POST', '/ca/expenses/{id}/tds'], ['POST', '/ca/export-benefits/{id}/mark-received'],
        ['POST', '/ca/gst-refunds/{id}/credits'], ['POST', '/ca/gst-refunds/credits/{id}/delete'],
        ['GET', '/clients/{id}/edit'], ['POST', '/clients/{id}/override-unique-number'],
        ['POST', '/company-assets/{id}/delete'],
        ['POST', '/compliance-task-types/{id}/delete'], ['GET', '/compliance-task-types/{id}/edit'], ['POST', '/compliance-task-types/{id}/update'],
        ['POST', '/documents/{id}/cross-verify'], ['POST', '/documents/{id}/reviewers'],
        ['POST', '/email-log/{id}/cancel'], ['POST', '/email-log/{id}/reject'], ['POST', '/email-log/{id}/send-now'],
        ['GET', '/email-templates/{id}/edit'],
        ['POST', '/holidays/{id}/delete'], ['POST', '/holidays/{id}/update'],
        ['POST', '/hs-codes/{id}/delete'], ['POST', '/hs-codes/{id}/toggle'], ['POST', '/hs-codes/product-guide/{id}/delete'],
        ['POST', '/incentives/payouts/{id}/paid'],
        ['POST', '/logistics-partners/{id}/delete'], ['GET', '/logistics-partners/{id}/edit'], ['POST', '/logistics-partners/{id}/toggle'],
        ['POST', '/logistics-partners/{id}/update'], ['POST', '/logistics-partners/{id}/details-link'],
        ['GET', '/orders/{id}/comment-attachments/{id}/download'], ['POST', '/orders/{id}/dispute-visibility'],
        ['POST', '/orders/{id}/payment/advance/inr-actual/delete'], ['POST', '/orders/{id}/payment/balance/firc'], ['POST', '/orders/{id}/payment/balance/exchange-rate'],
        ['POST', '/orders/{id}/payment/balance/inr-actual/delete'], ['POST', '/orders/{id}/payment/freight/firc'],
        ['POST', '/orders/{id}/payment/freight/inr-actual'], ['POST', '/orders/{id}/payment/freight/inr-actual/delete'],
        ['POST', '/orders/{id}/pi-form/skip'], ['POST', '/orders/{id}/products/{id}'], ['POST', '/orders/{id}/products/{id}/delete'],
        ['POST', '/orders/{id}/products/{id}/duplicate'], ['POST', '/orders/{id}/products/{id}/price-approval-request'],
        ['GET', '/orders/{id}/products/{id}/price-approval'], ['POST', '/orders/{id}/products/{id}/price-approval', ['reason' => 'Route behaviour test approval', 'decision' => 'approve']], ['POST', '/orders/{id}/vendor-bills/{id}/delete'], ['GET', '/orders/{id}/zoho-check'],
        ['GET', '/payment-presets/{id}/edit'], ['POST', '/payment-presets/{id}/toggle'], ['POST', '/payment-presets/{id}/update'],
        ['GET', '/port-routes/{id}/edit'], ['POST', '/port-routes/{id}/update'],
        ['GET', '/ports/{id}/edit'], ['POST', '/ports/{id}/set-default'], ['POST', '/ports/{id}/toggle'], ['POST', '/ports/{id}/update'],
        ['GET', '/products/{id}'], ['POST', '/products/{id}/delete'], ['GET', '/products/{id}/edit'], ['POST', '/products/{id}/images/upload'],
        ['POST', '/products/{id}/misc-charges/add'], ['POST', '/products/{id}/suppliers/add'], ['POST', '/products/{id}/update'],
        ['POST', '/products/images/{id}/delete'], ['GET', '/products/images/{id}/view'], ['POST', '/products/misc-charges/{id}/delete'],
        ['POST', '/products/suppliers/{id}/delete'], ['POST', '/products/suppliers/{id}/set-primary'], ['POST', '/products/suppliers/{id}/update'],
        ['POST', '/reference-docs/categories/{id}/delete'], ['POST', '/reference-docs/categories/{id}/update'],
        ['POST', '/reference-docs/custom/{id}/delete'], ['GET', '/reference-docs/custom/{id}/edit'],
        ['POST', '/reorder-requests/{id}/approve'], ['POST', '/reviews/{id}/approve'], ['POST', '/reviews/{id}/reject'],
        ['GET', '/signatories/user-assets/{id}/preview'], ['POST', '/signatories/users/{id}/eligibility'],
        ['POST', '/suppliers/{id}/details-link'],
        ['GET', '/users/{id}/edit'], ['POST', '/users/{id}/toggle-active'], ['POST', '/users/{id}/unarchive'], ['POST', '/users/{id}/update'],
    ];

    /** A complete associate form, so the missing record is what gets refused, not a blank field. */
    private const VALID_ASSOCIATE = ['name' => 'Route Ghost Associate', 'based_in' => 'india', 'country' => 'India', 'email' => 'route-ghost@email.com', 'phone' => '+91-0000000000', 'address' => 'Demo residence, 2 Demo Street, Pune 411001, India', 'currency_code' => 'INR', 'status' => 'active', 'commission_mode' => 'ladder'];

    public function testEveryRouteAnswersAMissingIdAsNotFoundAndWritesNothing(): void
    {
        $auditBefore = (int) $this->value('SELECT COUNT(*) FROM audit_log');
        $wrong = [];
        foreach (self::ID_ROUTES as $route) {
            [$method, $pattern] = $route;
            $path = str_replace('{id}', '999999999', $pattern);
            try {
                $r = $this->call($method, $path, ($route[2] ?? []) + ['reason' => 'Route behaviour test of a missing record']);
            } catch (\Throwable $e) {
                $wrong[] = "{$method} {$pattern} → " . get_class($e) . ': ' . $e->getMessage();
                continue;
            }
            $notFound = $r['code'] === 404 || in_array($r['type'], ['error', 'warning'], true);
            if (!$notFound || $r['code'] >= 500) {
                $wrong[] = "{$method} {$pattern} → {$r['code']} " . ($r['type'] ?? '') . ' ' . ($r['flash'] ?? substr(strip_tags($r['body']), 0, 80));
            }
        }
        self::assertSame([], $wrong);
        self::assertSame(95, count(self::ID_ROUTES));
        self::assertSame($auditBefore, (int) $this->value('SELECT COUNT(*) FROM audit_log'), 'no audit row for a record that does not exist');
    }

    // ---------------------------------------------------------------- QA Round 7: the six routes with no behaviour test

    /**
     * QA Round 7 (TEST_STATISTICS): POST /admin/departments/{id}/update,
     * GET /cockpit, POST /orders/{id}/payment-schedule,
     * POST /orders/{id}/payment/milestones/{milestoneId}, its /clear, and
     * POST /procurement/{id}/cancel had no behaviour test in either suite.
     */
    public function testRoundSevenRoutesDoWhatTheySay(): void
    {
        $code = 'RT' . strtoupper(bin2hex(random_bytes(3)));
        $dept = \App\Repositories\DepartmentRepository::createDepartment($code, "Route Dept {$code}", '#123456');
        $r = $this->call('POST', "/admin/departments/{$dept}/update", ['name' => "Route Dept {$code} B", 'color' => '#654321', 'is_active' => '1']);
        $this->assertDone($r, 'POST /admin/departments/{id}/update', "Department \"Route Dept {$code} B\" saved.");
        self::assertSame(["Route Dept {$code} B", '#654321'], array_values(Database::connection()->query("SELECT name, color FROM departments WHERE id = {$dept}")->fetch(\PDO::FETCH_NUM)));
        self::assertSame(1, $this->audits('DEPARTMENT_UPDATED', $dept));
        self::assertSame('error', $this->call('POST', "/admin/departments/{$dept}/update", ['name' => 'X', 'color' => '#654321'])['type']);

        $this->assertPage($this->call('GET', '/cockpit'), 'Management cockpit', 'GET /cockpit');

        $order = $this->createTestOrder($this->createTestClient(), 'FOB', 'Extended Terms — Before Shipment');
        \App\Repositories\OrderProductRepository::add($order, 1, 'Black granite headstone', '60x30', 'Polished', '100', false, 'PCS', '45.00');
        \App\Repositories\OrderPaymentStatusRepository::initializeForOrder($order);
        $due = 'on shipment — within 3 Calendar Days of receiving the scanned Bill of Lading';
        $r = $this->call('POST', "/orders/{$order}/payment-schedule", ['milestone_pct' => ['50'], 'milestone_due' => [$due]]);
        $this->assertDone($r, 'POST /orders/{id}/payment-schedule', 'Payment schedule saved: 30% advance · 50% ');
        $milestone = (int) $this->value("SELECT id FROM order_payment_milestones WHERE order_id = {$order} AND seq = 2");
        self::assertGreaterThan(0, $milestone);
        self::assertSame('20.00', (string) $this->value("SELECT balance_pct FROM orders WHERE id = {$order}"));

        $this->createTestDocument($order, 'PI', 'approved');
        $r = $this->call('POST', "/orders/{$order}/payment/milestones/{$milestone}", ['amount' => '2250', 'inr_unknown' => '1', 'exchange_rate' => '84.1', 'bank_reference' => 'UTR-RT7', 'received_on' => date('Y-m-d')]);
        $this->assertDone($r, 'POST /orders/{id}/payment/milestones/{milestoneId}', 'bank ref UTR-RT7');
        self::assertSame('2250.00', (string) $this->value("SELECT received_amount FROM order_payment_milestones WHERE id = {$milestone}"));
        self::assertSame(1, $this->audits('MILESTONE_PAYMENT_RECORDED', $milestone));

        $r = $this->call('POST', "/orders/{$order}/payment/milestones/{$milestone}/clear", ['cleared_on' => date('Y-m-d')]);
        $this->assertDone($r, 'POST /orders/{id}/payment/milestones/{milestoneId}/clear', 'Milestone 2 cleared.');
        self::assertSame(date('Y-m-d'), substr((string) $this->value("SELECT cleared_on FROM order_payment_milestones WHERE id = {$milestone}"), 0, 10));
        self::assertSame(1, $this->audits('MILESTONE_PAYMENT_CLEARED', $milestone));
        self::assertSame(404, $this->call('POST', "/orders/{$order}/payment/milestones/999999999/clear", ['cleared_on' => date('Y-m-d')])['code']);

        $pr = \App\Repositories\PurchasingRepository::create($order, null, 'Route test blocks', null, 5.0, 'CBM', date('Y-m-d', strtotime('+5 days')), $this->holder, null);
        self::assertSame('error', $this->call('POST', "/procurement/{$pr}/cancel", ['reason' => 'no'])['type']);
        $this->assertDone($this->call('POST', "/procurement/{$pr}/cancel", ['reason' => 'Buyer dropped this line from the order']), 'POST /procurement/{id}/cancel', "PR-{$pr} cancelled.");
        self::assertSame('cancelled', $this->value("SELECT status FROM purchase_requirements WHERE id = {$pr}"));
        self::assertSame(1, $this->audits('PURCHASE_REQUIREMENT_CANCELLED', $pr));
    }

    /** Owner points 5/8/9 (2 Nov 2026): Admin → Settings → Document copies clean-up. */
    public function testDocumentCopiesCleanupRoutes(): void
    {
        $r = $this->call('GET', '/settings/document-cleanup');
        $this->assertPage($r, 'Document copies clean-up', 'GET /settings/document-cleanup');
        self::assertStringContainsString('Never removed, whatever is switched on', $r['body']);

        // D-313: on by default since 11 Nov 2026 (90 / 365 / latest only) — the test keeps whatever is set and puts it back.
        $keep = [
            'draft_days' => (string) $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'"),
            'superseded_days' => (string) $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_superseded_days'"),
            'cafin_mode' => (string) $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_cafin_mode'"),
        ];
        $bad = $this->call('POST', '/settings/document-cleanup', ['draft_days' => '45', 'superseded_days' => '0', 'cafin_mode' => 'keep_all', 'reason' => 'Save storage space now']);
        self::assertSame('error', $bad['type'], 'only the listed options are accepted');
        self::assertSame($keep['draft_days'], $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'"));

        $before = $this->audits('FIELD_EDIT');
        $r = $this->call('POST', '/settings/document-cleanup', ['draft_days' => '180', 'superseded_days' => $keep['superseded_days'], 'cafin_mode' => $keep['cafin_mode'], 'reason' => 'Save storage space now']);
        $this->assertDone($r, 'POST /settings/document-cleanup', 'Document copies clean-up settings saved.');
        self::assertSame('180', $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'"));
        self::assertSame($before + 1, $this->audits('FIELD_EDIT'));

        self::assertSame('error', $this->call('POST', '/settings/document-cleanup/run', [])['type'], 'the run needs the confirmation tick');
        $runs = $this->audits('DOCUMENT_COPY_CLEANUP_RUN');
        $r = $this->call('POST', '/settings/document-cleanup/run', ['confirm_permanent' => '1']);
        $this->assertDone($r, 'POST /settings/document-cleanup/run', 'Clean-up done:');
        self::assertSame($runs + 1, $this->audits('DOCUMENT_COPY_CLEANUP_RUN'));

        // Back to what was set before, for every later test.
        $this->call('POST', '/settings/document-cleanup', $keep + ['reason' => 'Back to the setting before this test']);
        self::assertSame($keep['draft_days'], $this->value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'"));
    }

    /** Owner follow-up on point 18 (2 Nov 2026): Admin → Settings → Remittance difference reasons. */
    public function testRemittanceDifferenceReasonsRoutes(): void
    {
        $r = $this->call('GET', '/settings/remittance-reasons');
        $this->assertPage($r, 'Remittance difference reasons', 'GET /settings/remittance-reasons');
        self::assertStringContainsString('Reasons typed in by hand', $r['body']);

        self::assertSame('error', $this->call('POST', '/settings/remittance-reasons', ['label' => 'Route test reason', 'treatment' => 'refund'])['type'], 'only the three treatments');
        $r = $this->call('POST', '/settings/remittance-reasons', ['label' => 'Route test reason added here', 'treatment' => 'excess']);
        $this->assertDone($r, 'POST /settings/remittance-reasons', 'Reason added:');
        $id = (int) $this->value("SELECT id FROM remittance_difference_reasons WHERE label = 'Route test reason added here'");
        self::assertSame(1, $this->audits('REMITTANCE_REASON_ADDED', $id));

        $r = $this->call('POST', "/settings/remittance-reasons/{$id}/update", ['label' => 'Route test reason renamed', 'treatment' => 'excess', 'sort_order' => '999']);
        $this->assertDone($r, 'POST /settings/remittance-reasons/{id}/update', 'Reason saved:');
        self::assertSame('Route test reason renamed', $this->value("SELECT label FROM remittance_difference_reasons WHERE id = {$id}"));

        $r = $this->call('POST', "/settings/remittance-reasons/{$id}/toggle", []);
        $this->assertDone($r, 'POST /settings/remittance-reasons/{id}/toggle', 'is switched off');
        self::assertSame('0', (string) $this->value("SELECT is_active FROM remittance_difference_reasons WHERE id = {$id}"));
        self::assertSame(1, $this->audits('REMITTANCE_REASON_DEACTIVATED', $id));
    }

    /** Owner decision 2 Nov 2026 (D-238): "Re-push all clients and products" on the Zoho Sync page, through the real router. */
    public function testZohoRepushMasterDataRoute(): void
    {
        \App\Repositories\CompanySettingsRepository::set('zoho_sync_clients', '0');
        \App\Repositories\CompanySettingsRepository::set('zoho_sync_products', '0');
        self::assertSame('error', $this->call('POST', '/ca/zoho-sync/repush-master-data', [])['type'], 'both switches off — nothing to re-push');
        \App\Repositories\CompanySettingsRepository::set('zoho_sync_clients', '1');
        $before = $this->audits('ZOHO_MASTER_DATA_REPUSH');
        $this->assertDone($this->call('POST', '/ca/zoho-sync/repush-master-data', []), 'POST /ca/zoho-sync/repush-master-data', 'sent to Zoho Books again');
        self::assertSame($before + 1, $this->audits('ZOHO_MASTER_DATA_REPUSH'));
        \App\Repositories\CompanySettingsRepository::set('zoho_sync_clients', '0');
    }

    /** Owner decision 2 Nov 2026 (D-235): the associate TDS settings and register routes, through the real router. */
    public function testAssociateTdsRoutes(): void
    {
        $this->assertPage($this->call('GET', '/settings/associate-tds'), 'Associate TDS', 'GET /settings/associate-tds');
        $post = ['associate_tds_section' => '194H', 'associate_tds_pct' => '2', 'associate_tds_threshold_inr' => '20000', 'associate_tds_no_pan_pct' => '20',
            'associate_15cb_required' => '1', 'zoho_tds_tax_id' => '', 'reason' => 'Route test: CA confirmed the values.'];
        self::assertSame('error', $this->call('POST', '/settings/associate-tds', ['associate_tds_section' => 'abc'] + $post)['type'], 'a section like 194H only');
        $this->assertDone($this->call('POST', '/settings/associate-tds', ['associate_tds_threshold_inr' => '25000'] + $post), 'POST /settings/associate-tds', 'Saved.');
        self::assertSame('25000', (string) $this->value("SELECT setting_value FROM incentive_settings WHERE setting_key = 'associate_tds_threshold_inr'"));
        $this->call('POST', '/settings/associate-tds', $post);

        $this->assertPage($this->call('GET', '/associates/tds'), 'TDS on associate commission', 'GET /associates/tds');
        $orderId = $this->createTestOrder($this->createTestClient());
        $assoc = $this->insert('associates', ['name' => 'Route TDS Associate', 'based_in' => 'india', 'currency_code' => 'INR', 'email' => 'route-tds-' . bin2hex(random_bytes(3)) . '@assoc.test', 'status' => 'active']);
        $payout = $this->insert('incentive_payouts', ['order_id' => $orderId, 'payee_kind' => 'associate', 'associate_id' => $assoc, 'role' => 'associate', 'amount_inr' => 25000,
            'incentive_month' => '2026-10', 'status' => 'paid', 'paid_on' => date('Y-m-d'), 'paid_inr' => 24500, 'tds_inr' => 500, 'tds_rate' => 2, 'tds_section' => '194H']);
        self::assertSame('error', $this->call('POST', "/associates/tds/{$payout}/challan", ['tds_challan_no' => 'x', 'tds_challan_date' => date('Y-m-d')])['type']);
        $this->assertDone($this->call('POST', "/associates/tds/{$payout}/challan", ['tds_challan_no' => '0510308 01112026 00012', 'tds_challan_date' => date('Y-m-d')]), 'POST /associates/tds/{payoutId}/challan', 'Challan saved.');
        self::assertSame(1, $this->audits('ASSOCIATE_TDS_CHALLAN_RECORDED', $payout));
    }

    /** Owner decision 2 Nov 2026 (point 4): the Agreements register's routes, through the real router. */
    public function testAgreementsRoutes(): void
    {
        $supplierId = $this->insert('suppliers', ['supplier_legal_name' => 'Route Agreement Quarry', 'is_active' => 1]);
        $this->assertPage($this->call('GET', '/agreements?view=list'), 'Agreements', 'GET /agreements');
        $this->assertPage($this->call('GET', "/agreements/new?party_type=supplier&party_id={$supplierId}"), 'Add an agreement', 'GET /agreements/new');
        $r = $this->call('POST', '/agreements', ['party_type' => 'supplier', 'party_id_supplier' => (string) $supplierId, 'agreement_type' => 'Commercial NDA', 'signed_on' => '2026-10-01']);
        self::assertSame('Attach the signed copy of the agreement (PDF, Word or a scan).', $r['flash'], 'POST /agreements needs the signed copy');
        $file = $this->insert('file_store', ['file_origin' => 'RECEIVED', 'server_path' => $this->tmpFile('pdf', '%PDF-1.4 route agreement'), 'uuid_filename' => 'route-agreement.pdf', 'original_filename' => 'nda.pdf', 'file_size_bytes' => 24, 'mime_type' => 'application/pdf']);
        $id = \App\Repositories\AgreementRepository::create(['party_type' => 'supplier', 'party_id' => $supplierId, 'agreement_type' => 'Commercial NDA', 'signed_on' => '2026-10-01', 'expires_on' => '2027-10-01', 'file_id' => $file], $this->holder);
        $this->assertPage($this->call('GET', "/agreements/{$id}/edit"), 'Edit an agreement', 'GET /agreements/{id}/edit');
        $this->assertDone($this->call('POST', "/agreements/{$id}/update", ['agreement_type' => 'Commercial NDA', 'signed_on' => '2026-10-01', 'expires_on' => '2027-12-31']), 'POST /agreements/{id}/update', 'Agreement updated.');
        self::assertSame('2027-12-31', $this->value("SELECT expires_on FROM agreements WHERE id = {$id}"));
        $r = $this->call('GET', "/agreements/{$id}/file");
        self::assertSame(200, $r['code'], 'GET /agreements/{id}/file');
        self::assertStringContainsString('%PDF-1.4 route agreement', $r['body']);
        self::assertSame(1, $this->audits('AGREEMENT_DOWNLOADED', $id));
        self::assertSame('error', $this->call('POST', "/agreements/{$id}/terminate", ['terminated_on' => '2026-11-02', 'terminated_reason' => 'x'])['type'], 'a reason is needed');
        $this->assertDone($this->call('POST', "/agreements/{$id}/terminate", ['terminated_on' => '2026-11-02', 'terminated_reason' => 'Route test — ended by consent']), 'POST /agreements/{id}/terminate', 'recorded as ended');
        self::assertSame(1, $this->audits('AGREEMENT_TERMINATED', $id));
        $this->assertPage($this->call('GET', "/suppliers/{$supplierId}/edit"), 'Agreements', 'supplier page card');
    }

    /** Owner decision (2 Nov 2026, gap-list Q-6): ECGC limit + declaration, claim tracking, Missing eBRC / FIRC report. */
    public function testComplianceTrackingRoutes(): void
    {
        $clientId = $this->createTestClient();
        $orderId = $this->createTestOrder($clientId);
        $this->assertDone($this->call('POST', "/clients/{$clientId}/ecgc", ['ecgc_limit_amount' => '50000', 'ecgc_limit_currency' => 'usd', 'ecgc_limit_ref' => 'ECGC/CL/ROUTE']), 'POST /clients/{id}/ecgc', 'ECGC credit limit saved.');
        self::assertSame('USD', $this->value("SELECT ecgc_limit_currency FROM clients WHERE id = {$clientId}"));
        self::assertSame(1, $this->audits('CLIENT_ECGC_LIMIT_SET', $clientId));
        self::assertSame('error', $this->call('POST', "/orders/{$orderId}/ecgc-declaration", ['ecgc_declared_on' => '2026-11-01', 'ecgc_declaration_ref' => 'x'])['type'], 'a reference is needed');
        $this->assertDone($this->call('POST', "/orders/{$orderId}/ecgc-declaration", ['ecgc_declared_on' => '2026-11-01', 'ecgc_declaration_ref' => 'ECGC/DECL/ROUTE']), 'POST /orders/{id}/ecgc-declaration', 'declaration to ECGC recorded');
        self::assertSame(1, $this->audits('ORDER_ECGC_DECLARED', $orderId));
        $benefitId = $this->insert('ca_export_benefits', ['order_id' => $orderId, 'scheme_name' => 'RODTEP', 'claimed_amount' => '1000.00', 'claimed_at' => '2026-11-01', 'currency_code' => 'INR', 'recorded_by' => $this->holder]);
        $this->assertDone($this->call('POST', "/orders/{$orderId}/export-benefits/{$benefitId}/tracking", ['claim_status' => 'sanctioned', 'sanctioned_amount' => '950', 'sanctioned_at' => '2026-11-02', 'claim_deadline' => '2027-10-01']), 'POST /orders/{id}/export-benefits/{benefitId}/tracking', 'claim updated');
        self::assertSame('950.00', $this->value("SELECT sanctioned_amount FROM ca_export_benefits WHERE id = {$benefitId}"));
        $this->assertPage($this->call('GET', '/reports/missing-ebrc'), 'Missing eBRC / FIRC', 'GET /reports/missing-ebrc');
    }

    /** Owner decision D-245 P2: a line below its floor goes to the MD, who approves it on its own page. */
    public function testLinePriceApprovalRoutes(): void
    {
        $pdo = Database::connection();
        // QA 13 Nov 2026 (D-347 stale test): the D-245 worked-example settings (margin 20 %, other costs 2.5 %), all pinned.
        self::pinWorkedExamplePricing();
        $pdo->exec("UPDATE incentive_settings SET setting_value = '1' WHERE setting_key = 'program_enabled'"); // staff floor 1,287.50 above the minimum 1,250.00
        $orderId = $this->createTestOrder($this->createTestClient());
        $productId = \App\Repositories\ProductRepository::create(['name' => 'Route Priced Granite', 'specifications' => 'Block', 'hs_code' => '68022310', 'reference_unit' => 'CBM'], $this->holder);
        $supplier = \App\Repositories\ProductSupplierRepository::create(['product_id' => $productId, 'supplier_name' => 'Route Quarry', 'location' => null, 'contact_person' => null, 'contact_phone' => null, 'contact_email' => null,
            'fob_source' => 'direct', 'fob_value' => 80000, 'factory_cost' => null, 'transportation_cost' => null, 'packing_cost' => null, 'loading_cost' => null, 'cha_cost' => null, 'is_primary' => 1, 'notes' => null], $this->holder);
        \App\Repositories\PricingRepository::setSupplierDates($supplier, date('Y-m-d'), null);
        $line = \App\Repositories\OrderProductRepository::add($orderId, 1, 'Route Priced Granite', null, null, '10', false, 'CBM', '1300.00', '68022310');
        \App\Repositories\OrderProductRepository::setCatalogProduct($line, $productId);
        self::assertSame('error', $this->call('POST', "/orders/{$orderId}/products/{$line}/price-approval-request")['type'], 'in range: nothing to ask');
        $pdo->exec("UPDATE order_products SET unit_price = 1260.00 WHERE id = {$line}");
        $this->assertDone($this->call('POST', "/orders/{$orderId}/products/{$line}/price-approval-request"), 'POST /orders/{id}/products/{productId}/price-approval-request', 'Sent to the MD');
        $this->assertPage($this->call('GET', "/orders/{$orderId}/products/{$line}/price-approval"), 'Approve a price below the floor', 'GET /orders/{id}/products/{productId}/price-approval');
        self::assertSame('error', $this->call('POST', "/orders/{$orderId}/products/{$line}/price-approval", ['reason' => 'x'])['type'], 'a reason is needed');
        $this->assertDone($this->call('POST', "/orders/{$orderId}/products/{$line}/price-approval", ['reason' => 'Route test — volume order agreed', 'decision' => 'approve']), 'POST /orders/{id}/products/{productId}/price-approval', 'Price approved');
        self::assertSame(1, $this->audits('LINE_PRICE_APPROVED', $line));
        $pdo->exec("UPDATE incentive_settings SET setting_value = '0' WHERE setting_key = 'program_enabled'");
    }
}
