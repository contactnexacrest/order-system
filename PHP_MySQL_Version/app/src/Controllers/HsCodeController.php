<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\HsCodeProductGuideRepository;
use App\Repositories\HsCodeRepository;
use App\Services\AuthService;

/**
 * Master list order creation's HS code field picks from — a genuine gap
 * before this: there was no format enforcement at all (the app's own
 * built-in default, '6802.93', was itself wrong — a real Indian HS code
 * is 6 or 8 plain digits, no dot). Deliberately gated behind its own
 * permission (manage_hs_codes), separate from ordinary order-entry
 * access, so a new code always passes through a privileged person
 * before it can ever appear on an order.
 */
final class HsCodeController
{
    public function index(array $params): void
    {
        View::render('hs_codes/index', [
            'codes' => HsCodeRepository::all(),
            'productGuide' => HsCodeProductGuideRepository::all(),
        ], 'layout/base');
    }

    /** D-302 (point 11): "+ Add a new HS code" on the product form comes back to that form. */
    private static function returnTo(): string
    {
        $to = (string) ($_POST['return_to'] ?? '');
        return preg_match('#^/products/(create|\d+/edit|fix-hs-codes)$#', $to) === 1 ? $to : '/hs-codes';
    }

    public function create(array $params): void
    {
        $code = trim((string) ($_POST['code'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));

        if (!preg_match('/^\d{6}$|^\d{8}$/', $code)) {
            Flash::set('error', 'HS code must be exactly 6 or 8 digits, no dots or other characters.');
            header('Location: ' . self::returnTo());
            return;
        }
        if ($description === '') {
            Flash::set('error', 'A description is required.');
            header('Location: ' . self::returnTo());
            return;
        }
        if (HsCodeRepository::findByCode($code)) {
            Flash::set('error', "HS code {$code} already exists.");
            header('Location: ' . self::returnTo());
            return;
        }

        $user = AuthService::currentUser();
        $id = HsCodeRepository::create($code, $description, (int) $user['id']);
        AuditLogRepository::log((int) $user['id'], 'HS_CODE_ADDED', 'hs_codes', $id, null, null, "{$code}: {$description}");
        Flash::set('success', "HS code {$code} added.");
        header('Location: ' . self::returnTo());
    }

    public function update(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $description = trim((string) ($_POST['description'] ?? ''));
        $usageNote = trim((string) ($_POST['usage_note'] ?? '')) ?: null;
        if ($description === '') {
            Flash::set('error', 'A description is required.');
            header('Location: /hs-codes');
            return;
        }
        $existing = HsCodeRepository::all();
        $row = null;
        foreach ($existing as $r) {
            if ((int) $r['id'] === $id) {
                $row = $r;
            }
        }
        if (!$row) {
            Flash::set('error', 'HS code not found.');
            header('Location: /hs-codes');
            return;
        }

        $user = AuthService::currentUser();
        HsCodeRepository::updateDescription($id, $description, $usageNote);
        AuditLogRepository::log((int) $user['id'], 'HS_CODE_UPDATED', 'hs_codes', $id, 'description', $row['description'], $description);
        Flash::set('success', 'HS code updated.');
        header('Location: /hs-codes');
    }

    /**
     * Point 4 — bulk import from a pasted block (Excel's own tab-separated
     * copy/paste format works directly; comma-separated also accepted for
     * hand-typed lines).
     */
    public function bulkImport(array $params): void
    {
        $raw = (string) ($_POST['bulk_codes'] ?? '');
        if (trim($raw) === '') {
            Flash::set('error', 'Paste at least one line (Code, Description) to import.');
            header('Location: /hs-codes#hs-bulk');
            return;
        }

        $user = AuthService::currentUser();
        $result = HsCodeRepository::bulkImport($raw, (int) $user['id']);

        if (!empty($result['inserted'])) {
            AuditLogRepository::log((int) $user['id'], 'HS_CODE_BULK_IMPORTED', 'hs_codes', null, null, null, implode(', ', $result['inserted']));
        }

        $message = count($result['inserted']) . ' HS code(s) added.';
        if (!empty($result['skipped'])) {
            Flash::set('error', $message . ' Skipped: ' . implode(' | ', $result['skipped']));
        } else {
            Flash::set('success', $message);
        }
        header('Location: /hs-codes#hs-bulk');
    }

    /** Point 4 — bulk import for the Product Guide reference (Product, Code, optional Note). */
    public function importProductGuide(array $params): void
    {
        $raw = (string) ($_POST['bulk_guide'] ?? '');
        if (trim($raw) === '') {
            Flash::set('error', 'Paste at least one line (Product, Code, Note) to import.');
            header('Location: /hs-codes#hs-guide');
            return;
        }

        $user = AuthService::currentUser();
        $result = HsCodeProductGuideRepository::bulkImport($raw, (int) $user['id']);

        if ($result['inserted'] > 0) {
            AuditLogRepository::log((int) $user['id'], 'HS_CODE_GUIDE_IMPORTED', 'hs_code_product_examples', null, null, null, (string) $result['inserted']);
        }

        $message = $result['inserted'] . ' product guide row(s) added.';
        if (!empty($result['skipped'])) {
            Flash::set('error', $message . ' Skipped: ' . implode(' | ', $result['skipped']));
        } else {
            Flash::set('success', $message);
        }
        header('Location: /hs-codes#hs-guide');
    }

    public function deleteProductGuideEntry(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('hs_code_product_examples', $id, '/hs-codes', 'product guide entry')) {
            return;
        }
        $user = AuthService::currentUser();
        HsCodeProductGuideRepository::delete($id);
        AuditLogRepository::log((int) $user['id'], 'HS_CODE_GUIDE_DELETED', 'hs_code_product_examples', $id, null, null, null);
        Flash::set('success', 'Product guide entry removed.');
        header('Location: /hs-codes#hs-guide');
    }

    public function toggleActive(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('hs_codes', $id, '/hs-codes', 'HS code')) {
            return;
        }
        $user = AuthService::currentUser();
        HsCodeRepository::toggleActive($id);
        AuditLogRepository::log((int) $user['id'], 'HS_CODE_TOGGLED', 'hs_codes', $id, null, null, null);
        Flash::set('success', 'Status updated.');
        header('Location: /hs-codes');
    }

    public function delete(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $existing = HsCodeRepository::all();
        $row = null;
        foreach ($existing as $r) {
            if ((int) $r['id'] === $id) {
                $row = $r;
            }
        }
        if (!$row) {
            Flash::set('error', 'HS code not found.');
            header('Location: /hs-codes');
            return;
        }
        if (HsCodeRepository::usageCount($row['code']) > 0) {
            Flash::set('error', 'This HS code is already used on at least one order — deactivate it instead of deleting.');
            header('Location: /hs-codes');
            return;
        }

        $user = AuthService::currentUser();
        HsCodeRepository::delete($id);
        AuditLogRepository::log((int) $user['id'], 'HS_CODE_DELETED', 'hs_codes', $id, null, $row['code'], null);
        Flash::set('success', 'HS code deleted.');
        header('Location: /hs-codes');
    }
}
