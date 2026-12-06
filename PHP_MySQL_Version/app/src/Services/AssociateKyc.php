<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\AssociateDocumentRepository;

/**
 * Owner decisions 4 Nov 2026:
 * - D-251 (A4): every associate document carries its number / reference,
 *   checked per kind; for an Aadhaar card NexaCrest keeps ONLY the last
 *   4 digits ("XXXX XXXX 1234") — a full Aadhaar number is refused.
 * - D-252 (A3): the KYC checklist — the required documents, each Pending /
 *   Accepted / Rejected (reason), reviewed by staff. Commission cannot be
 *   marked paid until every required item is Accepted.
 * Owner decisions 11 Nov 2026 (D-290, points 6 and 7):
 * - the ID document's type is chosen (Passport / National ID card / Residence
 *   permit / Driving licence) and its number is 5–30 letters, digits, dashes,
 *   slashes or spaces (PAN and Aadhaar keep their exact formats);
 * - ID proof and Address proof are separate required items, in India and
 *   abroad. The same document may be uploaded under each; it is stored as two
 *   records whose file names the app sets ("ID proof — <name> — <date>",
 *   "Address proof — <name> — <date>"). There is no "use the same file" button.
 * - an associate accepted before the change has until address_proof_due_on
 *   (60 days) before payouts are held for a missing address proof.
 * Node twin: src/services/associateKyc.js.
 */
final class AssociateKyc
{
    /** Per-kind reference rule: [HTML pattern, placeholder, title shown when wrong]. */
    public const REFERENCE_RULES = [
        'pan' => ['[A-Za-z]{5}[0-9]{4}[A-Za-z]', 'e.g. ABCDE1234F', 'PAN: 5 letters, 4 digits, 1 letter, e.g. ABCDE1234F'],
        'aadhaar' => ['[0-9]{4}', 'last 4 digits only, e.g. 1234', 'Aadhaar: enter only the LAST 4 digits — NexaCrest does not keep the full number'],
        'identity' => ['[^<>]{1,40}', 'e.g. Z1234567, AB-12/345 or N.123#45', 'Document number: up to 40 characters — letters, digits, spaces and signs such as - / . # ( ) are fine (not < or >)'], // D-502
        'gst' => ['[0-9]{2}[A-Za-z0-9]{13}', 'e.g. 29ABCDE1234F1Z5', 'GSTIN: 15 characters, e.g. 29ABCDE1234F1Z5'],
        'video_kyc' => ['.{0,0}', 'leave empty — your code is added for you', 'Leave this empty: the code shown below is added for you'],
    ];
    public const OTHER_RULE = ['.{0,50}', 'e.g. certificate or account no.', 'Up to 50 characters'];

    /** D-290: the ID document's type, chosen by the associate (kind 'identity'). */
    public const ID_DOC_TYPES = ['passport' => 'Passport', 'national_id' => 'National ID card', 'residence_permit' => 'Residence permit', 'driving_licence' => 'Driving licence'];

    /** D-290: the kinds that are an ID proof; an address proof is kind 'address'. */
    public const ID_KINDS = ['aadhaar', 'identity'];

    /** D-290: days an associate accepted before the change has to add an address proof before payouts are held. */
    public const ADDRESS_PROOF_GRACE_DAYS = 60;

    /**
     * D-290: the file name the app gives an ID or address proof: "ID proof — <name> — 11 Nov 2026.pdf".
     * Null for the other kinds (they keep the uploaded name).
     */
    public static function appFileName(string $kind, string $associateName, string $uploadedName, ?string $date = null): ?string
    {
        $label = in_array($kind, self::ID_KINDS, true) ? 'ID proof' : ($kind === 'address' ? 'Address proof' : ($kind === 'video_kyc' ? 'Video KYC' : null)); // D-417: the call recording
        if ($label === null) {
            return null;
        }
        $ext = strtolower((string) pathinfo($uploadedName, PATHINFO_EXTENSION));
        $name = trim((string) preg_replace('/[^\p{L}\p{N} .\-]+/u', ' ', $associateName));
        $name = trim((string) preg_replace('/\s+/', ' ', $name)) ?: 'Associate';
        return $label . ' — ' . $name . ' — ' . \App\Helpers\Dates::short($date ?? date('Y-m-d')) . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     * D-251 + D-290: the checks of one uploaded document — its number per kind (an ID document's
     * number is required, with its type).
     * @return array{0: ?string, 1: ?string, 2: ?string} [reference, ID document type, error]
     */
    public static function checkUpload(string $kind, string $reference, string $idDocType): array
    {
        [$ref, $error] = self::normaliseReference($kind, $reference);
        if ($error !== null) {
            return [null, null, $error];
        }
        [$type, $error] = self::idDocType($kind, trim($idDocType));
        if ($error !== null) {
            return [null, null, $error];
        }
        // Owner 4 Dec 2026 (changes D-290): the number may be left empty — NexaCrest adds it from the document ("Add number").
        return [$ref, $type, null];
    }

    /** Owner 4 Dec 2026: kinds whose number staff may not correct here — bank and payment papers, and the video's code. */
    public const REFERENCE_LOCKED_KINDS = ['bank_proof', 'invoice', 'form_16a', 'form_15ca', 'form_15cb', 'video_kyc'];

    /**
     * Owner 4 Dec 2026: staff correct (or add) the number / reference — and the ID type — of an associate's document, e.g.
     * when he uploaded the ID without its number and the agreement needs it. Same checks as an upload; audited.
     * @return ?string an error, or null when saved
     */
    public static function correctReference(array $a, int $docId, string $reference, string $idDocType, int $userId): ?string
    {
        $doc = AssociateDocumentRepository::find($docId);
        if ($doc === null || (int) $doc['associate_id'] !== (int) $a['id'] || (string) $doc['status'] === 'removed') {
            return 'Document not found.';
        }
        if (in_array((string) $doc['kind'], self::REFERENCE_LOCKED_KINDS, true)) {
            return 'The number of a bank or payment document cannot be changed here.';
        }
        [$ref, $type, $error] = self::checkUpload((string) $doc['kind'], $reference, $idDocType);
        if ($error !== null) {
            return $error;
        }
        $before = trim(((string) ($doc['id_doc_type'] ?? '')) . ' ' . (string) ($doc['reference'] ?? ''));
        $after = trim(((string) ($type ?? '')) . ' ' . (string) ($ref ?? ''));
        if ($before === $after) {
            return 'Nothing changed.';
        }
        Database::connection()->prepare('UPDATE associate_documents SET reference = :r, id_doc_type = :t WHERE id = :id')
            ->execute(['r' => $ref, 't' => $type ?? $doc['id_doc_type'], 'id' => $docId]);
        \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_DOCUMENT_REFERENCE_CHANGED', 'associate_documents', $docId, 'reference', $before, $after,
            'Corrected by staff: ' . (AssociateDocumentRepository::KINDS[$doc['kind']] ?? $doc['kind']));
        return null;
    }

    /** D-290: the ID document type posted with an identity document, or an error. @return array{0: ?string, 1: ?string} */
    public static function idDocType(string $kind, string $posted): array
    {
        if ($kind !== 'identity') {
            return [null, null];
        }
        return isset(self::ID_DOC_TYPES[$posted]) ? [$posted, null] : [null, 'Choose the type of ID document: Passport, National ID card, Residence permit or Driving licence.'];
    }

    /**
     * The reference to store for a document kind, or an error. Empty stays empty.
     * @return array{0: ?string, 1: ?string} [value, error]
     */
    public static function normaliseReference(string $kind, string $reference): array
    {
        $r = trim($reference);
        if ($r === '') {
            return [null, null];
        }
        switch ($kind) {
            case 'pan':
                $v = strtoupper(preg_replace('/\s+/', '', $r) ?? '');
                return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $v) === 1 ? [$v, null] : [null, 'The PAN should look like ABCDE1234F (5 letters, 4 digits, 1 letter).'];
            case 'aadhaar':
                $digits = preg_replace('/\D/', '', $r) ?? '';
                if (strlen($digits) >= 12) {
                    return [null, 'Enter only the last 4 digits of the Aadhaar number — NexaCrest does not keep the full number.'];
                }
                return strlen($digits) === 4 && $digits === preg_replace('/[\sX]/i', '', $r) ? ['XXXX XXXX ' . $digits, null] : [null, 'Enter the last 4 digits of the Aadhaar number, e.g. 1234.'];
            case 'identity':
                // D-502 (owner 5 Dec 2026, confirmed twice; was D-290 5–30 letters, digits, - / and spaces): any letters, digits,
                // spaces and signs, up to 40 characters; only < and > are refused.
                $v = strtoupper(trim((string) preg_replace('/\s+/', ' ', $r)));
                return mb_strlen($v) <= 40 && preg_match('/[<>]/', $v) !== 1 ? [$v, null] : [null, 'The ID document number can be up to 40 characters — letters, digits, spaces and signs such as - / . # ( ) (not < or >).'];
            case 'gst':
                $v = strtoupper(preg_replace('/\s+/', '', $r) ?? '');
                return preg_match('/^[0-9]{2}[A-Z0-9]{13}$/', $v) === 1 ? [$v, null] : [null, 'The GSTIN should be 15 characters, e.g. 29ABCDE1234F1Z5.'];
            default:
                return mb_strlen($r) <= 50 ? [$r, null] : [null, 'The document number / reference can be up to 50 characters.'];
        }
    }

    /**
     * The required KYC items for an associate: India — PAN, ID proof (Aadhaar card or an ID
     * document), address proof, bank proof, signed agreement, GST certificate when they have a
     * GSTIN; abroad — ID proof (an ID document), address proof, bank proof, signed agreement.
     * D-290: ID proof and address proof are separate items everywhere.
     * @return list<array{key:string,label:string,kinds:list<string>}>
     */
    public static function requiredItems(array $a): array
    {
        $india = ($a['based_in'] ?? 'india') === 'india';
        // D-504 (owner 5 Dec 2026, "A"; changes D-459): 'stage' start = needed before his agreement (ID proof and address
        // proof, at registration); payout = needed before his first payout (PAN card, GST certificate, video KYC — and the
        // bank proof, which is outside this list, D-462).
        $items = [$india
            ? ['key' => 'id', 'label' => 'ID proof (Aadhaar card, passport or other ID document)', 'kinds' => ['aadhaar', 'identity'], 'stage' => 'start']
            : ['key' => 'id', 'label' => 'ID proof (passport, national ID card, residence permit or driving licence)', 'kinds' => ['identity'], 'stage' => 'start']];
        $items[] = ['key' => 'address', 'label' => 'Address proof', 'kinds' => ['address'], 'stage' => 'start'];
        if ($india) {
            $items[] = ['key' => 'pan', 'label' => 'PAN card', 'kinds' => ['pan'], 'stage' => 'payout'];
        }
        // D-462 (owner 4 Dec 2026): bank proof is not part of KYC — he may give bank details later; payouts wait for it (missingForPayout).
        // D-459 (owner 4 Dec 2026): the signed agreement is no longer a KYC item — it comes after KYC (agreementStatus()).
        if ($india && trim((string) ($a['gstin'] ?? '')) !== '') {
            $items[] = ['key' => 'gst', 'label' => 'GST certificate', 'kinds' => ['gst'], 'stage' => 'payout'];
        }
        // Owner decision D-417 (25 Nov 2026): a live video call in which the associate shows the ID proof and the
        // address proof clearly. Not a document: staff record that they saw it (date, who, note).
        $items[] = ['key' => 'video', 'label' => self::VIDEO_LABEL, 'kinds' => [], 'stage' => 'payout'];
        return $items;
    }

    /**
     * The checklist with each item's status: accepted (any accepted document of its kinds),
     * else the latest document's status (pending / rejected), else missing. The signed
     * agreement NexaCrest itself uploaded on the associate's record counts as accepted.
     * @return list<array<string,mixed>>
     */
    public static function checklist(array $a, ?array $documents = null): array
    {
        $documents ??= AssociateDocumentRepository::forAssociate((int) $a['id']);
        $out = [];
        foreach (self::requiredItems($a) as $item) {
            if ($item['key'] === 'video') { // D-417: a live call recorded by staff; D-456: or a video the associate recorded and uploaded
                $done = !empty($a['video_kyc_at']);
                $own = array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'video_kyc' && (int) ($d['uploaded_by_associate'] ?? 0) === 1));
                $latest = $own[0] ?? null; // newest first
                $status = $done || ($latest !== null && $latest['status'] === 'accepted') ? 'accepted' : ($latest === null ? 'missing' : ($latest['status'] === 'rejected' ? 'rejected' : 'pending'));
                $out[] = $item + ['status' => $status, 'status_label' => $status === 'accepted' ? 'Done' : ($status === 'missing' ? 'Not done yet' : null), 'doc' => $latest, 'by_nexacrest' => false,
                    'video' => $done ? ['on' => substr((string) $a['video_kyc_at'], 0, 10), 'by' => isset($a['video_kyc_by']) ? (int) $a['video_kyc_by'] : null, 'note' => (string) ($a['video_kyc_note'] ?? '')] : null];
                continue;
            }
            $docs = array_values(array_filter($documents, static fn (array $d): bool => in_array($d['kind'], $item['kinds'], true)));
            $accepted = array_values(array_filter($docs, static fn (array $d): bool => $d['status'] === 'accepted'));
            $latest = $docs[0] ?? null; // forAssociate is newest first
            if ($accepted !== []) {
                $status = 'accepted';
                $doc = $accepted[0];
            } elseif ($item['key'] === 'agreement' && !empty($a['agreement_file_id'])) {
                $status = 'accepted';
                $doc = null;
            } elseif ($latest !== null) {
                $status = $latest['status'] === 'rejected' ? 'rejected' : 'pending';
                $doc = $latest;
            } else {
                $status = 'missing';
                $doc = null;
            }
            $out[] = $item + ['status' => $status, 'doc' => $doc, 'by_nexacrest' => $item['key'] === 'agreement' && $doc === null && $status === 'accepted'];
        }
        return $out;
    }

    public const STATUS_LABELS = ['accepted' => 'Accepted', 'pending' => 'Pending — being checked', 'rejected' => 'Rejected', 'missing' => 'Not uploaded yet'];

    /** The labels of the required items not yet accepted, both stages (empty = full KYC complete). @return list<string> */
    public static function missing(array $a): array
    {
        return array_values(array_map(static fn (array $i): string => $i['label'], array_filter(self::checklist($a), static fn (array $i): bool => $i['status'] !== 'accepted')));
    }

    /** D-504: the typed details needed to start — his address, and in India his PAN (number, or a PAN card on file). */
    public const ADDRESS_LABEL = 'Your address';
    public const PAN_NUMBER_LABEL = 'Your PAN number';

    /**
     * D-504 (owner 5 Dec 2026): what is still needed before his agreement can be made available — the start items (ID proof,
     * address proof) not yet accepted, plus his address and (India) his PAN. Empty = he can be sent his agreement.
     * @return list<string>
     */
    public static function missingToStart(array $a, ?array $documents = null): array
    {
        $out = array_values(array_map(static fn (array $i): string => $i['label'],
            array_filter(self::checklist($a, $documents), static fn (array $i): bool => ($i['stage'] ?? 'start') === 'start' && $i['status'] !== 'accepted')));
        if (trim((string) ($a['address'] ?? '')) === '') {
            $out[] = self::ADDRESS_LABEL;
        }
        if (($a['based_in'] ?? 'india') === 'india' && trim((string) ($a['pan'] ?? '')) === ''
            && !AssociateAgreementFill::hasDocument((int) $a['id'], 'pan')) {
            $out[] = self::PAN_NUMBER_LABEL;
        }
        return $out;
    }

    /**
     * D-504 (owner 5 Dec 2026): true while he has not yet SENT what is needed to start — his address, (India) his PAN, an ID
     * proof and an address proof on file (being checked counts as sent; a rejected or removed one does not). Staff who
     * entered all of it for him make this false, so the registration page never shows.
     */
    public static function needsRegistration(array $a): bool
    {
        $id = (int) $a['id'];
        $has = static function (array $kinds) use ($id): bool {
            $in = implode(',', array_map(static fn (string $k): string => Database::connection()->quote($k), $kinds));
            $stmt = Database::connection()->prepare("SELECT 1 FROM associate_documents WHERE associate_id = :a AND kind IN ({$in}) AND status NOT IN ('rejected', 'removed') LIMIT 1");
            $stmt->execute(['a' => $id]);
            return $stmt->fetchColumn() !== false;
        };
        $india = ($a['based_in'] ?? 'india') === 'india';
        return trim((string) ($a['address'] ?? '')) === ''
            || ($india && trim((string) ($a['pan'] ?? '')) === '' && !$has(['pan']))
            || !$has($india ? ['aadhaar', 'identity'] : ['identity'])
            || !$has(['address']);
    }

    /** D-504: the before-payout items not yet accepted (PAN card, GST certificate, video KYC). @return list<string> */
    public static function missingBeforePayout(array $a, ?array $documents = null): array
    {
        return array_values(array_map(static fn (array $i): string => $i['label'],
            array_filter(self::checklist($a, $documents), static fn (array $i): bool => ($i['stage'] ?? 'start') === 'payout' && $i['status'] !== 'accepted')));
    }

    /**
     * D-290: what holds a payout on $on — the missing items, except the address proof while an
     * associate accepted before the change is still within their 60 days (address_proof_due_on).
     * @return list<string>
     */
    public static function missingForPayout(array $a, ?string $on = null): array
    {
        $on ??= date('Y-m-d');
        $grace = !empty($a['address_proof_due_on']) && $on <= substr((string) $a['address_proof_due_on'], 0, 10);
        $videoGrace = !empty($a['video_kyc_due_on']) && $on <= substr((string) $a['video_kyc_due_on'], 0, 10); // D-417
        $out = array_values(array_map(static fn (array $i): string => $i['label'], array_filter(self::checklist($a),
            static fn (array $i): bool => $i['status'] !== 'accepted' && !($grace && $i['key'] === 'address') && !($videoGrace && $i['key'] === 'video'))));
        if (!self::hasSignedAgreement($a)) { // D-459: still needed before any payout, now outside KYC; D-476: an open later round does not stop payouts
            $out[] = self::AGREEMENT_LABEL;
        }
        if (!self::bankProofAccepted($a)) { // D-462: bank details may come later, but before the first payout
            $out[] = self::BANK_PROOF_LABEL;
        }
        return $out;
    }

    /** D-462: bank proof is needed before the first payout (not for KYC or Active). */
    public const BANK_PROOF_LABEL = 'Bank proof (cancelled cheque or bank statement)';

    /** D-462: true when an accepted bank proof is on file. */
    public static function bankProofAccepted(array $a, ?array $documents = null): bool
    {
        $documents ??= AssociateDocumentRepository::forAssociate((int) $a['id']);
        return array_filter($documents, static fn (array $d): bool => $d['kind'] === 'bank_proof' && $d['status'] === 'accepted') !== [];
    }

    /** D-459: the label of the signed agreement (needed before Active and before any payout). */
    public const AGREEMENT_LABEL = 'Signed agreement';

    /**
     * D-459 (owner 4 Dec 2026): where the associate's agreement stands, after KYC —
     *  accepted (his signed copy accepted, or a signed agreement NexaCrest put on his record),
     *  pending (his signed copy is being checked), rejected (his signed copy was rejected — he uploads it again),
     *  to_sign (NexaCrest sent the agreement to his portal), not_sent (nothing yet).
     * @return array{status:string, doc:?array, sent:?array}
     */
    public static function agreementStatus(array $a, ?array $documents = null): array
    {
        $documents ??= AssociateDocumentRepository::forAssociate((int) $a['id']);
        $docs = array_values(array_filter($documents, static fn (array $d): bool => $d['kind'] === 'agreement'));
        $sent = self::agreementSent((int) $a['id']);
        $signed = self::hasSignedAgreement($a, $documents);
        // D-476: a copy made available after his current copy signed by both opens a new round (an Addendum or a renewal);
        // he stays Active and keeps his earlier copy until both have signed the new one.
        if ($sent !== null && (!$signed || self::laterRoundOpen($a, $sent))) {
            $round = array_values(array_filter($docs, static fn (array $d): bool => $d['status'] !== 'accepted' && (string) ($d['created_at'] ?? '') >= (string) $sent['sent_to_portal_at']));
            $latest = $round[0] ?? null;
            if ($latest === null) {
                return ['status' => 'to_sign', 'doc' => null, 'sent' => $sent, 'signed' => $signed];
            }
            if ($latest['status'] !== 'accepted') {
                return ['status' => $latest['status'] === 'rejected' ? 'rejected' : 'pending', 'doc' => $latest, 'sent' => $sent, 'signed' => $signed];
            }
        }
        if ($signed) {
            $accepted = array_values(array_filter($docs, static fn (array $d): bool => $d['status'] === 'accepted'));
            return ['status' => 'accepted', 'doc' => $accepted[0] ?? null, 'sent' => $sent, 'signed' => true];
        }
        $latest = $docs[0] ?? null;
        if ($latest !== null) {
            return ['status' => $latest['status'] === 'rejected' ? 'rejected' : 'pending', 'doc' => $latest, 'sent' => $sent, 'signed' => false];
        }
        return ['status' => $sent !== null ? 'to_sign' : 'not_sent', 'doc' => null, 'sent' => $sent, 'signed' => false];
    }

    /** D-476: true once an agreement has ever been signed by both parties (or a signed copy was accepted before D-475). */
    public static function hasSignedAgreement(array $a, ?array $documents = null): bool
    {
        if (!empty($a['agreement_file_id'])) {
            return true;
        }
        $documents ??= AssociateDocumentRepository::forAssociate((int) $a['id']);
        return array_filter($documents, static fn (array $d): bool => $d['kind'] === 'agreement' && $d['status'] === 'accepted') !== [];
    }

    /**
     * D-476: true when the copy made available now is a later agreement than the one he and NexaCrest last signed: each copy
     * signed by both remembers the copy it closes; a copy from before D-476 is compared by time.
     */
    public static function laterRoundOpen(array $a, array $sent): bool
    {
        $stmt = Database::connection()->prepare('SELECT agreement_document_id FROM associate_agreement_finals WHERE associate_id = :a AND agreement_document_id IS NOT NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute(['a' => (int) $a['id']]);
        $closed = $stmt->fetchColumn();
        if ($closed !== false) {
            return (int) $sent['id'] > (int) $closed;
        }
        $finalAt = self::finalUploadedAt($a);
        return $finalAt !== '' && (string) $sent['sent_to_portal_at'] > $finalAt;
    }

    /** D-476: when the current copy signed by both was uploaded ('' when unknown, e.g. an old accepted copy without a file). */
    public static function finalUploadedAt(array $a): string
    {
        if (empty($a['agreement_file_id'])) {
            return '';
        }
        $stmt = Database::connection()->prepare('SELECT uploaded_at FROM associate_agreement_finals WHERE associate_id = :a AND file_id = :f ORDER BY id DESC LIMIT 1');
        $stmt->execute(['a' => (int) $a['id'], 'f' => (int) $a['agreement_file_id']]);
        $at = $stmt->fetchColumn();
        if ($at === false) {
            $stmt = Database::connection()->prepare('SELECT uploaded_at FROM file_store WHERE id = :f');
            $stmt->execute(['f' => (int) $a['agreement_file_id']]);
            $at = $stmt->fetchColumn();
        }
        return $at === false ? '' : (string) $at;
    }

    /** D-459: the latest agreement NexaCrest sent to his portal (associate_agreement_documents with a file), or null. */
    public static function agreementSent(int $associateId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM associate_agreement_documents WHERE associate_id = :a AND sent_to_portal_at IS NOT NULL AND file_id IS NOT NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute(['a' => $associateId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    // D-475: 'pending' = he signed, NexaCrest has not signed yet; 'accepted' = signed by both parties.
    public const AGREEMENT_STATUS_LABELS = ['accepted' => 'Signed by both parties', 'pending' => 'Signed by you — waiting for NexaCrest', 'rejected' => 'Signed copy not accepted — please upload it again',
        'to_sign' => 'Ready to sign — download it, sign it and upload the signed copy', 'not_sent' => 'Not sent yet — NexaCrest sends it once your ID proof and address proof are accepted'];

    /** D-459, D-504: true when the start items are in (ID proof, address proof, address, PAN in India) — the agreement can then be sent. */
    public static function complete(array $a): bool
    {
        return self::missingToStart($a) === [];
    }

    /**
     * D-459 / D-462: what still stands between an Invited associate and Active — KYC and the accepted signed agreement
     * (bank details are needed only before the first payout). Empty = he can be made Active.
     * @return list<string>
     */
    public static function missingForActive(array $a): array
    {
        $out = self::missingToStart($a); // D-462: bank details, D-504: video KYC, PAN card and GST certificate are not needed to become Active
        if (!self::hasSignedAgreement($a)) { // D-476: an Active associate in a later round stays Active
            $out[] = self::AGREEMENT_LABEL;
        }
        return $out;
    }

    /** D-290: "Add your address proof by 10 Jan 2027 — after that, payouts wait for it." or null. */
    /** D-417 / D-456: the checklist label of the video KYC (a recorded video or a live call). */
    public const VIDEO_LABEL = 'Video KYC (ID proof and address proof clearly visible)';

    /** D-456: days the one-time code shown to the associate stays valid. */
    public const VIDEO_CODE_DAYS = 7;

    /**
     * D-456 (owner 4 Dec 2026): the associate's one-time code for his recorded video — 4 digits, valid VIDEO_CODE_DAYS
     * days; a new one is made when there is none or it has run out (and after each upload).
     * @return array{0:string,1:string} [code, valid-until date Y-m-d]
     */
    public static function videoCode(array $a, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $code = (string) ($a['video_kyc_code'] ?? '');
        $until = substr((string) ($a['video_kyc_code_until'] ?? ''), 0, 10);
        if ($code !== '' && $until !== '' && $until >= $today) {
            return [$code, $until];
        }
        $code = (string) random_int(1000, 9999);
        $until = date('Y-m-d', strtotime($today . ' +' . self::VIDEO_CODE_DAYS . ' days'));
        Database::connection()->prepare('UPDATE associates SET video_kyc_code = :c, video_kyc_code_until = :u WHERE id = :id')
            ->execute(['c' => $code, 'u' => $until, 'id' => (int) $a['id']]);
        return [$code, $until];
    }

    /** D-456: what the associate shows and says in his recorded video (the portal shows these steps). @return list<string> */
    public static function videoSteps(string $code): array
    {
        return [
            'Sit in good light, face the camera, nothing covering your face.',
            'Say: "My name is [your full name]. Today is [date]. My code is ' . $code . '. I am an associate of NexaCrest."',
            'Hold your ID document (the one you uploaded as ID proof) next to your face, then close to the camera so the photo, name and number can be read. Hold it for 3 seconds.',
            'Hold your address proof close to the camera so the name and address can be read. Hold it for 3 seconds.',
            'Say: "I confirm the documents I uploaded are mine and true."',
            'Upload the video here: choose "Video KYC (recorded video)" above and the file (MP4, MOV or WebM, up to 50 MB).',
        ];
    }

    /** D-456: what staff check before accepting a recorded video. @return list<string> */
    public const VIDEO_STAFF_CHECKS = [
        "the associate's face matches the photo on the ID proof",
        'the name and number match the uploaded ID proof',
        'the address proof matches the uploaded one',
        'they say the code shown with the upload and the date',
        'it is one continuous recording, not cut together',
    ];

    /**
     * D-417: an associate who already had an account when video KYC was added has until video_kyc_due_on
     * (60 days) before payouts wait for it — the same grace as the address proof (D-290).
     */
    public static function videoGraceNote(array $a, ?string $today = null): ?string
    {
        $today ??= date('Y-m-d');
        if (empty($a['video_kyc_due_on']) || !empty($a['video_kyc_at'])) {
            return null;
        }
        $due = substr((string) $a['video_kyc_due_on'], 0, 10);
        return $today <= $due
            ? 'Video KYC needed by ' . \App\Helpers\Dates::short($due) . ' — after that, commission payouts wait until it is done.'
            : 'Video KYC was due by ' . \App\Helpers\Dates::short($due) . ' — commission payouts wait until it is done.';
    }

    /**
     * D-417: staff record the live video KYC — the date it was seen (not in the future) and a note on what was
     * seen. Recording it again replaces the earlier record; both are in the audit log.
     * @return ?string an error, or null when saved
     */
    /** D-417: the date (not in the future) and the note (10–300 characters) of a video KYC — an error, or null. */
    public static function videoInputError(string $seenOn, string $note, ?string $today = null): ?string
    {
        $today ??= date('Y-m-d');
        $note = trim($note);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $seenOn) || $seenOn > $today || $seenOn < '2020-01-01') {
            return 'Enter the date of the video call (today or earlier).';
        }
        if (mb_strlen($note) < 10 || mb_strlen($note) > 300) {
            return 'Say what was seen on the call, 10 to 300 characters (for example: passport and electricity bill shown, name and address match).';
        }
        return null;
    }

    public static function recordVideo(array $a, string $seenOn, string $note, int $userId, ?string $today = null): ?string
    {
        $today ??= date('Y-m-d');
        $note = trim($note);
        if (($error = self::videoInputError($seenOn, $note, $today)) !== null) {
            return $error;
        }
        $before = !empty($a['video_kyc_at']) ? substr((string) $a['video_kyc_at'], 0, 10) . ' — ' . (string) ($a['video_kyc_note'] ?? '') : '';
        \App\Config\Database::connection()->prepare('UPDATE associates SET video_kyc_at = :d, video_kyc_by = :u, video_kyc_note = :n WHERE id = :id')
            ->execute(['d' => $seenOn . ' 00:00:00', 'u' => $userId, 'n' => $note, 'id' => (int) $a['id']]);
        \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_VIDEO_KYC_RECORDED', 'associates', (int) $a['id'], 'video_kyc', $before, $seenOn . ' — ' . $note);
        self::activateIfReady((int) $a['id'], $userId); // D-459
        return null;
    }

    public static function addressGraceNote(array $a, ?string $today = null): ?string
    {
        $today ??= date('Y-m-d');
        if (empty($a['address_proof_due_on'])) {
            return null;
        }
        foreach (self::checklist($a) as $i) {
            if ($i['key'] === 'address' && $i['status'] !== 'accepted') {
                $due = substr((string) $a['address_proof_due_on'], 0, 10);
                return $today <= $due
                    ? 'Address proof needed by ' . \App\Helpers\Dates::short($due) . ' — after that, commission payouts wait until it is accepted.'
                    : 'Address proof was due by ' . \App\Helpers\Dates::short($due) . ' — commission payouts wait until it is accepted.';
            }
        }
        return null;
    }

    /** Staff accept or reject one document. Returns an error or null. */
    public static function review(array $a, int $docId, string $decision, string $reason, int $userId): ?string
    {
        $doc = AssociateDocumentRepository::find($docId);
        if ($doc === null || (int) $doc['associate_id'] !== (int) $a['id'] || (string) $doc['status'] === 'removed') { // D-458: removed by the associate
            return 'Document not found.';
        }
        if (!in_array($decision, ['accept', 'reject'], true)) {
            return 'Choose Accept or Reject.';
        }
        $reason = trim($reason);
        if ($decision === 'reject' && mb_strlen($reason) < 10) {
            return 'Say why the document is rejected (at least 10 characters) — the associate sees it.';
        }
        if (mb_strlen($reason) > 300) {
            return 'The reason can be up to 300 characters.';
        }
        if ($decision === 'accept' && $doc['kind'] === 'agreement') { // D-475: accepted only by uploading the copy signed by both
            return 'To accept the associate\'s signed agreement, sign it for NexaCrest and upload the copy signed by both (Commission & agreement → Agreement).';
        }
        $status = $decision === 'accept' ? 'accepted' : 'rejected';
        Database::connection()->prepare('UPDATE associate_documents SET status = :s, reviewed_by = :u, reviewed_at = NOW(), review_reason = :r WHERE id = :id')
            ->execute(['s' => $status, 'u' => $userId, 'r' => $reason !== '' ? $reason : null, 'id' => $docId]);
        // D-456: an accepted video the associate recorded himself completes the Video KYC item (as a live call does).
        if ($status === 'accepted' && $doc['kind'] === 'video_kyc' && (int) $doc['uploaded_by_associate'] === 1 && empty($a['video_kyc_at'])) {
            $note = 'Recorded video accepted' . (!empty($doc['reference']) ? ' (' . $doc['reference'] . ')' : '');
            Database::connection()->prepare('UPDATE associates SET video_kyc_at = NOW(), video_kyc_by = :u, video_kyc_note = :n WHERE id = :id')
                ->execute(['u' => $userId, 'n' => $note, 'id' => (int) $a['id']]);
            \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_VIDEO_KYC_RECORDED', 'associates', (int) $a['id'], 'video_kyc', '', date('Y-m-d') . ' — ' . $note);
        }
        $label = AssociateDocumentRepository::KINDS[$doc['kind']] ?? $doc['kind'];
        \App\Repositories\AuditLogRepository::log($userId, $status === 'accepted' ? 'ASSOCIATE_DOCUMENT_ACCEPTED' : 'ASSOCIATE_DOCUMENT_REJECTED', 'associate_documents', $docId, 'status', (string) $doc['status'], $status);
        AssociateService::notify($a, $status === 'accepted' ? 'document_accepted' : 'document_rejected',
            $status === 'accepted' ? "Your {$label} was accepted." : ($doc['kind'] === 'agreement'
                ? "We could not accept your signed agreement: {$reason} Please upload it again in your portal (My profile → Agreement)."
                : "Your {$label} was not accepted: {$reason} Please upload it again in your portal (My profile)."), null, null, null, $userId);
        if ($status === 'accepted') { // D-459: the last missing piece may have just been accepted
            self::activateIfReady((int) $a['id'], $userId);
        }
        return null;
    }

    /**
     * D-459 (owner 4 Dec 2026): once his signed agreement is accepted — with KYC complete and bank details verified — an
     * Invited associate becomes Active by himself: he can invite clients and he is told so.
     * @return bool true when he was made Active now
     */
    public static function activateIfReady(int $associateId, ?int $userId): bool
    {
        $a = \App\Repositories\AssociateRepository::find($associateId);
        if ($a === null || $a['status'] !== 'invited' || self::missingForActive($a) !== []) {
            return false;
        }
        $reason = 'Agreement signed by both parties; ID proof and address proof accepted (D-459, D-462, D-475, D-504).';
        \App\Repositories\AssociateRepository::setFields($associateId, ['status' => 'active', 'status_reason' => $reason]);
        \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_STATUS_CHANGED', 'associates', $associateId, 'status', 'invited', 'active', $reason);
        AssociateService::notify($a, 'status_changed', 'Your agreement is signed by both parties and your account is now active. You can now invite clients: create a link for each buyer in My clients → Invite a client.', null, null, null, $userId);
        return true;
    }

    /** Tells the staff who manage associates that a document arrived (in-app). */
    public static function notifyStaffOfUpload(array $a, string $kind): void
    {
        $label = AssociateDocumentRepository::KINDS[$kind] ?? $kind;
        // D-281: in-app for everyone who manages associates; e-mailed to the associate's relationship manager.
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_associates'), StaffRouting::forAssociate($a),
            'associate_document_uploaded', null, mb_substr($kind === 'agreement'
                ? "Associate {$a['name']} uploaded their signed agreement — check it, sign it for NexaCrest and upload the copy signed by both on the associate's page (Commission & agreement)."
                : "Associate {$a['name']} uploaded a {$label} — check it on their page (KYC).", 0, 500));
    }

    /**
     * D-476 (owner 4 Dec 2026: "yes 1"): the MD / ED replace a wrong copy signed by both, with a reason. The old copy keeps
     * its row (who, when, why); he sees only the new one and is told.
     */
    public static function replaceFinal(array $a, int $fileId, string $reason, int $userId): ?string
    {
        $reason = trim($reason);
        if (empty($a['agreement_file_id'])) {
            return 'There is no copy signed by both to replace.';
        }
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            return 'Say why the copy is replaced (10 to 300 characters).';
        }
        $pdo = Database::connection();
        $old = $pdo->prepare('SELECT * FROM associate_agreement_finals WHERE associate_id = :a AND file_id = :f AND replaced_at IS NULL ORDER BY id DESC LIMIT 1');
        $old->execute(['a' => (int) $a['id'], 'f' => (int) $a['agreement_file_id']]);
        $oldRow = $old->fetch() ?: null;
        if ($oldRow !== null) {
            $pdo->prepare('UPDATE associate_agreement_finals SET replaced_at = NOW(), replaced_by = :u, replaced_reason = :r WHERE id = :id')->execute(['u' => $userId, 'r' => $reason, 'id' => (int) $oldRow['id']]);
        } else { // a copy from before D-476: keep it in the list as replaced
            $pdo->prepare('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, uploaded_by, uploaded_at, replaced_at, replaced_by, replaced_reason) VALUES (:a, :f, NULL, NULL, NOW(), NOW(), :u, :r)')
                ->execute(['a' => (int) $a['id'], 'f' => (int) $a['agreement_file_id'], 'u' => $userId, 'r' => $reason]);
        }
        $no = $oldRow['agreement_no'] ?? null;
        $pdo->prepare('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, agreement_document_id, uploaded_by, uploaded_at) VALUES (:a, :f, :n, :d, :u, NOW())')
            ->execute(['a' => (int) $a['id'], 'f' => $fileId, 'n' => $no, 'd' => $oldRow['agreement_document_id'] ?? null, 'u' => $userId]);
        \App\Repositories\AssociateRepository::setFields((int) $a['id'], ['agreement_file_id' => $fileId]);
        \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_AGREEMENT_FINAL_REPLACED', 'associates', (int) $a['id'], 'agreement_file_id', (string) $a['agreement_file_id'], (string) $fileId, $reason);
        AssociateService::notify($a, 'agreement_signed_both', 'We replaced your copy of the agreement signed by both parties: ' . $reason . ' The new copy is in your portal (My profile → Agreement).', null, null, null, $userId);
        return null;
    }

    /**
     * D-475 (owner 4 Dec 2026: "active after both sign"): NexaCrest signs the agreement he signed and uploads the copy signed
     * by both. That accepts his signed copy, keeps the final copy on his record (he sees only that one from now on), tells
     * him, and makes him Active when everything else is in place (D-459, D-462).
     */
    public static function countersign(array $a, int $fileId, int $userId): ?string
    {
        $st = self::agreementStatus($a);
        if ($st['status'] !== 'pending' || $st['doc'] === null) {
            return 'The associate has not uploaded a signed agreement waiting for NexaCrest\'s signature.';
        }
        Database::connection()->prepare("UPDATE associate_documents SET status = 'accepted', reviewed_by = :u, reviewed_at = NOW(), review_reason = NULL WHERE id = :id")
            ->execute(['u' => $userId, 'id' => (int) $st['doc']['id']]);
        $fields = ['agreement_file_id' => $fileId];
        if (empty($a['agreement_signed_on'])) {
            $fields['agreement_signed_on'] = date('Y-m-d');
        }
        \App\Repositories\AssociateRepository::setFields((int) $a['id'], $fields);
        $no = (string) ($st['sent']['agreement_no'] ?? '');
        Database::connection()->prepare('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, agreement_document_id, uploaded_by, uploaded_at) VALUES (:a, :f, :n, :d, :u, NOW())')
            ->execute(['a' => (int) $a['id'], 'f' => $fileId, 'n' => $no !== '' ? $no : null, 'd' => isset($st['sent']['id']) ? (int) $st['sent']['id'] : null, 'u' => $userId]); // D-476
        \App\Repositories\AuditLogRepository::log($userId, 'ASSOCIATE_AGREEMENT_COUNTERSIGNED', 'associates', (int) $a['id'], 'agreement_file_id', (string) ($a['agreement_file_id'] ?? ''), (string) $fileId, $no !== '' ? 'Agreement ' . $no : null);
        AssociateService::notify($a, 'agreement_signed_both', 'NexaCrest has signed your agreement' . ($no !== '' ? ' ' . $no : '') . '. Your copy signed by both parties is in your portal (My profile → Agreement) — download it and keep it.', null, null, null, $userId);
        self::activateIfReady((int) $a['id'], $userId);
        return null;
    }
}
