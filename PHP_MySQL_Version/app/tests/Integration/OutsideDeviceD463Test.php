<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Repositories\AssociateRepository;
use App\Repositories\CompanySettingsRepository;
use App\Services\AssociatePortalService;
use App\Services\ClientPortalService;
use App\Services\OutsideDeviceService;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-463 (4 Dec 2026): buyers and associates enter the e-mailed login code once on a device; it is then
 * remembered for login_remember_device_outside_days (default 90, 0 = always ask); a password change forgets it.
 * Node twin: outsideDeviceD463.test.js.
 */
final class OutsideDeviceD463Test extends DbTestCase
{
    private const PASSWORD = 'Known-Password-123!';
    private ?string $daysBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];
        $_COOKIE = [];
        $this->daysBefore = CompanySettingsRepository::get('login_remember_device_outside_days');
        CompanySettingsRepository::set('login_remember_device_outside_days', '90');
    }

    protected function tearDown(): void
    {
        CompanySettingsRepository::set('login_remember_device_outside_days', (string) ($this->daysBefore ?? '90'));
        $_COOKIE = [];
        $_SESSION = [];
        parent::tearDown();
    }

    public function testTheSettingIsSeededAt90(): void
    {
        self::assertSame('90', (string) $this->daysBefore);
        self::assertSame(90, OutsideDeviceService::days());
    }

    public function testABuyerEntersTheCodeOncePerDevice(): void
    {
        $email = 'd463-buyer-' . bin2hex(random_bytes(4)) . '@nexacrest.test';
        $clientId = $this->createTestClient($email);
        Database::connection()->prepare('INSERT INTO client_logins (client_id, password_hash, force_password_change) VALUES (:c, :h, 0)')
            ->execute(['c' => $clientId, 'h' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
        $r = ClientPortalService::attemptLogin($email, self::PASSWORD);
        self::assertSame('requires_code', $r['status'], 'a new device asks for the code');
        self::assertSame('ok', ClientPortalService::completeLogin($r['dev_code'])['status']);
        self::assertNotEmpty($_COOKIE[OutsideDeviceService::cookieName('client', $clientId)] ?? '', 'the device is remembered (D-507: his own cookie)');

        $_SESSION = [];
        self::assertSame('ok', ClientPortalService::attemptLogin($email, self::PASSWORD)['status'], 'the same device: no code');
        self::assertSame($clientId, ClientPortalService::currentClientId());
        self::assertStringContainsString('remembered device', (string) Database::connection()->query("SELECT reason FROM audit_log WHERE action_type = 'CLIENT_LOGIN_SUCCESS' AND entity_id = {$clientId} ORDER BY id DESC LIMIT 1")->fetchColumn());

        // A password change forgets the device.
        Database::connection()->prepare('UPDATE client_logins SET password_hash = :h WHERE client_id = :c')->execute(['h' => password_hash(self::PASSWORD, PASSWORD_DEFAULT), 'c' => $clientId]);
        $_SESSION = [];
        self::assertSame('requires_code', ClientPortalService::attemptLogin($email, self::PASSWORD)['status']);

        // 0 = always ask.
        CompanySettingsRepository::set('login_remember_device_outside_days', '0');
        $_SESSION = [];
        self::assertSame('requires_code', ClientPortalService::attemptLogin($email, self::PASSWORD)['status']);
    }

    public function testAnAssociateEntersTheCodeOncePerDeviceAndACookieForAnotherPersonDoesNotWork(): void
    {
        $staff = $this->createTestUser('Admin');
        $mk = function () use ($staff): array {
            $id = AssociateRepository::create(['name' => 'D463 Assoc ' . bin2hex(random_bytes(3)), 'based_in' => 'abroad', 'currency_code' => 'USD',
                'email' => 'd463-assoc-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active', 'portal_enabled' => 1], $staff);
            AssociateRepository::setFields($id, ['portal_enabled' => 1, 'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
            return AssociateRepository::find($id);
        };
        $a = $mk();
        $r = AssociatePortalService::attemptLogin((string) $a['email'], self::PASSWORD);
        self::assertSame('code_sent', $r['status']);
        self::assertTrue(AssociatePortalService::verifyCode($r['code']));
        $_SESSION = [];
        self::assertSame('signed_in', AssociatePortalService::attemptLogin((string) $a['email'], self::PASSWORD)['status']);
        self::assertSame((int) $a['id'], AssociatePortalService::currentId());

        $b = $mk();
        $_SESSION = [];
        self::assertSame('code_sent', AssociatePortalService::attemptLogin((string) $b['email'], self::PASSWORD)['status'], "another associate on this device still needs his code");
        // D-507 (owner 5 Dec 2026): once B has entered his code too, the browser remembers both.
        $rb = AssociatePortalService::attemptLogin((string) $b['email'], self::PASSWORD);
        self::assertTrue(AssociatePortalService::verifyCode($rb['code']));
        $_SESSION = [];
        self::assertSame('signed_in', AssociatePortalService::attemptLogin((string) $a['email'], self::PASSWORD)['status'], 'A is still remembered after B');
        $_SESSION = [];
        self::assertSame('signed_in', AssociatePortalService::attemptLogin((string) $b['email'], self::PASSWORD)['status'], 'and B is remembered');
        // A's pass under B's name does not open B's account.
        $_SESSION = [];
        $_COOKIE[OutsideDeviceService::cookieName('associate', (int) $b['id'])] = $_COOKIE[OutsideDeviceService::cookieName('associate', (int) $a['id'])];
        self::assertSame('code_sent', AssociatePortalService::attemptLogin((string) $b['email'], self::PASSWORD)['status'], "another person's pass is refused");
        $_SESSION = [];
        $_COOKIE[OutsideDeviceService::cookieName('associate', (int) $a['id'])] = 'forged.value.signature';
        self::assertSame('code_sent', AssociatePortalService::attemptLogin((string) $a['email'], self::PASSWORD)['status'], 'a forged cookie is refused');
        // A pass issued before D-507 (the shared cookie) still works.
        $_SESSION = [];
        $_COOKIE = [OutsideDeviceService::cookieName('associate') => OutsideDeviceService::remember('associate', (int) $a['id'], (string) AssociateRepository::find((int) $a['id'])['password_hash'])];
        self::assertSame('signed_in', AssociatePortalService::attemptLogin((string) $a['email'], self::PASSWORD)['status'], 'the older shared cookie is still read');
    }

    /** D-507: at most MAX_PEOPLE people of one kind on one browser — the pass used longest ago makes room. */
    public function testTheBrowserKeepsAtMostTenPeopleDroppingTheOldest(): void
    {
        $_COOKIE = [];
        $ids = [];
        for ($i = 1; $i <= OutsideDeviceService::MAX_PEOPLE; $i++) {
            $ids[] = $id = 900000 + $i + random_int(0, 9999) * 100;
            OutsideDeviceService::remember('associate', $id, 'hash');
            Database::connection()->prepare("UPDATE outside_remembered_devices SET last_used_at = :t WHERE party = 'associate' AND party_id = :id")
                ->execute(['t' => date('Y-m-d H:i:s', time() - 3600 * (20 - $i)), 'id' => $id]); // the first one is the oldest
        }
        self::assertCount(10, array_filter(array_keys($_COOKIE), fn ($n) => str_starts_with((string) $n, 'nexacrest_device_associate_')));
        $new = 990000 + random_int(0, 9999);
        OutsideDeviceService::remember('associate', $new, 'hash');
        self::assertArrayNotHasKey(OutsideDeviceService::cookieName('associate', $ids[0]), $_COOKIE, 'the oldest made room');
        self::assertArrayHasKey(OutsideDeviceService::cookieName('associate', $ids[1]), $_COOKIE);
        self::assertArrayHasKey(OutsideDeviceService::cookieName('associate', $new), $_COOKIE);
        self::assertCount(10, array_filter(array_keys($_COOKIE), fn ($n) => str_starts_with((string) $n, 'nexacrest_device_associate_')));
    }
}
