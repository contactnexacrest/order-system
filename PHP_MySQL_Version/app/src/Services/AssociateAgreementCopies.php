<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Helpers\Dates;

/**
 * D-475 (owner 4 Dec 2026: "approve agreement mockups, active after both sign, sign every page"; mockups
 * docs/mockups/2026-12-04-agreement-flow 1–3): every copy of an associate's agreement in one list for staff —
 * the generated copies, his signed uploads and the copy signed by both — with which one is ACTIVE and whether he
 * can see it, and the five-step bar. The agreement wording does not change. Node twin: services/associateAgreementCopies.js.
 */
final class AssociateAgreementCopies
{
    /** @return list<array<string,mixed>> generated copies, newest first */
    public static function generated(int $associateId): array
    {
        $stmt = Database::connection()->prepare('SELECT d.*, u.name AS by_name FROM associate_agreement_documents d LEFT JOIN users u ON u.id = d.generated_by
            WHERE d.associate_id = :a ORDER BY d.id DESC');
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }

    /** @return array<string,mixed>|null the copy signed by both (associates.agreement_file_id) */
    public static function final(array $a): ?array
    {
        if (empty($a['agreement_file_id'])) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT f.id, f.uploaded_at, u.name AS by_name FROM file_store f LEFT JOIN users u ON u.id = f.uploaded_by WHERE f.id = :id');
        $stmt->execute(['id' => (int) $a['agreement_file_id']]);
        $row = $stmt->fetch();
        return $row === false ? ['id' => (int) $a['agreement_file_id'], 'uploaded_at' => null, 'by_name' => null] : $row;
    }

    /**
     * @param list<array<string,mixed>> $documents the associate's documents (AssociateDocumentRepository::forAssociate)
     * @return array{rows: list<array<string,mixed>>, steps: list<array{label:string,detail:string,state:string}>, waiting: bool}
     */
    public static function forStaff(array $a, array $documents): array
    {
        $id = (int) $a['id'];
        $final = self::final($a);
        $gen = self::generated($id);
        $uploads = array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'agreement'));
        $status = AssociateKyc::agreementStatus($a, $documents)['status'];
        $latestUpload = null;
        foreach ($uploads as $u) {
            if ($u['status'] !== 'removed') {
                $latestUpload = $u;
                break;
            }
        }
        $latestSent = null;
        foreach ($gen as $g) {
            if (!empty($g['sent_to_portal_at']) && !empty($g['file_id'])) {
                $latestSent = $g;
                break;
            }
        }
        $d = static fn ($v): string => $v ? Dates::short(substr((string) $v, 0, 10)) : '—';

        $rows = [];
        if ($final !== null) {
            $rows[] = ['copy' => 'Signed by both parties', 'number' => (string) ($latestSent['agreement_no'] ?? ($gen[0]['agreement_no'] ?? '—')), 'added' => $d($final['uploaded_at']), 'by' => (string) ($final['by_name'] ?? '—'),
                'status' => 'Final copy', 'active' => true, 'sees' => 'yes — his copy to keep', 'download' => '/associates/' . $id . '/agreement', 'make_available' => null];
        }
        foreach ($uploads as $u) {
            $st = (string) $u['status'];
            $isActive = $final === null && $latestUpload !== null && (int) $u['id'] === (int) $latestUpload['id'] && $st === 'received';
            $rows[] = ['copy' => 'Signed by him', 'number' => (string) ($latestSent['agreement_no'] ?? '—'), 'added' => $d($u['created_at'] ?? null), 'by' => (string) $a['name'],
                'status' => $st === 'received' && $latestUpload !== null && (int) $u['id'] !== (int) $latestUpload['id'] ? 'Replaced by his newer upload' : ['received' => "Waiting for NexaCrest's signature", 'accepted' => 'Accepted — signed by both uploaded', 'rejected' => 'Sent back: ' . (string) ($u['review_reason'] ?? ''), 'removed' => 'Removed by him'][$st] ?? $st,
                'active' => $isActive, 'sees' => $final === null && $latestUpload !== null && (int) $u['id'] === (int) $latestUpload['id'] ? 'yes — his upload' : 'hidden from him',
                'download' => '/associates/' . $id . '/documents/' . (int) $u['id'], 'make_available' => null];
        }
        foreach ($gen as $g) {
            $sent = !empty($g['sent_to_portal_at']);
            $isTheSent = $latestSent !== null && (int) $g['id'] === (int) $latestSent['id'];
            $shownToSign = $isTheSent && in_array($status, ['to_sign', 'rejected'], true);
            $rows[] = ['copy' => 'Generated — ' . ($g['kind'] === 'addendum' ? 'Addendum, ' : '') . ($g['signature'] === 'wet' ? 'wet ink' : 'seal and signature images') . ', ' . strtoupper((string) $g['file_format']),
                'number' => (string) $g['agreement_no'], 'added' => $d($g['generated_at']), 'by' => (string) ($g['by_name'] ?? '—'),
                'status' => $sent ? ($shownToSign ? 'Made available ' . $d($g['sent_to_portal_at']) . ' — to sign' : ($isTheSent ? 'Replaced by his signed copy' : 'Made available ' . $d($g['sent_to_portal_at']) . ' — replaced by a later copy'))
                    : (empty($g['file_id']) ? 'Downloaded only (no copy kept)' : 'Not made available'),
                'active' => $final === null && $latestUpload === null && $shownToSign,
                'sees' => $shownToSign ? 'yes — to sign' : ($sent ? 'hidden from him' : 'never shown'),
                'download' => !empty($g['file_id']) ? '/associates/' . $id . '/agreement-documents/' . (int) $g['id'] . '/download' : null,
                'make_available' => !empty($g['file_id']) && !$sent && $status !== 'accepted' && $status !== 'pending' ? '/associates/' . $id . '/agreement-documents/' . (int) $g['id'] . '/make-available' : null];
        }

        $state = static fn (bool $done, bool $current): string => $done ? 'd' : ($current ? 'c' : '');
        $hasGen = $gen !== [];
        $hasSent = $latestSent !== null;
        $hasUpload = $latestUpload !== null && $latestUpload['status'] !== 'rejected';
        $steps = [
            ['label' => '1 · Generated', 'detail' => $hasGen ? $d($gen[0]['generated_at']) . ' · ' . (string) ($gen[0]['by_name'] ?? '') : 'not yet', 'state' => $state($hasGen || $final !== null, !$hasGen && $final === null)],
            ['label' => '2 · Made available to him', 'detail' => $hasSent ? $d($latestSent['sent_to_portal_at']) . ' · e-mailed' : 'not yet', 'state' => $state($hasSent || $final !== null, $hasGen && !$hasSent && $final === null)],
            ['label' => '3 · Signed by him', 'detail' => $hasUpload ? 'uploaded ' . $d($latestUpload['created_at'] ?? null) : ($status === 'rejected' ? 'sent back — waiting for him' : 'waiting for him'), 'state' => $state($hasUpload || $final !== null, $hasSent && !$hasUpload && $final === null)],
            ['label' => '4 · Signed by NexaCrest', 'detail' => $final !== null ? 'uploaded ' . $d($final['uploaded_at']) : ($status === 'pending' ? 'waiting for you — download, sign, upload' : 'after he signs'), 'state' => $state($final !== null, $status === 'pending' && $final === null)],
            ['label' => '5 · Done', 'detail' => ($a['status'] ?? '') === 'active' ? 'he is Active' : 'he becomes Active', 'state' => $state($final !== null && ($a['status'] ?? '') === 'active', false)],
        ];
        return ['rows' => $rows, 'steps' => $steps, 'waiting' => $status === 'pending' && $final === null, 'upload' => $latestUpload];
    }
}
