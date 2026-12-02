<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA Round 11: R11-N11 — the SOP's Supplier & Logistics Payments Guide links are served at /sop-guides/<file>
 * (only .pdf / .docx from docs/guides, same sign-in and SOP-library check as the SOP); R10-N09 — the client page's
 * "Full report" button also checks the per-client scope at Own / Department level. Node twin:
 * sopGuidesAndClientReportLinkR11.test.js.
 */
final class SopGuidesAndClientReportLinkR11Test extends TestCase
{
    public function testGuideRouteAndLinkRewrite(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertStringContainsString("\$router->get('/sop-guides/{file}', [\$sop, 'guide'], [SessionAuth::required()]);", (string) file_get_contents($root . '/public_html/index.php'));
        $sop = (string) file_get_contents($root . '/app/src/Controllers/SopController.php');
        self::assertStringContainsString("str_replace('](./guides/', '](/sop-guides/', \$markdown)", $sop);
        self::assertStringContainsString("in_array(\$ext, ['pdf', 'docx'], true)", $sop);
        self::assertFileExists($root . '/docs/guides/Supplier_and_Logistics_Payments_Guide.pdf');
        self::assertFileExists($root . '/docs/guides/Supplier_and_Logistics_Payments_Guide.docx');
    }

    public function testFullReportButtonChecksTheClientScope(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 2) . '/views/clients/show.php');
        self::assertStringContainsString("ReportAccess::clientIdsInScope('per_client')) === null || in_array((int) \$client['id'], \$__scopeIds, true)", $view);
    }
}
