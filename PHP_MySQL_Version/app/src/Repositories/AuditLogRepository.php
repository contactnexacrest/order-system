<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;
use App\Services\TestModeService;

final class AuditLogRepository
{
    public static function log(
        ?int $userId,
        string $actionType,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $fieldName = null,
        ?string $oldValue = null,
        ?string $newValue = null,
        ?string $reason = null
    ): void {
        // Test Mode (docs/schema.sql Section V) — no audit trail for
        // actions on test-flagged records. Only the entity types that can
        // actually resolve to a test order/client are checked; everything
        // else (settings, permissions, users, the Product Catalog, ...) is
        // never test data and always gets logged normally.
        if (TestModeService::isTestEntity($entityType, $entityId)) {
            return;
        }
        Database::connection()->prepare(
            'INSERT INTO audit_log
                (user_id, acting_as, action_type, entity_type, entity_id, field_name, old_value, new_value, reason, ip_address)
             VALUES
                (:user_id, :acting_as, :action_type, :entity_type, :entity_id, :field_name, :old_value, :new_value, :reason, :ip)'
        )->execute([
            'user_id'     => $userId,
            // Owner decision D-214: the department and designation the person acted as.
            'acting_as'   => $userId !== null ? \App\Services\ActiveDepartmentService::actingLabel($userId) : null,
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'field_name'  => $fieldName,
            'old_value'   => $oldValue,
            'new_value'   => $newValue,
            'reason'      => $reason,
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);

        // Owner decision (2026-10-26): the audit log is a record, never a
        // mail trigger. It used to email every logged action (90+ mails
        // for one order, so the few that needed someone to act got lost).
        // Mail that asks a person to do something goes out explicitly via
        // NotificationRepository::create() at the action itself.
    }

    /**
     * Spec Section 14/17 — the audit log viewer. Read-only by design: no
     * method here ever updates or deletes a row (the schema also denies
     * UPDATE/DELETE at the DB-user grant level — see schema.sql comment
     * on this table). Filters are all optional/combinable; results are
     * newest-first with simple offset paging.
     *
     * @return array<int, array<string,mixed>>
     */
    public static function search(
        ?string $entityType = null,
        ?int $entityId = null,
        ?int $userId = null,
        ?string $actionType = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        int $limit = 100,
        int $offset = 0,
        ?array $userIds = null,
        ?string $q = null
    ): array {
        [$where, $params] = self::filters($entityType, $entityId, $userId, $actionType, $dateFrom, $dateTo, $userIds, $q);
        $sql = 'SELECT al.*, u.name AS user_name
                FROM audit_log al LEFT JOIN users u ON u.id = al.user_id';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        // D-268: id breaks ties within the same second, so "latest first" is stable.
        $sql .= ' ORDER BY al.created_at DESC, al.id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return self::maskSecrets($stmt->fetchAll());
    }

    /** D-466: how many entries match the same filters as search() — for "Page 2 of 14". */
    public static function countMatching(
        ?string $entityType = null,
        ?int $entityId = null,
        ?int $userId = null,
        ?string $actionType = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?array $userIds = null,
        ?string $q = null
    ): int {
        [$where, $params] = self::filters($entityType, $entityId, $userId, $actionType, $dateFrom, $dateTo, $userIds, $q);
        $sql = 'SELECT COUNT(*) FROM audit_log al LEFT JOIN users u ON u.id = al.user_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * The WHERE parts shared by search() and countMatching().
     * D-466: $q is one search box — the person's name, the action (typed as words or as the code), an order
     * reference or a client's name. It never searches the old / new values or the reason, so it cannot be
     * used to find an amount someone may not see (D-229).
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private static function filters(?string $entityType, ?int $entityId, ?int $userId, ?string $actionType, ?string $dateFrom, ?string $dateTo, ?array $userIds, ?string $q): array
    {
        $where = [];
        $params = [];
        // D-379: the Audit log at Own / Department — only these people's actions (an empty list matches nothing).
        if ($userIds !== null) {
            $where[] = $userIds === [] ? '1 = 0' : 'al.user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
        }
        if ($entityType) {
            $where[] = 'al.entity_type = :entity_type';
            $params['entity_type'] = $entityType;
        }
        if ($entityId) {
            $where[] = 'al.entity_id = :entity_id';
            $params['entity_id'] = $entityId;
        }
        if ($userId) {
            $where[] = 'al.user_id = :user_id';
            $params['user_id'] = $userId;
        }
        if ($actionType) {
            $where[] = 'al.action_type = :action_type';
            $params['action_type'] = $actionType;
        }
        if ($dateFrom) {
            $where[] = 'DATE(al.created_at) >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo) {
            $where[] = 'DATE(al.created_at) <= :date_to';
            $params['date_to'] = $dateTo;
        }
        $q = trim((string) $q);
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = "(u.name LIKE :q_name OR al.action_type LIKE :q_action
                OR (al.entity_type = 'orders' AND al.entity_id IN (SELECT id FROM orders WHERE order_reference LIKE :q_order))
                OR (al.entity_type = 'clients' AND al.entity_id IN (SELECT id FROM clients WHERE company_legal_name LIKE :q_client)))";
            $params['q_name'] = $like;
            $params['q_action'] = '%' . addcslashes(strtoupper((string) preg_replace('/\s+/', '_', $q)), '%\\') . '%';
            $params['q_order'] = $like;
            $params['q_client'] = $like;
        }
        return [$where, $params];
    }

    /**
     * D-466 (owner 4 Dec 2026, replaces D-268's "plus actions on the orders they can open"): the dashboard's
     * Recent Activity for everyone without the audit-log permission — only their own actions.
     *
     * @return array<int, array<string,mixed>>
     */
    public static function recentOwn(int $userId, int $limit = 10): array
    {
        return self::search(null, null, $userId, null, null, null, $limit, 0);
    }

    /**
     * App audit 5 Dec 2026 (owner "approve all", mockup a01): the dashboard's Recent Activity without the
     * routine sign-in / sign-out rows; the Audit Log page still lists them. $userId null = everyone (D-466:
     * only with the audit-log permission). Node twin: auditLogRepository.recentWithout().
     *
     * @param list<string> $excludeActions
     * @return array<int, array<string,mixed>>
     */
    public static function recentWithout(array $excludeActions, ?int $userId, int $limit = 10): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'al.user_id = :user_id';
            $params['user_id'] = $userId;
        }
        if ($excludeActions !== []) {
            $in = [];
            foreach (array_values($excludeActions) as $i => $code) {
                $in[] = ":x{$i}";
                $params["x{$i}"] = $code;
            }
            $where[] = 'al.action_type NOT IN (' . implode(', ', $in) . ')';
        }
        $sql = 'SELECT al.*, u.name AS user_name FROM audit_log al LEFT JOIN users u ON u.id = al.user_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY al.created_at DESC, al.id DESC LIMIT ' . (int) $limit;
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return self::maskSecrets($stmt->fetchAll());
    }

    /** @return string[] distinct action_type values, for the filter dropdown */
    public static function distinctActionTypes(): array
    {
        $stmt = Database::connection()->query('SELECT DISTINCT action_type FROM audit_log ORDER BY action_type');
        return array_column($stmt->fetchAll(), 'action_type');
    }

    /**
     * Real gap this closes: audit_log has no order_id column — every row
     * is keyed by (entity_type, entity_id) against whatever table it
     * actually happened to (documents, disputes, amendments, email_log),
     * one hop away from the order itself. search()'s entity_type/entity_id
     * filter can only show ONE of those at a time, so there was no way to
     * see "everything that happened on this order" without already
     * knowing every document/dispute/amendment/email_log id it has and
     * filtering each separately. This unions across every order-scoped
     * entity_type the app actually logs against, using each related
     * table's own order_id to resolve which rows belong to this order.
     *
     * @return array<int, array<string,mixed>>
     */
    public static function forOrder(int $orderId): array
    {
        // External QA report L-23: order_payment_status/order_supplier_po
        // are logged against (CA_INR_ACTUAL_* already did before this fix;
        // ADVANCE/BALANCE_PAYMENT_*, SUPPLIER_PO_SAVED/SIGNED are new), but
        // this method never looked at either entity type — every one of
        // those entries existed in audit_log yet was invisible on the
        // order's own audit trail, the one place a "cannot be traced"
        // defect actually gets fixed from a user's point of view.
        $sql = "SELECT al.*, u.name AS user_name
                FROM audit_log al LEFT JOIN users u ON u.id = al.user_id
                WHERE (al.entity_type = 'orders' AND al.entity_id = :order_id_1)
                   OR (al.entity_type = 'documents' AND al.entity_id IN (SELECT id FROM documents WHERE order_id = :order_id_2))
                   OR (al.entity_type = 'disputes' AND al.entity_id IN (SELECT id FROM disputes WHERE order_id = :order_id_3))
                   OR (al.entity_type = 'amendments' AND al.entity_id IN (SELECT id FROM amendments WHERE order_id = :order_id_4))
                   OR (al.entity_type = 'email_log' AND al.entity_id IN (SELECT id FROM email_log WHERE order_id = :order_id_5))
                   OR (al.entity_type = 'order_payment_status' AND al.entity_id = :order_id_6)
                   OR (al.entity_type = 'order_supplier_po' AND al.entity_id IN (SELECT id FROM order_supplier_po WHERE order_id = :order_id_7))
                ORDER BY al.created_at DESC";
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute([
            'order_id_1' => $orderId,
            'order_id_2' => $orderId,
            'order_id_3' => $orderId,
            'order_id_4' => $orderId,
            'order_id_5' => $orderId,
            'order_id_6' => $orderId,
            'order_id_7' => $orderId,
        ]);
        return $stmt->fetchAll();
    }

    /**
     * Owner decision 1 Nov 2026 (C-14): a Zoho secret edited before secrets
     * were masked may sit in an older audit row; it is never shown again.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function maskSecrets(array $rows): array
    {
        foreach ($rows as &$row) {
            if (($row['entity_type'] ?? '') === 'company_settings' && \App\Helpers\SecretSetting::isSecret((string) ($row['field_name'] ?? ''))) {
                $row['old_value'] = \App\Helpers\SecretSetting::forAudit($row['old_value'] ?? null);
                $row['new_value'] = \App\Helpers\SecretSetting::forAudit($row['new_value'] ?? null);
            }
        }
        unset($row);
        return $rows;
    }
}
