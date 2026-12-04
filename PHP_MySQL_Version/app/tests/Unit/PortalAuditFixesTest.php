<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Helpers\AuditWords;
use PHPUnit\Framework\TestCase;

/**
 * Audit 4 Dec 2026 (D-465, owner: "go with recommendation"): the small fixes found in the portal / staff audit.
 * Node twin: portalAuditFixes.test.js.
 */
final class PortalAuditFixesTest extends TestCase
{
    private function read(string $p): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4) . '/' . $p);
    }

    public function testRecentActivityInPlainWords(): void
    {
        self::assertSame('Signed in', AuditWords::action('LOGIN_SUCCESS_2FA'));
        self::assertSame('Chose a department', AuditWords::action('DEPARTMENT_SELECTED'));
        self::assertSame('Associate payment advice revised', AuditWords::action('ASSOCIATE_PAYMENT_ADVICE_REVISED'));
        self::assertSame('Client #1', AuditWords::entity('clients', 1));
        self::assertSame('Department membership #3', AuditWords::entity('user_department_memberships', '3'));
        self::assertSame('Associate registration #2', AuditWords::entity('associate_registrations', 2));
        self::assertSame('Address', AuditWords::entity('address', null));
        self::assertSame('—', AuditWords::entity(null, null));
        self::assertSame('04 Dec 2026, 10:20', AuditWords::when('2026-12-04 10:20:16'));
        $view = $this->read('PHP_MySQL_Version/app/views/dashboard/index.php');
        self::assertStringContainsString('<th>When</th><th>Who</th><th>What</th><th>On</th>', $view);
        self::assertStringContainsString('AuditWords::action(', $view);
    }

    public function testAssociatePortalWording(): void
    {
        $orders = $this->read('PHP_MySQL_Version/app/views/associate_portal/orders.php');
        self::assertStringContainsString('Earned — to be paid on the date shown', $orders);
        self::assertStringNotContainsString('[date]', $orders);
        $statement = $this->read('PHP_MySQL_Version/app/views/associate_portal/_statement.php');
        self::assertStringContainsString("'In our payment of ' . \$__d(\$c['payout_run_on']) . ' (due from ' . \$__d(\$c['due_on']) . ')'", $statement);
        self::assertStringNotContainsString(', paid on ', $statement);
        $profile = $this->read('PHP_MySQL_Version/app/views/associate_portal/profile.php');
        self::assertStringContainsString('Not signed yet', $profile);
        self::assertStringContainsString('No notices about this order yet.', $this->read('PHP_MySQL_Version/app/views/associate_portal/order.php'));
    }

    public function testPortalDownloadsNeverAnswerWithBareText(): void
    {
        $c = $this->read('PHP_MySQL_Version/app/src/Controllers/AssociatePortalController.php');
        foreach (['Payment advice not found.', 'Document not found.', 'No signed agreement is on file yet.', 'No agreement has been sent to you yet.'] as $m) {
            self::assertStringContainsString("self::notFound('{$m}')", $c, $m);
            self::assertStringNotContainsString("echo '{$m}'", $c, $m);
        }
    }

    public function testLabelsNeverBreakMidWordAndSearchBoxesAreStyled(): void
    {
        foreach (['PHP_MySQL_Version/public_html/assets/css/app.css', 'NODE_MySQL_Version/app/public/css/app.css'] as $css) {
            $s = $this->read($css);
            self::assertStringContainsString('table.kv th { overflow-wrap: normal; white-space: nowrap;', $s, $css);
            self::assertStringContainsString('input[type=search]{padding:0.55rem 0.75rem;', $s, $css);
        }
    }
}
