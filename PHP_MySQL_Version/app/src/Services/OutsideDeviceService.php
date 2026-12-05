<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Repositories\CompanySettingsRepository;

/**
 * Owner decision D-463 (4 Dec 2026): a buyer or an associate enters the e-mailed login code once on a device; the device
 * is then remembered for login_remember_device_outside_days (default 90, 0 = always ask). Staff keep their own setting
 * (login_remember_browser_days, D-369). The cookie "selector.validator.signature" is HttpOnly, SameSite=Lax, Secure
 * except in local dev, signed with APP_ENCRYPTION_KEY; the server keeps the selector, a SHA-256 of the validator and a
 * fingerprint of the password hash — a password change forgets every remembered device.
 * D-507 (owner 5 Dec 2026: "approve"): each person has his own cookie ("nexacrest_device_<party>_<id>"), so a browser
 * remembers every buyer / associate who entered his code on it (up to MAX_PEOPLE; the one used longest ago makes room).
 * The older shared cookie ("nexacrest_device_<party>") is still read, so passes issued before D-507 keep working.
 * Node twin: src/services/outsideDeviceService.js.
 */
final class OutsideDeviceService
{
    public const PARTIES = ['client', 'associate'];
    public const MAX_DAYS = 180;
    /** D-507: at most this many people of one kind remembered on one browser. */
    public const MAX_PEOPLE = 10;

    public static function days(): int
    {
        $d = (int) (CompanySettingsRepository::get('login_remember_device_outside_days') ?? '90');
        return max(0, min(self::MAX_DAYS, $d));
    }

    /** D-507: with an id, that person's own cookie; without, the shared cookie used before D-507 (still read). */
    public static function cookieName(string $party, ?int $partyId = null): string
    {
        return 'nexacrest_device_' . $party . ($partyId !== null ? '_' . $partyId : '');
    }

    /** D-507: the per-person cookies of this kind on this browser: [party id => value]. */
    private static function personCookies(string $party): array
    {
        $out = [];
        foreach ($_COOKIE as $name => $value) {
            if (preg_match('/^nexacrest_device_' . preg_quote($party, '/') . '_(\d+)$/', (string) $name, $m) === 1) {
                $out[(int) $m[1]] = (string) $value;
            }
        }
        return $out;
    }

    private static function clearCookie(string $name): void
    {
        if (!headers_sent()) {
            setcookie($name, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => !Env::isLocal(), 'httponly' => true, 'samesite' => 'Lax']);
        }
        unset($_COOKIE[$name]);
    }

    /** D-507: makes room for one more person — drops the pass used longest ago (an unknown one first). */
    private static function makeRoom(string $party, int $partyId): void
    {
        $others = self::personCookies($party);
        unset($others[$partyId]);
        while (count($others) >= self::MAX_PEOPLE) {
            $oldest = null;
            $oldestAt = PHP_INT_MAX;
            foreach ($others as $id => $value) {
                $stmt = Database::connection()->prepare('SELECT COALESCE(last_used_at, created_at) FROM outside_remembered_devices WHERE selector = :s AND party = :p LIMIT 1');
                $stmt->execute(['s' => explode('.', $value)[0], 'p' => $party]);
                $at = ($t = $stmt->fetchColumn()) ? (int) strtotime((string) $t) : 0;
                if ($at < $oldestAt) {
                    [$oldest, $oldestAt] = [$id, $at];
                }
            }
            self::clearCookie(self::cookieName($party, (int) $oldest));
            unset($others[$oldest]);
        }
    }

    /** D-471 / D-507: forget this person on this browser (his own cookie, and the shared one). */
    public static function forgetHere(string $party, int $partyId): void
    {
        self::clearCookie(self::cookieName($party, $partyId));
        self::clearCookie(self::cookieName($party));
    }

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, 'outside-device|' . (string) (Env::get('APP_ENCRYPTION_KEY', '') ?? ''));
    }

    private static function fp(string $passwordHash): string
    {
        return hash('sha256', $passwordHash);
    }

    /** Remembers this device for the buyer / associate; returns the cookie value ('' when the setting is 0). */
    public static function remember(string $party, int $partyId, string $passwordHash): string
    {
        $days = self::days();
        if ($days <= 0 || !in_array($party, self::PARTIES, true)) {
            return '';
        }
        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $expires = time() + $days * 86400;
        Database::connection()->prepare('INSERT INTO outside_remembered_devices (party, party_id, selector, validator_hash, password_fp, expires_at)
            VALUES (:p, :i, :s, :h, :f, :e)')->execute(['p' => $party, 'i' => $partyId, 's' => $selector, 'h' => hash('sha256', $validator),
            'f' => self::fp($passwordHash), 'e' => date('Y-m-d H:i:s', $expires)]);
        $value = $selector . '.' . $validator . '.' . self::sign($party . '|' . $selector . '.' . $validator);
        self::makeRoom($party, $partyId);
        if (!headers_sent()) {
            setcookie(self::cookieName($party, $partyId), $value, ['expires' => $expires, 'path' => '/', 'secure' => !Env::isLocal(), 'httponly' => true, 'samesite' => 'Lax']);
        }
        $_COOKIE[self::cookieName($party, $partyId)] = $value;
        return $value;
    }

    /** True when this device carries a valid, unexpired remembered sign-in for this buyer / associate and his current password. */
    public static function isRemembered(string $party, int $partyId, string $passwordHash, ?string $cookie = null): bool
    {
        if (self::days() <= 0 || !in_array($party, self::PARTIES, true)) {
            return false;
        }
        if ($cookie === null) {
            // D-507: his own cookie first, then the shared one issued before D-507.
            foreach ([self::cookieName($party, $partyId), self::cookieName($party)] as $__name) {
                if (isset($_COOKIE[$__name]) && self::isRemembered($party, $partyId, $passwordHash, (string) $_COOKIE[$__name])) {
                    return true;
                }
            }
            return false;
        }
        $parts = explode('.', $cookie);
        if (count($parts) !== 3 || !hash_equals(self::sign($party . '|' . $parts[0] . '.' . $parts[1]), $parts[2])) {
            return false;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM outside_remembered_devices WHERE selector = :s AND party = :p LIMIT 1');
        $stmt->execute(['s' => $parts[0], 'p' => $party]);
        $row = $stmt->fetch();
        if (!$row || (int) $row['party_id'] !== $partyId || strtotime((string) $row['expires_at']) < time()
            || !hash_equals((string) $row['password_fp'], self::fp($passwordHash))
            || !hash_equals((string) $row['validator_hash'], hash('sha256', $parts[1]))) {
            return false;
        }
        Database::connection()->prepare('UPDATE outside_remembered_devices SET last_used_at = NOW() WHERE id = :id')->execute(['id' => $row['id']]);
        return true;
    }

    /** "New login to your NexaCrest account" — sent when a device is remembered for the first time. */
    public static function newDeviceNotice(string $party, string $email, string $who): void
    {
        $body = "Hello {$who},\n\nYour NexaCrest account was just signed in to from a new device or browser. It will be remembered for "
            . self::days() . " days, so you will not need a code there.\n\nIf this was not you, change your password now — that also forgets every remembered device.\n\nNexaCrest International";
        try {
            EmailService::sendPlainText($email, 'New login to your NexaCrest account', $body, true, 'login_code', $party === 'client' ? 'buyer' : 'associate');
        } catch (\Throwable) {
            // a notice only — the login itself already succeeded
        }
    }
}
