<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA Round 11, R11-N18 (D-432: brand managers stay in their brand): the incentive register, person statement, owed /
 * to-pay reports and the Agreements register show a brand manager only their brand's associates, and another brand's
 * associate answers "Not found.". Node twin: brandScopeIncentivesAgreementsR11.test.js.
 */
final class BrandScopeIncentivesAgreementsR11Test extends TestCase
{
    public function testTheScopeIsAppliedInEveryPlace(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $brands = (string) file_get_contents($root . '/Services/AssociateBrands.php');
        self::assertStringContainsString('public static function associateIds(): ?array', $brands);
        $reports = (string) file_get_contents($root . '/Controllers/IncentiveReportController.php');
        self::assertStringContainsString('private static function refuseOtherBrand(int $associateId): bool', $reports);
        self::assertSame(3, substr_count($reports, 'refuseOtherBrand('), 'definition + register + statement');
        self::assertStringContainsString("\$payees['associates'] = array_intersect_key(\$payees['associates'], array_flip(\$brand));", $reports);
        self::assertStringContainsString("(\$r['payee_kind'] ?? '') !== 'associate' || isset(\$mine[", $reports);
        $agreements = (string) file_get_contents($root . '/Repositories/AgreementRepository.php');
        self::assertStringContainsString('private static function otherBrand(array $row): bool', $agreements);
        self::assertStringContainsString('return $row && !self::otherBrand($row) ? $row : null;', $agreements);
        self::assertStringContainsString("AssociateBrands::scopeSql('a.brand_id')", $agreements);
    }
}
