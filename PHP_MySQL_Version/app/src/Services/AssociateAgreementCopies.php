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

    /** @return array<string,mixed>|null the current copy signed by both (associates.agreement_file_id) */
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

    /** D-476: every copy signed by both (current, replaced, earlier agreements), newest first. @return list<array<string,mixed>> */
    public static function finals(int $associateId): array
    {
        $stmt = Database::connection()->prepare('SELECT x.*, u.name AS by_name, r.name AS replaced_by_name FROM associate_agreement_finals x
            LEFT JOIN users u ON u.id = x.uploaded_by LEFT JOIN users r ON r.id = x.replaced_by WHERE x.associate_id = :a ORDER BY x.id DESC');
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }

    /**
     * @param list<array<string,mixed>> $documents the associate's documents (AssociateDocumentRepository::forAssociate)
     * @return array{rows: list<array<string,mixed>>, steps: list<array{label:string,detail:string,state:string}>, waiting: bool, upload: ?array, final: ?array, round: bool}
     */
    public static function forStaff(array $a, array $documents): array
    {
        $id = (int) $a['id'];
        $final = self::final($a);
        $finals = self::finals($id);
        $gen = self::generated($id);
        $uploads = array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'agreement'));
        $st = AssociateKyc::agreementStatus($a, $documents);
        $status = $st['status'];
        $round = $final !== null && $status !== 'accepted'; // D-476: a later agreement is being signed; he stays Active
        $roundDoc = in_array($status, ['pending', 'rejected'], true) ? $st['doc'] : null;
        $latestSent = $st['sent'];
        $d = static fn ($v): string => $v ? Dates::short(substr((string) $v, 0, 10)) : '—';

        $rows = [];
        $listed = false;
        foreach ($finals as $f) {
            $isCurrent = $final !== null && (int) $f['file_id'] === (int) $final['id'] && empty($f['replaced_at']);
            $listed = $listed || $isCurrent;
            $rows[] = ['copy' => 'Signed by both parties', 'number' => (string) ($f['agreement_no'] ?? '—'), 'added' => $d($f['uploaded_at']), 'at' => (string) ($f['uploaded_at'] ?? ''), 'by' => (string) ($f['by_name'] ?? '—'),
                'status' => !empty($f['replaced_at']) ? 'Replaced ' . $d($f['replaced_at']) . ' by ' . (string) ($f['replaced_by_name'] ?? '—') . ': ' . (string) $f['replaced_reason']
                    : ($isCurrent ? ($round ? 'Current agreement — a later one is being signed' : 'Final copy') : 'Earlier agreement'),
                'active' => $isCurrent && !$round, 'sees' => $isCurrent ? 'yes — their current agreement' : 'hidden from the associate',
                'download' => $isCurrent ? '/associates/' . $id . '/agreement' : '/associates/' . $id . '/agreement-finals/' . (int) $f['id'] . '/download', 'make_available' => null];
        }
        if ($final !== null && !$listed) { // a copy from before D-476
            $rows[] = ['copy' => 'Signed by both parties', 'number' => (string) ($latestSent['agreement_no'] ?? ($gen[0]['agreement_no'] ?? '—')), 'added' => $d($final['uploaded_at']), 'at' => (string) ($final['uploaded_at'] ?? ''), 'by' => (string) ($final['by_name'] ?? '—'),
                'status' => $round ? 'Current agreement — a later one is being signed' : 'Final copy', 'active' => !$round, 'sees' => 'yes — their current agreement', 'download' => '/associates/' . $id . '/agreement', 'make_available' => null];
        }
        foreach ($uploads as $u) {
            $us = (string) $u['status'];
            $isRound = $roundDoc !== null && (int) $u['id'] === (int) $roundDoc['id'];
            $rows[] = ['copy' => 'Signed by the associate', 'number' => (string) ($latestSent['agreement_no'] ?? '—'), 'added' => $d($u['created_at'] ?? null), 'at' => (string) ($u['created_at'] ?? ''), 'by' => (string) $a['name'],
                'status' => $us === 'received' && !$isRound ? 'Replaced by their newer upload' : (['received' => "Waiting for NexaCrest's signature", 'accepted' => 'Accepted — signed by both uploaded', 'rejected' => 'Sent back: ' . (string) ($u['review_reason'] ?? '')][$us] ?? $us),
                'active' => $isRound && $status === 'pending', 'sees' => $isRound ? 'yes — their upload' : 'hidden from the associate',
                'download' => '/associates/' . $id . '/documents/' . (int) $u['id'], 'make_available' => null];
        }
        foreach ($gen as $g) {
            $sent = !empty($g['sent_to_portal_at']);
            $isTheSent = $latestSent !== null && (int) $g['id'] === (int) $latestSent['id'];
            $shownToSign = $isTheSent && in_array($status, ['to_sign', 'rejected'], true);
            $rows[] = ['copy' => 'Generated — ' . ($g['kind'] === 'addendum' ? 'Addendum, ' : '') . ($g['signature'] === 'wet' ? 'wet ink' : 'seal and signature images') . ', ' . strtoupper((string) $g['file_format']),
                'number' => (string) $g['agreement_no'], 'added' => $d($g['generated_at']), 'at' => (string) ($g['generated_at'] ?? ''), 'by' => (string) ($g['by_name'] ?? '—'),
                'status' => $sent ? ($shownToSign ? 'Made available ' . $d($g['sent_to_portal_at']) . ' — to sign' : ($isTheSent ? 'Replaced by their signed copy' : 'Made available ' . $d($g['sent_to_portal_at']) . ' — replaced by a later copy'))
                    : (empty($g['file_id']) ? 'Downloaded only (no copy kept)' : 'Not made available'),
                'active' => $shownToSign && $status === 'to_sign',
                'sees' => $shownToSign ? 'yes — to sign' : ($sent ? 'hidden from the associate' : 'never shown'),
                'download' => !empty($g['file_id']) ? '/associates/' . $id . '/agreement-documents/' . (int) $g['id'] . '/download' : null,
                'make_available' => !empty($g['file_id']) && !$sent && $status !== 'pending' ? '/associates/' . $id . '/agreement-documents/' . (int) $g['id'] . '/make-available' : null];
        }

        // Owner 5 Dec 2026 ("newly generated document seems buried"): the ACTIVE copy on top, then every other copy
        // newest first, whatever its kind (before: grouped by kind, so a new generated copy sat under older rows).
        usort($rows, static fn (array $x, array $y): int => [(int) !$x['active'], $y['at']] <=> [(int) !$y['active'], $x['at']]);

        // The five steps are for the agreement being signed now (a later round restarts them).
        $stepFinal = $round ? null : $final;
        $state = static fn (bool $done, bool $current): string => $done ? 'd' : ($current ? 'c' : '');
        $hasGen = $gen !== [];
        $hasUpload = $status === 'pending' || ($stepFinal !== null);
        $steps = [
            ['label' => '1 · Generated', 'detail' => $hasGen ? $d($gen[0]['generated_at']) . ' · ' . (string) ($gen[0]['by_name'] ?? '') : 'not yet', 'state' => $state($hasGen || $stepFinal !== null, !$hasGen && $stepFinal === null)],
            ['label' => '2 · Made available to the associate', 'detail' => $latestSent !== null ? $d($latestSent['sent_to_portal_at']) . ' · e-mailed' : 'not yet', 'state' => $state($latestSent !== null || $stepFinal !== null, $hasGen && $latestSent === null && $stepFinal === null)],
            ['label' => '3 · Signed by the associate', 'detail' => $status === 'pending' ? 'uploaded ' . $d($roundDoc['created_at'] ?? null) : ($stepFinal !== null ? 'done' : ($status === 'rejected' ? 'sent back — waiting for the associate' : 'waiting for the associate')), 'state' => $state($hasUpload, in_array($status, ['to_sign', 'rejected'], true))],
            ['label' => '4 · Signed by NexaCrest', 'detail' => $stepFinal !== null ? 'uploaded ' . $d($stepFinal['uploaded_at']) : ($status === 'pending' ? 'waiting for you — download, sign, upload' : 'after the associate signs'), 'state' => $state($stepFinal !== null, $status === 'pending')],
            ['label' => '5 · Done', 'detail' => ($a['status'] ?? '') === 'active' ? 'the associate is Active' : 'the associate becomes Active', 'state' => $state($stepFinal !== null && ($a['status'] ?? '') === 'active', false)],
        ];
        // D-477: nothing he can sign is shown and no kept copy can be made available — the box says what to do.
        $noneToSend = $status !== 'pending' && array_filter($rows, static fn (array $r): bool => $r['make_available'] !== null || str_starts_with((string) $r['sees'], 'yes')) === [];
        $notKept = array_filter($rows, static fn (array $r): bool => $r['download'] === null) !== [];
        return ['rows' => $rows, 'steps' => $steps, 'waiting' => $status === 'pending', 'upload' => $roundDoc, 'final' => $final, 'round' => $round, 'none_to_send' => $noneToSend, 'not_kept' => $notKept];
    }
}
