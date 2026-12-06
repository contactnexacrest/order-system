<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Controllers\AssetController;
use App\Controllers\SignatoryController;
use App\Helpers\Flash;
use App\Repositories\UserRepository;
use App\Services\FounderAssetGuard;
use App\Tests\Support\DbTestCase;

/**
 * D-514 (owner 6 Dec 2026, "approve and build it") and D-516 (same day): a
 * protected founder's (MD / ED) signature and designation seal can be changed
 * only by a founder — the MD or the ED, for either founder; the company seal and the fallback signature only by a founder.
 * Node twin: tests/integration/founderAssetGuardD514.test.js.
 */
final class FounderAssetGuardD514Test extends DbTestCase
{
    /** @return array{0:int,1:int} MD id, ED id */
    private function founders(): array
    {
        $ids = Database::connection()->query('SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.is_protected_account = 1 ORDER BY r.name = "Managing Director" DESC, u.id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertGreaterThanOrEqual(2, count($ids), 'the MD and ED protected accounts exist');
        return [(int) $ids[0], (int) $ids[1]];
    }

    private function activeAssetCount(int $userId): int
    {
        $s = Database::connection()->prepare('SELECT COUNT(*) FROM user_signature_assets WHERE user_id = :u AND is_active = 1');
        $s->execute(['u' => $userId]);
        return (int) $s->fetchColumn();
    }

    private function post(callable $action): ?string
    {
        Flash::pull();
        ob_start();
        try {
            $action();
        } finally {
            ob_end_clean();
        }
        $all = Flash::pull();
        return (end($all) ?: [])['message'] ?? null;
    }

    public function testTheRuleItself(): void
    {
        [$md, $ed] = $this->founders();
        $mdUser = UserRepository::findById($md);
        $edUser = UserRepository::findById($ed);
        $admin = UserRepository::findById($this->createTestUser('Admin'));
        $other = $this->createTestUser('Admin');

        self::assertTrue(FounderAssetGuard::canChangeUserImages($mdUser, $md), 'the MD changes their own');
        self::assertTrue(FounderAssetGuard::canChangeUserImages($edUser, $md), 'D-516: the ED can change the MD\'s');
        self::assertTrue(FounderAssetGuard::canChangeUserImages($mdUser, $ed), 'D-516: the MD can change the ED\'s');
        self::assertFalse(FounderAssetGuard::canChangeUserImages($admin, $md), 'Admin cannot change the MD\'s');
        self::assertTrue(FounderAssetGuard::canChangeUserImages($admin, $other), 'other people\'s stay as before');

        foreach (['seal', 'signature'] as $type) {
            self::assertTrue(FounderAssetGuard::canChangeCompanyAsset($mdUser, $type));
            self::assertTrue(FounderAssetGuard::canChangeCompanyAsset($edUser, $type));
            self::assertFalse(FounderAssetGuard::canChangeCompanyAsset($admin, $type));
        }
        foreach (['logo', 'watermark'] as $type) {
            self::assertTrue(FounderAssetGuard::canChangeCompanyAsset($admin, $type), 'logo and watermark stay with Admin');
        }
    }

    public function testAdminIsRefusedOnTheMdsImagesAndTheCompanySeal(): void
    {
        [$md] = $this->founders();
        $_SESSION = ['_auth_user_id' => $this->createTestUser('Admin')];
        $before = $this->activeAssetCount($md);

        $_POST = ['asset_kind' => 'signature', 'label' => 'Test'];
        $_FILES = [];
        self::assertSame(FounderAssetGuard::OWN_ONLY_MESSAGE, $this->post(fn () => (new SignatoryController())->uploadUserAsset(['id' => $md])));

        $assetId = (int) Database::connection()->query("SELECT id FROM user_signature_assets WHERE user_id = {$md} AND is_active = 1 LIMIT 1")->fetchColumn();
        if ($assetId > 0) {
            self::assertSame(FounderAssetGuard::OWN_ONLY_MESSAGE, $this->post(fn () => (new SignatoryController())->deactivateUserAsset(['id' => $assetId])));
        }
        self::assertSame($before, $this->activeAssetCount($md), 'nothing of the MD\'s changed');

        foreach (['seal', 'signature'] as $type) {
            $_POST = ['asset_type' => $type, 'name' => 'Test'];
            self::assertSame(FounderAssetGuard::COMPANY_MESSAGE, $this->post(fn () => (new AssetController())->replace([])));
        }
    }

    public function testScreensHideWhatThePersonCannotDo(): void
    {
        $_SESSION = ['_auth_user_id' => $this->createTestUser('Admin')];
        ob_start();
        (new SignatoryController())->index([]);
        $sig = (string) ob_get_clean();
        self::assertStringContainsString('Protected founder account — only the Managing Director or the Executive Director can change its signature or seal.', $sig);

        ob_start();
        (new AssetController())->index([]);
        $assets = (string) ob_get_clean();
        self::assertSame(2, substr_count($assets, 'data-founder-locked'), 'company seal and fallback signature tiles are locked for Admin');
        self::assertStringContainsString('used only when no signatory is set at all, and on documents made before signatories existed', $assets);

        [$md] = $this->founders();
        $_SESSION = ['_auth_user_id' => $md];
        ob_start();
        (new SignatoryController())->index([]);
        self::assertStringNotContainsString('data-founder-locked', (string) ob_get_clean(), 'D-516: the MD sees Upload / Remove on both founders');
        ob_start();
        (new AssetController())->index([]);
        self::assertStringNotContainsString('data-founder-locked', (string) ob_get_clean(), 'the MD sees every Replace button');
    }
}
