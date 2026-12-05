<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\ReasonValidator;
use App\Helpers\View;
use App\Repositories\AdminOverrideRepository;
use App\Repositories\AuditLogRepository;
use App\Services\AuthService;

/** Spec Section 13 — see AdminOverrideRepository's docblock for exact scope. */
final class AdminOverrideController
{
    public function index(array $params): void
    {
        $tcClauses = AdminOverrideRepository::tcClauses();
        $byGroup = ['standard' => [], 'legal_terms' => [], 'definitions' => []];
        foreach ($tcClauses as $c) {
            $byGroup[$c['clause_group'] ?? 'standard'][] = $c;
        }

        $documentTypes = AdminOverrideRepository::documentTypes();

        View::render('admin_overrides/index', [
            'documentTypes' => $documentTypes,
            // Legal Terms is a buyer-facing section (never shown on an
            // internal-only or procurement document like SUPPO/STAGEGATE),
            // so the per-document-type toggle only offers the document
            // types it can actually appear on.
            'customerFacingDocumentTypes' => array_values(array_filter(
                $documentTypes,
                static fn(array $dt): bool => $dt['category'] === 'customer_facing'
            )),
            'tcClausesStandard' => $byGroup['standard'],
            'tcClausesLegalTerms' => $byGroup['legal_terms'],
            'tcClausesDefinitions' => $byGroup['definitions'],
            'paymentPresets' => AdminOverrideRepository::paymentPresets(),
            // Settings audit s3 (5 Dec 2026): the Payment presets tab links to Lists › Payment presets
            // only for people who can open it (that page's own gate).
            'canManagePresets' => (static function (): bool {
                $u = AuthService::currentUser();
                return $u !== null && \App\Services\PermissionService::can((int) $u['id'], $u['role_id'] !== null ? (int) $u['role_id'] : null, 'manage_payment_presets');
            })(),
        ], 'layout/base');
    }

    public function updateDocumentTypes(array $params): void
    {
        $user = AuthService::currentUser();
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $rows = AdminOverrideRepository::documentTypes();
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }

        $toApply = [];
        foreach (($_POST['ref_format'] ?? []) as $id => $newRefFormat) {
            $id = (int) $id;
            if (!isset($byId[$id])) {
                continue;
            }
            $newRefFormat = trim((string) $newRefFormat) ?: null;
            $newMinReviewers = max(0, (int) ($_POST['min_reviewers'][$id] ?? $byId[$id]['min_reviewers_default']));
            if ($newRefFormat !== $byId[$id]['ref_format'] || $newMinReviewers !== (int) $byId[$id]['min_reviewers_default']) {
                $toApply[$id] = ['old_ref' => $byId[$id]['ref_format'], 'new_ref' => $newRefFormat, 'old_min' => (int) $byId[$id]['min_reviewers_default'], 'new_min' => $newMinReviewers, 'code' => $byId[$id]['code']];
            }
        }

        if (empty($toApply)) {
            Flash::set('success', 'No changes were made.');
            header('Location: /admin/overrides');
            return;
        }
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header('Location: /admin/overrides');
            return;
        }

        foreach ($toApply as $id => $c) {
            AdminOverrideRepository::updateDocumentTypeRefFormat($id, $c['new_ref'], $c['new_min']);
            if ($c['old_ref'] !== $c['new_ref']) {
                AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'document_types', $id, 'ref_format', $c['old_ref'], $c['new_ref'], $reason);
            }
            if ($c['old_min'] !== $c['new_min']) {
                AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'document_types', $id, 'min_reviewers_default', (string) $c['old_min'], (string) $c['new_min'], $reason);
            }
        }
        Flash::set('success', count($toApply) . ' document type(s) updated.');
        header('Location: /admin/overrides');
    }

    public function updateTcClauses(array $params): void
    {
        $user = AuthService::currentUser();
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $unlockedRaw = $_POST['unlocked_clause'] ?? []; // { [id]: '1' }
        $unlockedIds = [];
        foreach ($unlockedRaw as $k => $v) {
            if ($v === '1') {
                $unlockedIds[(int) $k] = true;
            }
        }
        $rows = AdminOverrideRepository::tcClauses();
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }

        $toApply = [];
        foreach (($_POST['clause_text'] ?? []) as $id => $newText) {
            $id = (int) $id;
            if (!isset($byId[$id])) {
                continue;
            }
            $newTitle = trim((string) ($_POST['clause_title'][$id] ?? $byId[$id]['clause_title']));
            $newText = trim((string) $newText);
            if ($newTitle !== $byId[$id]['clause_title'] || $newText !== $byId[$id]['clause_text']) {
                $toApply[$id] = ['old_title' => $byId[$id]['clause_title'], 'new_title' => $newTitle, 'old_text' => $byId[$id]['clause_text'], 'new_text' => $newText];
            }
        }

        // 90-item backlog "per-doc-type Legal Terms toggle": which
        // document types a Legal Terms clause is linked to
        // (tc_clause_documents) used to be fixed at whatever seed.sql
        // originally set, with no admin-facing way to change it — the
        // view's own "Printed on QT/PI/OC/..." text was accurate but
        // static. Only clauses the form actually submitted a
        // document_types[] field for are touched here (today, only
        // clause_group='legal_terms' rows get that checkbox grid in the
        // view), and only against the customer-facing document types the
        // view ever offers, so a tampered POST can't link a clause to an
        // internal-only/procurement document type the Legal Terms box
        // never even renders on.
        $allowedDocumentTypeIds = array_map(
            static fn(array $dt): int => (int) $dt['id'],
            array_filter(AdminOverrideRepository::documentTypes(), static fn(array $dt): bool => $dt['category'] === 'customer_facing')
        );
        $docTypeChanges = [];
        foreach (($_POST['document_types'] ?? []) as $id => $newIds) {
            $id = (int) $id;
            if (!isset($byId[$id])) {
                continue;
            }
            $newIds = array_values(array_unique(array_intersect(array_map('intval', (array) $newIds), $allowedDocumentTypeIds)));
            $oldIds = $byId[$id]['document_type_ids'];
            sort($newIds);
            sort($oldIds);
            if ($newIds !== $oldIds) {
                $docTypeChanges[$id] = ['old' => $byId[$id]['document_type_ids'], 'new' => $newIds];
            }
        }

        if (empty($toApply) && empty($docTypeChanges)) {
            Flash::set('success', 'No changes were made.');
            header('Location: /admin/overrides#tab-terms');
            return;
        }
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header('Location: /admin/overrides#tab-terms');
            return;
        }

        // Server-side enforcement of the unlock gesture — independent of
        // the client-side UI, which can be bypassed. A protected clause
        // changed without its unlock flag present fails the whole
        // submission (nothing partial is saved).
        $blockedProtected = [];
        foreach (array_unique(array_merge(array_keys($toApply), array_keys($docTypeChanges))) as $id) {
            if ($byId[$id]['is_protected'] && !isset($unlockedIds[$id])) {
                $blockedProtected[] = $id;
            }
        }
        if (!empty($blockedProtected)) {
            Flash::set('error', 'Protected clause(s) must be unlocked before editing (id ' . implode(', ', $blockedProtected) . ') — nothing was saved.');
            header('Location: /admin/overrides#tab-terms');
            return;
        }

        if (!empty($docTypeChanges)) {
            $codeById = [];
            foreach (AdminOverrideRepository::documentTypes() as $dt) {
                $codeById[(int) $dt['id']] = $dt['code'];
            }
            $codesOf = static fn(array $ids): string => implode(',', array_map(
                static fn(int $dtId): string => $codeById[$dtId] ?? (string) $dtId,
                $ids
            ));
            foreach ($docTypeChanges as $id => $c) {
                AdminOverrideRepository::setTcClauseDocumentTypes($id, $c['new']);
                AuditLogRepository::log(
                    (int) $user['id'],
                    'FIELD_EDIT',
                    'tc_clause_documents',
                    $id,
                    'document_type_ids',
                    $codesOf($c['old']),
                    $codesOf($c['new']),
                    $reason
                );
            }
        }

        foreach ($toApply as $id => $c) {
            AdminOverrideRepository::updateTcClause($id, $c['new_title'], $c['new_text'], (int) $user['id']);
            if ($byId[$id]['is_protected']) {
                AuditLogRepository::log((int) $user['id'], 'PROTECTED_FIELD_UNLOCKED', 'tc_clauses', $id, 'clause_text', null, null, $reason);
            }
            AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'tc_clauses', $id, 'clause_text', $c['old_text'], $c['new_text'], $reason);
            if ($c['old_title'] !== $c['new_title']) {
                AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'tc_clauses', $id, 'clause_title', $c['old_title'], $c['new_title'], $reason);
            }
        }
        Flash::set('success', count(array_unique(array_merge(array_keys($toApply), array_keys($docTypeChanges)))) . ' clause(s) updated.');
        header('Location: /admin/overrides#tab-terms');
    }

    public function updatePaymentPresets(array $params): void
    {
        $user = AuthService::currentUser();
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $unlockedRaw = $_POST['unlocked_preset'] ?? []; // { [id]: '1' }
        $unlockedIds = [];
        foreach ($unlockedRaw as $k => $v) {
            if ($v === '1') {
                $unlockedIds[(int) $k] = true;
            }
        }
        $rows = AdminOverrideRepository::paymentPresets();
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }

        $toApply = [];
        foreach (($_POST['advance_pct'] ?? []) as $id => $advancePct) {
            $id = (int) $id;
            if (!isset($byId[$id])) {
                continue;
            }
            $new = [
                'advance_pct' => (float) $advancePct,
                'advance_trigger_text' => trim((string) ($_POST['advance_trigger_text'][$id] ?? '')),
                'balance_pct' => (float) ($_POST['balance_pct'][$id] ?? 0),
                'balance_trigger_option' => in_array($_POST['balance_trigger_option'][$id] ?? '', ['A_BEFORE_SHIPMENT', 'B_AGAINST_BL'], true)
                    ? $_POST['balance_trigger_option'][$id] : $byId[$id]['balance_trigger_option'],
                'balance_days' => (int) ($_POST['balance_days'][$id] ?? 0),
            ];
            $old = $byId[$id];
            $changedFields = [];
            foreach ($new as $field => $value) {
                $oldValue = $field === 'advance_pct' || $field === 'balance_pct' ? (float) $old[$field] : $old[$field];
                if ($field === 'balance_days') {
                    $oldValue = (int) $old[$field];
                }
                if ($oldValue !== $value) {
                    $changedFields[$field] = ['old' => $oldValue, 'new' => $value];
                }
            }
            if ($changedFields) {
                $toApply[$id] = ['new' => $new, 'changed' => $changedFields];
            }
        }

        if (empty($toApply)) {
            Flash::set('success', 'No changes were made.');
            header('Location: /admin/overrides#tab-payment-presets');
            return;
        }
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header('Location: /admin/overrides#tab-payment-presets');
            return;
        }

        $blockedProtected = [];
        foreach ($toApply as $id => $c) {
            if ($byId[$id]['is_protected'] && !isset($unlockedIds[$id])) {
                $blockedProtected[] = $id;
            }
        }
        if (!empty($blockedProtected)) {
            Flash::set('error', 'Protected preset(s) must be unlocked before editing (id ' . implode(', ', $blockedProtected) . ') — nothing was saved.');
            header('Location: /admin/overrides#tab-payment-presets');
            return;
        }

        foreach ($toApply as $id => $c) {
            AdminOverrideRepository::updatePaymentPreset(
                $id,
                $c['new']['advance_pct'],
                $c['new']['advance_trigger_text'],
                $c['new']['balance_pct'],
                $c['new']['balance_trigger_option'],
                $c['new']['balance_days']
            );
            if ($byId[$id]['is_protected']) {
                AuditLogRepository::log((int) $user['id'], 'PROTECTED_FIELD_UNLOCKED', 'payment_presets', $id, null, null, null, $reason);
            }
            foreach ($c['changed'] as $field => $vals) {
                AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'payment_presets', $id, $field, (string) $vals['old'], (string) $vals['new'], $reason);
            }
        }
        Flash::set('success', count($toApply) . ' payment preset(s) updated.');
        header('Location: /admin/overrides#tab-payment-presets');
    }
}
