<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Services\ReviewWorkflowService;
use PHPUnit\Framework\TestCase;

/**
 * D-449 (2 Dec 2026, QA R11-N14): the CAFIN is internal (D-068, D-106) — not "waiting on someone", no reviewer
 * assignment, not in My Reviews. Node twin: cafinNoReviewD449.test.js.
 */
final class CafinNoReviewD449Test extends TestCase
{
    public function testTheRuleIsInEveryPlace(): void
    {
        self::assertSame(['CAFIN'], ReviewWorkflowService::NO_REVIEW_TYPES);
        $root = dirname(__DIR__, 2);
        $service = (string) file_get_contents($root . '/src/Services/ReviewWorkflowService.php');
        self::assertStringContainsString('throw new \RuntimeException(self::NO_REVIEW_MESSAGE);', $service);
        $view = (string) file_get_contents($root . '/views/orders/show.php');
        self::assertStringContainsString('continue; // D-449 (QA R11-N14)', $view);
        self::assertStringContainsString('needs no review (D-449).</p><?php elseif ($canApproveDocuments)', $view);
        // Test run 3 Dec 2026: its panel says "Internal — no review needed", never "Not sent for review".
        self::assertStringContainsString("\$reviewState = 'internal';", $view);
        self::assertStringContainsString('<span class="review-pill info">Internal — no review needed</span>', $view);
        self::assertStringContainsString('<strong>No review needed.</strong> The CAFIN is an internal document', $view);
        $repo = (string) file_get_contents($root . '/src/Repositories/DocumentReviewRepository.php');
        self::assertSame(2, substr_count($repo, "dtc.code <> \\'CAFIN\\'"));
    }
}
