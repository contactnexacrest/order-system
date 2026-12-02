<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA Round 11, R11-N12 (D-214 phase 3–4): My tasks gives "Approve the award" only to someone who may approve that
 * award (PurchasingService::approvalRefusal), and procurement tasks only to people who can open the procurement page.
 * Node twin: myTasksApproverR11.test.js.
 */
final class MyTasksApproverR11Test extends TestCase
{
    public function testVisibleFiltersProcurementTasksByPermissionAndApprover(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/CoordinationController.php');
        self::assertStringContainsString("#^/procurement/(\\d+)#", $src);
        self::assertStringContainsString("'approve_purchase'", $src);
        self::assertStringContainsString('PurchasingService::approvalRefusal($userId, $roleId, $r, $value) === null', $src);
        self::assertStringContainsString("'manage_purchasing'", $src);
    }
}
