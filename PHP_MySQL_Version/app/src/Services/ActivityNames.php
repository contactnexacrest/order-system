<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Helpers\AuditWords;

/**
 * App audit 5 Dec 2026 (owner "approve all", mockup a01): the dashboard's Recent Activity names what was
 * acted on ("Admin", "NC/SC/ORD/26/0412030", "Acme Stone Ltd") instead of "User #1" / "Department membership #1",
 * and leaves the routine sign-in / sign-out rows out (the Audit Log page still lists them; D-466 unchanged).
 * One lookup per kind of record on the page, so it stays cheap. Node twin: services/activityNames.js.
 */
final class ActivityNames
{
    /** Routine sign-ins and sign-outs (and the department picked while signing in) — left out of the dashboard feed. Failed sign-ins stay (they matter). */
    public const SIGN_IN_ACTIONS = [
        'LOGIN_SUCCESS', 'LOGIN_SUCCESS_2FA', 'LOGIN_SUCCESS_BACKUP_CODE', 'LOGIN_SUCCESS_REMEMBERED_BROWSER',
        'LOGOUT', 'CLIENT_LOGIN_SUCCESS', 'CLIENT_LOGOUT', 'ASSOCIATE_LOGIN', 'DEPARTMENT_SELECTED',
    ];

    /** Records named by a column of their own table. */
    private const NAMED = [
        'users' => 'SELECT id, name AS label FROM users',
        'user_department_memberships' => 'SELECT m.id, CONCAT(u.name, IFNULL(CONCAT(' · ', dd.title, ' · ', d.name), '')) AS label FROM user_department_memberships m JOIN users u ON u.id = m.user_id LEFT JOIN department_designations dd ON dd.id = m.designation_id LEFT JOIN departments d ON d.id = dd.department_id',
        'orders' => 'SELECT id, order_reference AS label FROM orders',
        'clients' => 'SELECT id, company_legal_name AS label FROM clients',
        'associates' => 'SELECT id, name AS label FROM associates',
        'suppliers' => 'SELECT id, supplier_legal_name AS label FROM suppliers',
        'logistics_partners' => 'SELECT id, partner_name AS label FROM logistics_partners',
        'catalog_products' => 'SELECT id, name AS label FROM catalog_products',
        'documents' => 'SELECT id, document_reference AS label FROM documents',
        'client_intake_submissions' => 'SELECT id, company_legal_name AS label FROM client_intake_submissions',
        'amendments' => 'SELECT id, amendment_reference AS label FROM amendments',
    ];

    /** Records that belong to one order: named by that order's reference. */
    private const ORDER_SCOPED = [
        'order_payment_status', 'order_shipping', 'order_products', 'disputes', 'email_log', 'order_supplier_po',
        'order_vendor_bills', 'order_buyer_po_documents', 'order_freight', 'order_packing', 'order_bl_endorsements',
        'order_payment_receipts',
    ];

    /**
     * Adds 'entity_label' (the record's name, or '' when none is found) and 'entity_kind' (the kind of record in
     * words, e.g. "User") to each audit row.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function label(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $type = (string) ($r['entity_type'] ?? '');
            if ($type !== '' && ($r['entity_id'] ?? null) !== null && (isset(self::NAMED[$type]) || in_array($type, self::ORDER_SCOPED, true))) {
                $ids[$type][(int) $r['entity_id']] = true;
            }
        }
        $names = [];
        foreach ($ids as $type => $set) {
            $list = implode(',', array_map('intval', array_keys($set)));
            $sql = isset(self::NAMED[$type])
                ? self::NAMED[$type] . (str_contains(self::NAMED[$type], ' m JOIN ') ? ' WHERE m.id IN (' : ' WHERE id IN (') . $list . ')'
                : "SELECT x.id, o.order_reference AS label FROM `{$type}` x JOIN orders o ON o.id = x.order_id WHERE x.id IN ({$list})";
            try {
                foreach (Database::connection()->query($sql)->fetchAll() as $row) {
                    $names[$type][(int) $row['id']] = (string) ($row['label'] ?? '');
                }
            } catch (\Throwable $e) {
                // A table missing on an older database: fall back to the kind of record in words.
            }
        }
        foreach ($rows as $i => $r) {
            $type = (string) ($r['entity_type'] ?? '');
            $rows[$i]['entity_kind'] = $type === '' ? '' : AuditWords::entity($type, null);
            $rows[$i]['entity_label'] = trim((string) ($names[$type][(int) ($r['entity_id'] ?? 0)] ?? ''));
        }
        return $rows;
    }
}
