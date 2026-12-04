<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Owner decision D-214 (2026-10-31), phase 2: the one rule for "may this
 * person, in the department they are working as, see this kind of money?".
 * Every page, list, report, document download, file download and dossier
 * asks here instead of repeating its own check. Sales sees the selling side,
 * Procurement the buying side, Logistics only logistics costs; Finance,
 * management, the auditors and the CA see everything. Port: moneyVisibility.js.
 */
final class MoneyVisibility
{
    public const SELLING = 'selling';
    public const BUYER_PAYMENTS = 'buyer_payments';
    public const PURCHASE = 'purchase';
    public const LOGISTICS = 'logistics';
    /** D-496 (owner 4 Dec 2026, "sale executive no need to see the buyer invoices… at any cost"): CI and FDN. */
    public const BUYER_INVOICES = 'buyer_invoices';

    /** money class => the permission that shows it */
    public const PERMISSIONS = [
        self::SELLING => 'view_selling_prices',
        self::BUYER_PAYMENTS => 'view_buyer_payments',
        self::PURCHASE => 'view_purchase_prices',
        self::LOGISTICS => 'view_logistics_costs',
        self::BUYER_INVOICES => 'view_buyer_invoices', // D-496
    ];

    /** Document type code => the money it carries (types not listed carry none). */
    public const DOCUMENT_CLASSES = [
        'QT' => self::SELLING, 'BUYERPO' => self::SELLING, 'PI' => self::SELLING, 'OC' => self::SELLING,
        'AMD' => self::SELLING, 'COOPREP' => self::SELLING, 'ESI' => self::SELLING,
        'FDN' => self::BUYER_INVOICES, 'CI' => self::BUYER_INVOICES, // D-496: buyer invoices are not Sales'
        'CHECKLIST_2_FINANCE' => self::BUYER_PAYMENTS,
        'SUPPO' => self::PURCHASE,
        'BLI' => self::LOGISTICS,
    ];

    /** What money a document type carries, or null for none. */
    public static function documentClass(?string $typeCode): ?string
    {
        return self::DOCUMENT_CLASSES[strtoupper((string) $typeCode)] ?? null;
    }

    /** Whether the signed-in person may see this class of money. */
    public static function can(string $class): bool
    {
        $user = AuthService::currentUser();
        if ($user === null || !isset(self::PERMISSIONS[$class])) {
            return false;
        }
        return PermissionService::can((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null, self::PERMISSIONS[$class]);
    }

    /** Whether the signed-in person may see the money a document type carries. */
    /**
     * D-496 (owner 4 Dec 2026, "must be future proof"): document types that carry no money — anyone who may open the
     * order sees them. CAFIN has its own rule (view_cafin). Any other type not in DOCUMENT_CLASSES is CLOSED: only people
     * who see every kind of money (Finance, MD / ED, Admin) see it until it is classified (MoneySeparationTest checks that
     * every document type is listed).
     */
    public const NO_MONEY_DOCUMENTS = ['PL', 'ANNEXA', 'BLE', 'CHECKLIST', 'CHECKLIST_3_PACKING', 'CHECKLIST_4_SHIPPING',
        'SOP_A_SALES', 'SOP_B_SALES', 'STAGEGATE', 'WALLREF'];
    public const OWN_RULE_DOCUMENTS = ['CAFIN'];

    /** D-496: whether a document type is classified (money class, no money, or its own rule). */
    public static function isClassified(string $typeCode): bool
    {
        return isset(self::DOCUMENT_CLASSES[$typeCode]) || in_array($typeCode, self::NO_MONEY_DOCUMENTS, true) || in_array($typeCode, self::OWN_RULE_DOCUMENTS, true);
    }

    public static function canSeeDocument(?string $typeCode): bool
    {
        $class = self::documentClass($typeCode);
        if ($class !== null) {
            return self::can($class);
        }
        if ($typeCode === null || $typeCode === '' || self::isClassified($typeCode)) {
            return true;
        }
        foreach (array_keys(self::PERMISSIONS) as $c) { // D-496: an unclassified type is closed by default
            if (!self::can($c)) {
                return false;
            }
        }
        return true;
    }

    /** Order costs and expense receipts: Finance and management only. */
    public const FINANCIALS = 'financials';

    /** Whether the signed-in person may have this stored file, by the money it shows. */
    public static function canSeeFile(int $fileId): bool
    {
        $class = \App\Repositories\FileStoreRepository::moneyClassFor($fileId);
        if ($class === null) {
            return true;
        }
        if ($class === self::FINANCIALS) {
            $user = AuthService::currentUser();
            return $user !== null && PermissionService::can((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null, 'manage_order_financials');
        }
        return self::can($class);
    }

    /** @return array{selling:bool,buyer_payments:bool,purchase:bool,logistics:bool,client:bool} for views */
    public static function flags(): array
    {
        $flags = [];
        foreach (array_keys(self::PERMISSIONS) as $class) {
            $flags[$class] = self::can($class);
        }
        $flags['client'] = self::seesClient();
        return $flags;
    }

    /**
     * Owner decision D-214 (D1–D12): "Logistics sees the client name,
     * Procurement only the order number". False while the signed-in person
     * works as a Procurement designation (QA Round 7, R7-N02).
     */
    public static function seesClient(): bool
    {
        $user = AuthService::currentUser();
        if ($user === null) {
            return true;
        }
        // QA ACC-16: an effective Super Admin (a delegation too, as on Node) sees the client —
        // except during a preview, which shows exactly the previewed designation.
        if (ActiveDepartmentService::preview() === null && SuperAdminService::isEffective((int) $user['id'])) {
            return true;
        }
        $roleId = ActiveDepartmentService::effectiveRoleId((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null);
        return $roleId === null || !self::isProcurementRole($roleId);
    }

    /** @var array<int,bool> */
    private static array $procurementRoles = [];

    public static function isProcurementRole(int $roleId): bool
    {
        if (!isset(self::$procurementRoles[$roleId])) {
            $stmt = \App\Config\Database::connection()->prepare(
                "SELECT COUNT(*) FROM department_designations dd JOIN departments d ON d.id = dd.department_id WHERE dd.role_id = :r AND d.code = 'PROC'"
            );
            $stmt->execute(['r' => $roleId]);
            self::$procurementRoles[$roleId] = (int) $stmt->fetchColumn() > 0;
        }
        return self::$procurementRoles[$roleId];
    }
}
