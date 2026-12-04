<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Audit 4 Dec 2026 (owner: the tool must look established): the dashboard's Recent Activity
 * shows plain words instead of raw codes — "Signed in", "Client #1", "04 Dec 2026, 10:20" —
 * not "LOGIN_SUCCESS_2FA", "clients 1", "2026-12-04 10:20:16". The Audit Log keeps the codes.
 * Mirrors Node helpers/auditWords.js.
 */
final class AuditWords
{
    /** A few everyday codes get their own words; every other code is read out ("ASSOCIATE_PAYMENT_ADVICE_REVISED" → "Associate payment advice revised"). */
    private const ACTIONS = [
        'LOGIN_SUCCESS' => 'Signed in',
        'LOGIN_SUCCESS_2FA' => 'Signed in',
        'LOGIN_FAILED' => 'Sign-in failed',
        'LOGOUT' => 'Signed out',
        'DEPARTMENT_SELECTED' => 'Chose a department',
        'CLIENT_LOGIN_SUCCESS' => 'Buyer signed in to the portal',
        'ASSOCIATE_LOGIN' => 'Associate signed in to the portal',
    ];

    /** Short forms written in capitals ("Amendment MD approved", "PI generated"). */
    private const ABBREVIATIONS = ['md', 'ed', 'pi', 'qt', 'po', 'kyc', 'lc', 'ci', 'bl', 'cafin', 'gst', 'tds', 'fx', 'ecgc', 'csv', 'pdf', 'docx', 'cha', 'hs', 'ca', 'fy', 'sop', 'otp', 'id', 'fob', 'inr', 'usd', 'utr'];

    private const ENTITIES = [
        'users' => 'User',
        'user_department_memberships' => 'Department membership',
        'client_intake_submissions' => 'Quotation request',
        'incentive_payouts' => 'Payout',
        'order_products' => 'Order line',
    ];

    public static function action(?string $code): string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return '—';
        }
        if (isset(self::ACTIONS[$code])) {
            return self::ACTIONS[$code];
        }
        $words = (string) preg_replace('/\b2fa\b/', 'with code', str_replace('_', ' ', strtolower($code)));
        $words = (string) preg_replace_callback('/\b(' . implode('|', self::ABBREVIATIONS) . ')\b/', static fn (array $m): string => strtoupper($m[1]), $words);
        return ucfirst(str_replace('zoho', 'Zoho', $words));
    }

    public static function entity(?string $table, $id): string
    {
        $table = trim((string) $table);
        if ($table === '') {
            return '—';
        }
        $name = self::ENTITIES[$table] ?? ucfirst(str_replace('_', ' ', (string) preg_replace('/(?<!s)s$/', '', $table)));
        return $id !== null && (string) $id !== '' ? $name . ' #' . $id : $name;
    }

    /** '2026-12-04 10:20:16' → '04 Dec 2026, 10:20'. */
    public static function when(?string $value): string
    {
        if (!$value || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T](\d{2}:\d{2}))?/', $value, $m)) {
            return (string) $value;
        }
        return Dates::short($value) . (isset($m[1]) ? ', ' . $m[1] : '');
    }
}
