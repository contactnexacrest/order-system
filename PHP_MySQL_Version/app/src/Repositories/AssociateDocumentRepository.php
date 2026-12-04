<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;

/** Owner decision 1 Nov 2026: an associate's KYC, invoices and tax papers (AS-13). */
final class AssociateDocumentRepository
{
    public const KINDS = [
        'pan' => 'PAN card', 'aadhaar' => 'Aadhaar card', 'identity' => 'ID document', 'bank_proof' => 'Bank proof (cancelled cheque / statement)', 'agreement' => 'Signed agreement', 'address' => 'Address proof', 'gst' => 'GST certificate',
        'company' => 'Company registration', 'tax_residency' => 'Tax residency certificate', 'form_10f' => 'Form 10F',
        'no_pe' => 'No-PE declaration (no fixed place of business in India)', 'invoice' => 'Commission invoice', 'form_16a' => 'Form 16A (TDS certificate)',
        'form_15ca' => 'Form 15CA', 'form_15cb' => 'Form 15CB', 'other' => 'Other',
        'video_kyc' => 'Video KYC (recorded video)', // D-417: a live call's recording (staff only); D-456: the video the associate recorded
    ];
    /** D-417: kinds only staff see when NexaCrest uploaded them (the live call's recording); D-456: the associate sees his own recorded video. */
    public const STAFF_ONLY_KINDS = ['video_kyc'];
    /** What an associate may upload themselves; the rest come from Accounts. */
    public const ASSOCIATE_KINDS = ['pan', 'aadhaar', 'identity', 'bank_proof', 'agreement', 'address', 'gst', 'company', 'tax_residency', 'form_10f', 'no_pe', 'invoice', 'video_kyc', 'other'];

    /** Owner 4 Dec 2026: kinds only for an associate based in India, and only for one based abroad. */
    public const INDIA_ONLY_KINDS = ['pan', 'aadhaar', 'gst', 'form_16a'];
    public const ABROAD_ONLY_KINDS = ['tax_residency', 'form_10f', 'no_pe', 'form_15ca', 'form_15cb'];

    /**
     * The kinds offered for upload: the associate's own list (no invoice — that goes with a payout) or every kind for staff,
     * without the Indian papers (PAN, Aadhaar, GST, Form 16A) for an associate based abroad and without the non-resident
     * papers (tax residency, Form 10F, No-PE, Form 15CA/15CB) for one based in India.
     *
     * @return list<string>
     */
    public static function uploadKinds(?string $basedIn, bool $staff = false): array
    {
        $kinds = $staff ? array_keys(self::KINDS) : array_values(array_filter(self::ASSOCIATE_KINDS, static fn (string $k): bool => $k !== 'invoice'));
        $drop = $basedIn === 'abroad' ? self::INDIA_ONLY_KINDS : ($basedIn === 'india' ? self::ABROAD_ONLY_KINDS : []);
        return array_values(array_filter($kinds, static fn (string $k): bool => !in_array($k, $drop, true)));
    }

    /** D-417 / D-456: true when the associate may see the document in his portal (not a staff upload of a staff-only kind). */
    public static function visibleToAssociate(array $d): bool
    {
        return (string) $d['status'] !== 'removed'
            && (!in_array((string) $d['kind'], self::STAFF_ONLY_KINDS, true) || (int) ($d['uploaded_by_associate'] ?? 0) === 1);
    }

    /** D-458 (owner 4 Dec 2026): the associate may remove his own upload while it is still Pending (not an invoice). */
    public static function removableByAssociate(array $d): bool
    {
        return (int) ($d['uploaded_by_associate'] ?? 0) === 1 && (string) $d['status'] === 'received' && (string) $d['kind'] !== 'invoice';
    }

    /** D-458: marks his Pending upload removed (the file is kept, D-260). True when it was removed. */
    public static function removeByAssociate(int $docId, int $associateId): bool
    {
        $stmt = Database::connection()->prepare("UPDATE associate_documents SET status = 'removed', removed_at = NOW()
            WHERE id = :id AND associate_id = :a AND uploaded_by_associate = 1 AND status = 'received' AND kind <> 'invoice'");
        $stmt->execute(['id' => $docId, 'a' => $associateId]);
        return $stmt->rowCount() === 1;
    }

    /** @param ?string $idDocType D-290: the ID document's type (kind 'identity') — AssociateKyc::ID_DOC_TYPES */
    public static function add(int $associateId, string $kind, int $fileId, ?int $payoutId, ?string $reference, bool $byAssociate, ?int $userId, ?string $idDocType = null): int
    {
        $pdo = Database::connection();
        $pdo->prepare('INSERT INTO associate_documents (associate_id, kind, payout_id, file_id, reference, uploaded_by_associate, uploaded_by_user, id_doc_type)
                       VALUES (:a, :k, :p, :f, :r, :ba, :u, :t)')
            ->execute(['a' => $associateId, 'k' => $kind, 'p' => $payoutId, 'f' => $fileId, 'r' => $reference, 'ba' => $byAssociate ? 1 : 0, 'u' => $userId, 't' => $idDocType]);
        return (int) $pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public static function forAssociate(int $associateId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT d.*, f.original_filename, u.name AS reviewed_by_name FROM associate_documents d JOIN file_store f ON f.id = d.file_id
               LEFT JOIN users u ON u.id = d.reviewed_by WHERE d.associate_id = :a AND d.status <> \'removed\' ORDER BY d.id DESC'
        );
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT d.*, f.original_filename, f.server_path, f.mime_type FROM associate_documents d JOIN file_store f ON f.id = d.file_id WHERE d.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public static function invoiceForPayout(int $payoutId): ?array
    {
        $stmt = Database::connection()->prepare("SELECT * FROM associate_documents WHERE payout_id = :p AND kind = 'invoice' ORDER BY id DESC LIMIT 1");
        $stmt->execute(['p' => $payoutId]);
        return $stmt->fetch() ?: null;
    }
}
