<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Helpers\DocumentImageOptimizer;
use App\Helpers\MarkdownLite;
use App\Repositories\AmendmentRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\CompanySettingsRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\FileStoreRepository;
use App\Repositories\OrderRepository;
use App\Repositories\OrderStageRepository;
use App\Repositories\TermsClauseRepository;
use Dompdf\Dompdf;
use Dompdf\Options as DompdfOptions;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader as TwigFilesystemLoader;
use Twig\TwigFilter;

/**
 * Twig -> DOMPDF (buyer-facing PDF, always) and, when
 * docx_generation_settings.is_enabled for that document type, also ->
 * PHPWord (internal-only DOCX, content-parity not pixel-parity — the PDF
 * is what carries visual fidelity; see README's Phase B scope note).
 */
final class DocumentGenerationService
{
    public static function generate(int $orderId, string $documentTypeCode, int $generatedByUserId, ?int $signatoryOverrideUserId = null, bool $generateDocx = false, bool $allowOverride = false, ?string $documentDate = null): array
    {
        // D-262: once the PI is approved the order's own copy of the clauses and company details is used.
        return OrderSnapshotService::within($orderId, fn (): array => self::generateUnfrozen($orderId, $documentTypeCode, $generatedByUserId, $signatoryOverrideUserId, $generateDocx, $allowOverride, $documentDate));
    }

    private static function generateUnfrozen(int $orderId, string $documentTypeCode, int $generatedByUserId, ?int $signatoryOverrideUserId = null, bool $generateDocx = false, bool $allowOverride = false, ?string $documentDate = null): array
    {
        $pdo = Database::connection();

        $docType = self::findDocumentType($documentTypeCode);
        if (!$docType) {
            throw new \RuntimeException("Unknown document type: {$documentTypeCode}");
        }

        $order = OrderRepository::find($orderId);
        if (!$order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }

        // Real, dangerous gap this closes (found 2026-09-25): the order-
        // detail view only ever hides a "Generate"/"Regenerate" button once
        // the order is locked/complete or the relevant stage hasn't
        // unlocked yet — generate() itself never checked either condition,
        // so posting the route directly (or a bug in the view's own
        // condition) could still generate ANY document type at ANY time,
        // including regenerating an early-stage document (QT, PI, ...)
        // after the order has already closed. $allowOverride is the one
        // deliberately narrow escape hatch — callers must have already
        // verified the caller holds edit_locked_data (Super Admin bypasses
        // this check automatically — see PermissionService::can()) and
        // captured a mandatory reason before setting it true; see
        // DocumentController::generate().
        if (!$allowOverride) {
            if ((bool) ($order['is_locked'] ?? false)) {
                throw new StageGateBlockedException(
                    "Order #{$orderId} is locked (status: {$order['status']}) — documents can no longer be generated or regenerated for it. " .
                    'A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.'
                );
            }

            $requiredStage = self::stageSequenceFor($documentTypeCode);
            if ($requiredStage !== null) {
                $stage = OrderStageRepository::findByOrderAndStageNumber($orderId, $requiredStage);
                if (!$stage || $stage['status'] === 'locked') {
                    throw new StageGateBlockedException(
                        "Stage {$requiredStage} isn't open yet for order #{$orderId} — {$documentTypeCode} can't be generated out of sequence. " .
                        'A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.'
                    );
                }
            }
        }

        // Real bug this fixes: OrderRepository::setPiDates() existed but was
        // never called anywhere — every PI ever generated showed "VALID
        // UNTIL * TBC" on the document itself, and the PI-send email
        // template's {pi_valid_until} placeholder (docs/seed.sql) would
        // render blank for every buyer. pi_date/pi_valid_until mirror
        // quotation_date/quotation_valid_until (set at order creation) but
        // can only be set here, at actual PI-generation time — set (or
        // reset, on a re-issued PI) every time a PI is generated so the
        // validity window always reflects the most recent issue.
        // Owner decision D-245 P2: no Quotation or PI while a line is below its floor (or has no price) without the MD's approval.
        if (in_array($documentTypeCode, ['QT', 'PI'], true) && ($priceBlock = OrderLinePricing::documentBlockReason($orderId, $documentTypeCode)) !== null) {
            throw new \RuntimeException($priceBlock);
        }
        // Owner decision D-342: no PI, OC, Buyer PO or CI with a goods line above the price fixed by the approved Quotation.
        if (($lockBlock = PriceLock::documentGuard($orderId, $documentTypeCode)) !== null) {
            throw new \RuntimeException($lockBlock);
        }
        // Owner decision D-336: a line "As per annexure" needs a product entry in the annexure that document prints.
        if (($annexureBlock = AnnexureChoice::blockReason($orderId, $documentTypeCode)) !== null) {
            throw new \RuntimeException($annexureBlock);
        }
        if ($documentTypeCode === 'PI') {
            $piValidityDays = (int) (CompanySettingsRepository::get('pi_validity_days') ?? 15);
            OrderRepository::setPiDates(
                $orderId,
                (new \DateTimeImmutable())->format('Y-m-d'),
                (new \DateTimeImmutable("+{$piValidityDays} days"))->format('Y-m-d')
            );
        }

        $data = DocumentDataAssembler::assemble($orderId, $documentTypeCode);

        $existing = DocumentRepository::findLatestForOrderAndType($orderId, (int) $docType['id']);
        // QA-5 CONC-04: reserved atomically, up front — see
        // ReferenceNumberService::nextDocumentRevisionNumber()'s docblock
        // for why a plain `$existing['revision_number'] + 1` read (with the
        // actual INSERT not landing until after PDF/DOCX rendering
        // finished) let two concurrent regenerations of the same document
        // silently share one revision number.
        $revisionNumber = ReferenceNumberService::nextDocumentRevisionNumber($orderId, (int) $docType['id']);

        // Client-facing revision (docs/schema.sql Section AH) — how many
        // documents of this (order, type) the client has actually already
        // been sent. Deliberately NOT derived from $revisionNumber: staff
        // can regenerate as many times as needed to fix an internal mistake
        // before the first real send, and none of that churn should ever
        // reach the client as a jump from "Rev.00" to "Rev.09".
        $clientRevisionNumber = DocumentRepository::countPriorSent($orderId, (int) $docType['id']);

        $documentReference = $existing['document_reference']
            ?? self::preAssignedReferenceFor($documentTypeCode, $orderId)
            ?? ReferenceNumberService::generateDocumentRef((int) $docType['id']);

        $watermark = self::withRevisionStamp(self::draftWatermark(), $clientRevisionNumber, $docType['category'] ?? null);
        $balanceTriggerOption = $order['balance_trigger_option'] ?? null;
        $terms = self::resolveTerms($documentTypeCode, $data, $balanceTriggerOption);
        $legalTerms = self::resolveClauseGroup($documentTypeCode, 'legal_terms', $data, $balanceTriggerOption);
        $definitions = self::resolveClauseGroup($documentTypeCode, 'definitions', $data, $balanceTriggerOption);
        $signatory = DocumentDataAssembler::signatoryBlock((int) $docType['id'], $signatoryOverrideUserId);

        $sectionNumbers = self::sectionNumbers(
            $documentTypeCode,
            (bool) ($data['show_consignee_section'] ?? true),
            (bool) ($data['show_notify_party_section'] ?? true)
        );

        $context = array_merge($data, [
            'meta' => [
                'document_reference' => $documentReference,
                'revision_number'    => $revisionNumber,
                'revision_label'     => 'Rev.' . str_pad((string) $revisionNumber, 2, '0', STR_PAD_LEFT),
                'client_revision_number' => $clientRevisionNumber,
                'client_revision_label'  => self::clientRevisionLabel($clientRevisionNumber),
                // Owner request (2026-10-27): a date staff picked (the CI, to match the BL) prints instead of today.
                'generated_date'     => (new \DateTimeImmutable($documentDate ?? 'now'))->format('d F Y'),
            ],
            'watermark' => $watermark,
            'doc_title' => self::titleFor($documentTypeCode),
            'section1_title' => self::section1TitleFor($documentTypeCode),
            'section_numbers' => $sectionNumbers,
            'terms' => $terms,
            'terms_section_number' => $sectionNumbers['terms'],
            'terms_section_title'  => self::termsSectionTitleFor($documentTypeCode),
            'legal_terms_clauses' => $legalTerms,
            'definition_clauses' => $definitions,
            'legal_terms_section_number' => $sectionNumbers['legal_terms'],
            'signatory' => $signatory,
        ]);

        $twig = self::twigEnvironment();
        $templateFile = self::templateFileFor($documentTypeCode);
        $html = $twig->render($templateFile, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::forGeneratedDocument($order, $documentTypeCode);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        // documentReference itself keeps its real "/" separators (that's the
        // correct on-document display format, e.g. SC/QT/2026/1809001) — but
        // a filename can't contain "/", so the download's displayed filename
        // uses a dash-joined version instead of the raw reference.
        $filenameSafeReference = $documentReference !== null ? str_replace('/', '-', $documentReference) : $documentTypeCode;

        // --- PDF (always) ---
        $pdfBytes = self::renderPdf($html, $context);
        $pdfUuidName = self::uuidFilename('pdf');
        $pdfPath = "{$targetDir}/{$pdfUuidName}";
        file_put_contents($pdfPath, $pdfBytes);
        $pdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $pdfPath,
            $pdfUuidName,
            "{$documentTypeCode} {$filenameSafeReference} Rev.{$clientRevisionNumber}.pdf",
            strlen($pdfBytes),
            'application/pdf',
            $generatedByUserId,
            false
        );

        // --- DOCX (only if the user asked for it AND it's admin-enabled for this document type) ---
        $docxFileId = null;
        if ($generateDocx && self::docxEnabledFor((int) $docType['id'])) {
            $docxUuidName = self::uuidFilename('docx');
            $docxPath = "{$targetDir}/{$docxUuidName}";
            self::renderDocx($docxPath, $documentTypeCode, $context);
            $docxFileId = FileStoreRepository::insertGenerated(
                null,
                $orderId,
                null,
                $docxPath,
                $docxUuidName,
                "{$documentTypeCode} {$filenameSafeReference} Rev.{$clientRevisionNumber} (internal).docx", // QA batch 3 DOC-3: same revision as the PDF's name
                filesize($docxPath),
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                $generatedByUserId,
                true // internal_only — never emailed to buyer, per ARCHITECTURE.md diagram 2
            );
        }

        $documentId = DocumentRepository::create(
            $orderId,
            (int) $docType['id'],
            $documentReference,
            $revisionNumber,
            $pdfFileId,
            $docxFileId,
            $generatedByUserId,
            $signatory,
            $data['company'],
            $clientRevisionNumber
        );
        if ($documentDate !== null) {
            DocumentRepository::setDocumentDate($documentId, $documentDate);
        }
        // QA batch 3 DOC-2 (owner confirmed twice): keep what this revision was rendered from.
        DocumentRepository::storeRenderContext($documentId, $context);
        // QA batch 3 MAIL-1: the order's freight record points at its latest Freight Debit Note.
        if ($documentTypeCode === 'FDN') {
            \App\Repositories\OrderFreightRepository::setFdnDocumentId($orderId, $documentId);
        }

        // External QA report M-08: "Regenerating an earlier-stage document
        // after later stages passed: ... 'drift' notices on affected
        // stages." A persistent flag on each already-existing
        // later-stage document, rather than only the one-time flash
        // message DocumentController::generate() already showed — see
        // DocumentRepository::flagDrift()'s own docblock for why no
        // explicit "clear" step is needed. Only on an actual regeneration
        // (revisionNumber > 0), same condition as
        // downstreamDocumentsAtRisk() itself.
        if ($revisionNumber > 0) {
            foreach (self::downstreamDocumentsAtRisk($orderId, $documentTypeCode) as $downstreamCode) {
                $downstreamDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, $downstreamCode);
                if ($downstreamDoc) {
                    DocumentRepository::flagDrift(
                        (int) $downstreamDoc['id'],
                        "{$documentTypeCode} was revised (Rev.{$revisionNumber}) after this document was generated — its data may be out of step."
                    );
                }
            }
        }

        // Owner decision D-245 P2: the PI fixes each checked line's price figures.
        if ($documentTypeCode === 'PI') {
            OrderLinePricing::snapshotForPi($orderId);
        }

        return [
            'document_id'        => $documentId,
            'document_reference' => $documentReference,
            'revision_number'    => $revisionNumber,
            'client_revision_number' => $clientRevisionNumber,
            'pdf_file_id'        => $pdfFileId,
            'docx_file_id'       => $docxFileId,
        ];
    }

    /**
     * SUPPO is the one document type whose reference has to exist before
     * this method ever runs: order_supplier_po.supplier_po_reference is
     * NOT NULL and is entered (via ReferenceNumberService, same generator
     * this class would otherwise call) at the point NexaCrest fills the
     * Supplier PO's material/commercial terms — the render needs that
     * data to already be there (DocumentDataAssembler::supplierPoBlock()
     * pulls it from order_supplier_po), so that row is created first.
     * On the first-ever generate() call for a SUPPO (no `documents` row
     * yet, so $existing is null above), reuse that pre-assigned reference
     * instead of minting a second, different one from the same day's
     * sequence.
     */
    private static function preAssignedReferenceFor(string $code, int $orderId): ?string
    {
        if ($code !== 'SUPPO') {
            return null;
        }
        $row = \App\Repositories\OrderSupplierPoRepository::findLatestForOrder($orderId);
        return $row['supplier_po_reference'] ?? null;
    }

    /**
     * Where a document type sits in the order lifecycle (stages_master
     * sequence) — used both to detect a stage-regeneration cascade risk
     * (downstreamDocumentsAtRisk() below) AND, since 2026-09-25, as the
     * server-side stage-gate check in generate() itself (requiredStageGate()
     * below) — the order-detail view already hides a document type's
     * "Generate" button until its stage unlocks, but generate() never
     * verified that server-side, so posting the route directly could
     * generate any document type at any time regardless of stage. Two
     * types can legitimately share a stage (ANNEXA rides with QT; PL and
     * BLI both belong to the packing/BL stage) since both are produced
     * from the same stage's data and neither is "downstream" of the
     * other. AMD isn't part of the buyer-facing document sequence a
     * regeneration would meaningfully cascade into, so it's excluded (it
     * has its own approval workflow instead — see AmendmentService).
     */
    private static function stageSequenceFor(string $code): ?int
    {
        return match ($code) {
            'QT', 'ANNEXA' => 1,
            'BUYERPO' => 2,
            'PI' => 3,
            'OC' => 4,
            'SUPPO' => 5,
            'FDN' => 6,
            'PL', 'BLI' => 7,
            // Owner 2 Nov 2026 (point 14): the COO Prep Sheet is internal and may be prepared
            // as soon as Stage 8 opens, so the Certificate of Origin application is ready when the
            // balance clears. Nothing goes to the buyer from it.
            'CI', 'COOPREP' => 8,
            default => null,
        };
    }

    /**
     * Real risk this guards against: every document type's data comes from
     * a live read of the order at the moment generate() runs (see
     * assemble() above) — there is no propagation from an earlier-stage
     * document to a later one beyond a cross-reference number (PI cites
     * the QT ref, OC cites the PI ref). So if QT is REGENERATED (a new
     * revision of a document type that already existed) after OC has
     * already been generated, OC's already-rendered PDF still reflects
     * whatever data was live when OC was made — it does not silently pick
     * up whatever changed about QT. Nothing technically breaks, but a
     * later-stage document can now be quietly out of step with an
     * earlier-stage one a reviewer or the buyer might compare it against.
     * Called only for a REGENERATION (revisionNumber > 0) — the first-ever
     * generation of a type is normal forward progress, not a cascade risk.
     *
     * @return array<int, string> document type codes with an existing
     *         generated document at a later stage than $regeneratedCode
     */
    public static function downstreamDocumentsAtRisk(int $orderId, string $regeneratedCode): array
    {
        $sequence = self::stageSequenceFor($regeneratedCode);
        if ($sequence === null) {
            return [];
        }

        $documents = DocumentRepository::forOrder($orderId);
        $seen = [];
        $atRisk = [];
        foreach ($documents as $doc) {
            $code = $doc['document_type_code'];
            if (isset($seen[$code])) {
                continue;
            }
            $docSequence = self::stageSequenceFor($code);
            if ($docSequence !== null && $docSequence > $sequence) {
                $seen[$code] = true;
                $atRisk[] = $code;
            }
        }
        return $atRisk;
    }

    /**
     * 90-item backlog Phase 6 Item 3 — Stage 9 ("Close Order") requires
     * both the BL Instruction Sheet (BLI) and COO Prep Sheet (COOPREP) to
     * exist in an approved/sent state. Stage 9 only unlocks after the
     * Stage 8 balance payment clears, which itself sits downstream of the
     * freight/BL stages — so by construction, any order reaching this
     * point has already shipped. This applies unconditionally: a dispute
     * never exempts it (disputes are tracked on their own table and never
     * touch order status/stage progression — see docs/SOP/11-disputes.md),
     * and OrderRepository::markLost()'s own caller-side guard refuses to
     * mark an order lost once a real Bill of Lading already exists, so
     * "lost" can no longer be used to dodge this requirement either.
     * Previously this exact check existed ONLY in orders/show.php for
     * display (the "Before closing: ..." note) — never re-checked
     * server-side, so posting the close route directly skipped it
     * entirely. Centralized here so both the view and
     * OrderController::closeOrder() read the same answer.
     *
     * @return array<int, string> human-readable labels of required
     *         document types still missing or not yet approved/sent
     */
    public static function closureBlockedBy(int $orderId): array
    {
        $required = ['BLI' => 'BL Instruction Sheet', 'COOPREP' => 'COO Prep Sheet'];
        $documents = DocumentRepository::forOrder($orderId);
        $blockedBy = [];
        foreach ($required as $code => $label) {
            $latest = null;
            foreach ($documents as $doc) {
                if ($doc['document_type_code'] === $code) {
                    $latest = $doc;
                    break;
                }
            }
            if (!$latest || !in_array($latest['status'], ['approved', 'sent'], true)) {
                $blockedBy[] = $label;
            }
        }
        return $blockedBy;
    }

    /**
     * The document(s) each stage produces, whose completion that stage's
     * gate now waits on (owner decision 2026-10-25: "a stage with a
     * generated document is not complete until that document is approved
     * — or, with email sending on, sent"). Stage 9's own BLI + COOPREP rule
     * is closureBlockedBy() above, unchanged.
     */
    public const STAGE_DOCUMENTS = [
        1 => ['QT'],
        2 => ['BUYERPO'],
        3 => ['PI'],
        4 => ['OC'],
        5 => ['SUPPO'],
        6 => ['FDN'],
        7 => ['PL', 'BLI'],
        8 => ['CI'],
    ];

    /**
     * QA batch 3 DOC-6: the newest revision of a type that the buyer may rely
     * on (isDocumentComplete()), skipping a newer draft or one still in
     * review — so a valid, sent PI does not vanish from the buyer's link the
     * moment staff start a correction.
     *
     * @return array<string,mixed>|null the full document row (as DocumentRepository::find())
     */
    public static function latestReleasedDocument(int $orderId, string $documentTypeCode): ?array
    {
        foreach (DocumentRepository::liveRevisionsForOrderAndTypeCode($orderId, $documentTypeCode) as $document) {
            if (!empty($document['pdf_file_id']) && self::isDocumentComplete($document)) {
                return $document;
            }
        }
        return null;
    }

    /**
     * Whether a document counts as finished for its stage: an internal
     * never-shown-to-buyer type (SUPPO, BLI) once approved; a buyer-facing
     * one once approved while email sending is off (approval marks it sent
     * anyway — EmailDispatchService::markSentIfMailDisabled()), but only
     * once actually sent while email sending is on.
     *
     * @param array<string,mixed> $document a DocumentRepository::forOrder() row
     */
    public static function isDocumentComplete(array $document): bool
    {
        if (!empty($document['document_type_never_shown_to_buyer']) || !EmailDispatchService::mailSendingEnabled()) {
            return in_array($document['status'], ['approved', 'sent'], true);
        }
        return $document['status'] === 'sent';
    }

    /**
     * @return array<int, string> names of this stage's documents not yet
     *         generated, or whose latest revision isn't complete
     *         (isDocumentComplete()) — empty when the stage may pass
     */
    public static function stageDocumentBlockedBy(int $orderId, int $stageNumber): array
    {
        $documents = DocumentRepository::forOrder($orderId);
        $blockedBy = [];
        foreach (self::STAGE_DOCUMENTS[$stageNumber] ?? [] as $code) {
            $latest = null;
            foreach ($documents as $doc) {
                if ($doc['document_type_code'] === $code && $doc['status'] !== 'superseded') {
                    $latest = $doc;
                    break;
                }
            }
            if (!$latest || !self::isDocumentComplete($latest)) {
                $blockedBy[] = $latest['document_type_name'] ?? (self::findDocumentType($code)['name'] ?? $code);
            }
        }
        return $blockedBy;
    }

    /**
     * Owner decision 2026-10-30: the order page says, before the click, what
     * a stage's documents still need — the same rule stageDocumentBlockedBy()
     * enforces. One entry per unfinished document: 'generate' (none yet),
     * 'approve' (internal, or email sending off), 'approve_send' (buyer-facing,
     * email on, not approved yet) or 'send' (approved, not sent yet).
     *
     * @return list<array{name:string, todo:string}>
     */
    public static function stageDocumentGate(int $orderId, int $stageNumber): array
    {
        $documents = DocumentRepository::forOrder($orderId);
        $mailOn = EmailDispatchService::mailSendingEnabled();
        $out = [];
        foreach (self::STAGE_DOCUMENTS[$stageNumber] ?? [] as $code) {
            $latest = null;
            foreach ($documents as $doc) {
                if ($doc['document_type_code'] === $code && $doc['status'] !== 'superseded') {
                    $latest = $doc;
                    break;
                }
            }
            if ($latest !== null && self::isDocumentComplete($latest)) {
                continue;
            }
            $type = $latest ?? self::findDocumentType($code) ?? [];
            $name = (string) ($latest['document_type_name'] ?? $type['name'] ?? $code);
            $internal = !empty($latest['document_type_never_shown_to_buyer'] ?? $type['never_shown_to_buyer'] ?? false);
            $todo = match (true) {
                $latest === null => 'generate',
                $internal || !$mailOn => 'approve',
                $latest['status'] === 'approved' => 'send',
                default => 'approve_send',
            };
            $out[] = ['name' => $name, 'todo' => $todo, 'buyer_facing' => !$internal];
        }
        return $out;
    }

    /** The error shown when a stage gate is refused by stageDocumentBlockedBy(). */
    public static function stageDocumentBlockedMessage(array $blockedBy): string
    {
        $what = EmailDispatchService::mailSendingEnabled() ? 'approved and sent to the buyer' : 'approved';
        return 'This stage can only be completed once its document is ' . $what . ' — still outstanding: '
            . implode(', ', $blockedBy) . '. Generate it if needed, then get it through Document Review & Approval.';
    }

    private static function findDocumentType(string $code): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM document_types WHERE code = :code');
        $stmt->execute(['code' => $code]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Public lookup for callers outside this service that need a
     * document_types.id before generate() itself runs — currently just
     * OrderController::saveSupplierPo(), which must mint SUPPO's
     * reference number up front (see preAssignedReferenceFor() above).
     */
    public static function documentTypeIdFor(string $code): ?int
    {
        $docType = self::findDocumentType($code);
        return $docType ? (int) $docType['id'] : null;
    }

    private static function docxEnabledFor(int $documentTypeId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT is_enabled FROM docx_generation_settings WHERE document_type_id = :id'
        );
        $stmt->execute(['id' => $documentTypeId]);
        $row = $stmt->fetch();
        return $row ? (bool) $row['is_enabled'] : false;
    }

    private static function draftWatermark(): array
    {
        $stmt = Database::connection()->query(
            "SELECT * FROM watermark_settings WHERE scope = 'global' AND is_draft_mode = 1 LIMIT 1"
        );
        return self::watermarkFromRow($stmt->fetch() ?: null);
    }

    /**
     * mode ('text'|'image'|'both') decides what the Twig watermark block
     * actually renders (see _layout.html.twig) — both a text overlay and
     * an image overlay can be present on the same document at once,
     * they're independent layers, not mutually exclusive.
     *
     * @param array<string,mixed>|null $row a watermark_settings row
     */
    /**
     * D-520 (owner 6 Dec 2026, confirm 1 and confirm 2: "centred only"): the watermark TEXT is centred on the watermark
     * logo — every line centred, the block's middle on the logo's middle (on the page's middle when there is no centred
     * logo). The logo itself is drawn by addRunningHeaderFooter() at x 25 %, y 35 %, half the page wide; the text is a
     * fixed box of known size around that point, so turning it keeps it there. A4 at Dompdf's 96 px per inch.
     *
     * @param array<string,mixed> $wm a watermark array (watermarkFromRow / invalidWatermark)
     * @param float $marginTopPx  the document's @page top margin in px
     * @param float $marginLeftPx the document's @page left margin in px
     */
    public static function watermarkTextCss(array $wm, float $marginTopPx, float $marginLeftPx): string
    {
        $pageW = 793.7;
        $pageH = 1122.5;
        $boxW = 720.0;
        $boxH = 420.0;
        $centreX = $pageW / 2;
        $centreY = $pageH / 2;
        if (!empty($wm['show_image']) && !empty($wm['image_data_uri']) && ($wm['image_position'] ?? 'center') === 'center') {
            $size = @getimagesize((string) $wm['image_data_uri']);
            $ratio = ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0 ? $size[1] / $size[0] : 1.0;
            $centreY = $pageH * 0.35 + ($pageW * 0.50 * $ratio) / 2;
        }
        $left = round($centreX - $marginLeftPx - $boxW / 2, 1);
        $top = round($centreY - $marginTopPx - $boxH / 2, 1);
        return '.watermark-text { position: fixed; left: ' . $left . 'px; top: ' . $top . 'px; width: ' . $boxW . 'px; height: ' . $boxH . 'px;'
            . ' font-size: ' . (float) ($wm['font_size'] ?? 60) . 'px; line-height: 1.2; color: ' . htmlspecialchars((string) ($wm['color'] ?? '#999999'), ENT_QUOTES, 'UTF-8')
            . '; opacity: ' . (float) ($wm['opacity'] ?? 0.15) . '; transform: rotate(-' . (float) ($wm['angle'] ?? 45) . 'deg); z-index: 0; }'
            . ' .watermark-text table { width: ' . $boxW . 'px; height: ' . $boxH . 'px; border-collapse: collapse; }'
            . ' .watermark-text td { height: ' . $boxH . 'px; vertical-align: middle; text-align: center; padding: 0; border: 0; background: none; }';
    }

    private static function watermarkFromRow(?array $row): array
    {
        if (!$row) {
            return ['enabled' => false];
        }
        $mode = $row['mode'] ?? 'text';
        $imageDataUri = null;
        if (($mode === 'image' || $mode === 'both') && !empty($row['image_asset_id'])) {
            $assetStmt = Database::connection()->prepare('SELECT * FROM assets WHERE id = :id');
            $assetStmt->execute(['id' => $row['image_asset_id']]);
            $imageDataUri = self::assetDataUri($assetStmt->fetch() ?: null);
        }
        $wm = [
            'enabled'        => true,
            'mode'           => $mode,
            'show_text'      => $mode === 'text' || $mode === 'both',
            'show_image'     => ($mode === 'image' || $mode === 'both') && $imageDataUri !== null,
            'text'           => $row['text_content'],
            'color'          => $row['color'],
            'opacity'        => $row['opacity'],
            'angle'          => $row['angle'],
            'font_size'      => $row['font_size'],
            'image_data_uri' => $imageDataUri,
            'image_opacity'  => $row['image_opacity'] ?? 0.15,
            'image_position' => $row['image_position'] ?? 'center',
        ];
        $wm['text_css'] = self::watermarkTextCss($wm, 48.0, 56.64); // D-520: _layout.html.twig's @page margin 0.5in 0.59in
        return $wm;
    }

    /** @param array<string,mixed>|null $asset */
    private static function assetDataUri(?array $asset): ?string
    {
        if (!$asset) {
            return null;
        }
        if (!is_file($asset['server_path'])) {
            // Point 8 fix — this used to fail silently: mode 'both' would
            // quietly render only the text layer with no error anywhere,
            // looking exactly like the image branch was never coded. Now
            // it's at least visible in the logs, and WatermarkController
            // additionally refuses to save 'image'/'both' with no on-disk
            // file in the first place (see its own comment).
            error_log("[WATERMARK] Asset id {$asset['id']} references missing file: {$asset['server_path']}");
            return null;
        }
        return DocumentImageOptimizer::dataUriForEmbed($asset['server_path'], $asset['mime_type'] ?: 'image/png');
    }

    /**
     * The watermark a document switches to once ReviewWorkflowService
     * considers it fully approved (finalizeApproval() below) — still a
     * visible watermark (Business Rule #8: "No clean PDF exists in this
     * system"), just no longer the amber DRAFT one.
     */
    public static function finalWatermark(): array
    {
        $stmt = Database::connection()->query(
            "SELECT * FROM watermark_settings WHERE scope = 'global' AND is_draft_mode = 0 LIMIT 1"
        );
        return self::watermarkFromRow($stmt->fetch() ?: null);
    }

    /**
     * Spec Section 9 — once every required reviewer has approved a
     * document (ReviewWorkflowService::approve() decides when that's
     * true), the DRAFT watermark is replaced by the final one. Re-renders
     * the exact same revision (same document_reference, same
     * revision_number) from the order's current data — safe because
     * nothing legitimately changes an order's data between "document
     * generated" and "all reviewers approved" (locked fields, no new
     * stage progression until this document is actually released) — and
     * writes the result as a NEW file_store row rather than overwriting
     * the draft PDF on disk, so the draft copy stays on record for audit
     * purposes (file_store rows are soft-delete-only, never actually
     * removed).
     */
    public static function finalizeApproval(int $documentId): void
    {
        $document = DocumentRepository::find($documentId);
        $orderId = $document !== null && $document['order_id'] !== null ? (int) $document['order_id'] : null;
        if ($orderId === null) {
            self::finalizeApprovalUnfrozen($documentId);
            return;
        }
        OrderSnapshotService::within($orderId, static function () use ($documentId): void {
            self::finalizeApprovalUnfrozen($documentId);
        });
        // D-262: the order keeps its own copy of what printed it from the moment its PI is first approved.
        if (($document['document_type_code'] ?? null) === 'PI') {
            OrderSnapshotService::freeze($orderId);
        }
        // D-342 (owner, confirmed twice): the first approved Quotation fixes the rate, the prices and the products.
        if (($document['document_type_code'] ?? null) === 'QT') {
            PriceLock::fixAtQtApproval($orderId, $documentId);
        }
        // D-370 (owner "go", 13 Nov 2026; QA HNT-L05): no Quotation approved first — the first approved PI fixes them
        // (after the D-262 freeze above, so the PI's rate is the one fixed). Does nothing once a Quotation fixed them.
        if (($document['document_type_code'] ?? null) === 'PI') {
            PriceLock::fixAtPiApproval($orderId, $documentId);
        }
    }

    private static function finalizeApprovalUnfrozen(int $documentId): void
    {
        $document = DocumentRepository::find($documentId);
        if (!$document) {
            throw new \RuntimeException("Document {$documentId} not found");
        }
        if ($document['order_id'] === null) {
            // Internal, order-less documents (SOPs, StageGate, WallRef) never
            // go through the buyer-facing review/approval pipeline.
            throw new \RuntimeException('This document type is not order-scoped and cannot be finalized here.');
        }

        $orderId = (int) $document['order_id'];
        $order = OrderRepository::find($orderId);
        $documentTypeCode = $document['document_type_code'];

        $data = DocumentDataAssembler::assemble($orderId, $documentTypeCode);
        $balanceTriggerOption = $order['balance_trigger_option'] ?? null;
        $terms = self::resolveTerms($documentTypeCode, $data, $balanceTriggerOption);
        $legalTerms = self::resolveClauseGroup($documentTypeCode, 'legal_terms', $data, $balanceTriggerOption);
        $definitions = self::resolveClauseGroup($documentTypeCode, 'definitions', $data, $balanceTriggerOption);
        $sectionNumbers = self::sectionNumbers(
            $documentTypeCode,
            (bool) ($data['show_consignee_section'] ?? true),
            (bool) ($data['show_notify_party_section'] ?? true)
        );

        $context = array_merge($data, [
            'meta' => [
                'document_reference' => $document['document_reference'],
                'revision_number'    => (int) $document['revision_number'],
                'revision_label'     => 'Rev.' . str_pad((string) $document['revision_number'], 2, '0', STR_PAD_LEFT),
                'client_revision_number' => (int) $document['client_revision_number'],
                'client_revision_label'  => self::clientRevisionLabel((int) $document['client_revision_number']),
                'generated_date'     => (new \DateTimeImmutable(DocumentRepository::printedDate($document)))->format('d F Y'),
            ],
            'watermark' => self::withRevisionStamp(self::finalWatermark(), (int) $document['client_revision_number'], $document['document_type_category'] ?? null),
            'doc_title' => self::titleFor($documentTypeCode),
            'section1_title' => self::section1TitleFor($documentTypeCode),
            'section_numbers' => $sectionNumbers,
            'terms' => $terms,
            'terms_section_number' => $sectionNumbers['terms'],
            'terms_section_title'  => self::termsSectionTitleFor($documentTypeCode),
            'legal_terms_clauses' => $legalTerms,
            'definition_clauses' => $definitions,
            'legal_terms_section_number' => $sectionNumbers['legal_terms'],
            // Re-rendering the SAME document (draft -> final watermark
            // swap) must keep showing the same signatory it was originally
            // generated with — read from the row's own snapshot, never
            // re-resolved from current defaults (see "Real bugs found":
            // without this, the buyer-facing FINAL PDF rendered with a
            // blank signature/seal block, since this render path never
            // merged a `signatory` key into $context at all).
            'signatory' => DocumentDataAssembler::signatoryFromSnapshot($document),
            // Same reasoning, extended to company/bank/LUT details: $data
            // above re-read company_settings LIVE via assemble() ->
            // companyBlock(), so a bank account switch or LUT renewal made
            // during the review window would have silently changed what
            // the buyer-facing FINAL PDF shows versus the DRAFT a reviewer
            // actually approved. Override with the row's own snapshot.
            'company' => DocumentDataAssembler::companyFromSnapshot($document),
        ]);

        // QA batch 3 DOC-2 (owner confirmed twice): the FINAL copy shows exactly
        // what was generated and reviewed — the stored context, only the
        // watermark swapped. Rows from before the snapshot existed keep the
        // live re-render above.
        $context = self::fromStoredContext($documentId, $context['watermark']) ?? $context;

        $twig = self::twigEnvironment();
        $html = $twig->render(self::templateFileFor($documentTypeCode), $context);
        $pdfBytes = self::renderPdf($html, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::forGeneratedDocument($order, $documentTypeCode);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filenameSafeReference = $document['document_reference'] !== null
            ? str_replace('/', '-', $document['document_reference'])
            : $documentTypeCode;
        $finalUuidName = self::uuidFilename('pdf');
        $finalPath = "{$targetDir}/{$finalUuidName}";
        file_put_contents($finalPath, $pdfBytes);

        $finalPdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $finalPath,
            $finalUuidName,
            "{$documentTypeCode} {$filenameSafeReference}" . self::clientRevisionFilenameSuffix((int) $document['client_revision_number']) . '.pdf',
            strlen($pdfBytes),
            'application/pdf',
            null,
            false
        );

        DocumentRepository::markApproved($documentId, $finalPdfFileId);
    }

    /**
     * The buyer's own copy must be unmistakable about which revision
     * they're looking at — not just in the on-page revision labels but
     * stamped into the watermark itself, since the watermark is the one
     * thing visible on every page of a printed or forwarded copy. Only
     * applied from the second client-facing issue onward
     * (client_revision_number 0 is the first-ever send — nothing to
     * distinguish it from) and only for customer_facing document types
     * (BLI/COOPREP/SUPPO etc. are never buyer-facing, so a revision count
     * on them would mean nothing to whoever's reading one).
     */
    private static function withRevisionStamp(array $watermark, int $clientRevisionNumber, ?string $documentTypeCategory): array
    {
        if (empty($watermark['enabled']) || empty($watermark['show_text']) || $clientRevisionNumber < 1 || $documentTypeCategory !== 'customer_facing') {
            return $watermark;
        }
        $watermark['text'] = trim((string) $watermark['text']) . ' — REVISION ' . str_pad((string) $clientRevisionNumber, 2, '0', STR_PAD_LEFT);
        return $watermark;
    }

    /**
     * 90-item backlog #44: same "nothing to distinguish it from" reasoning
     * as withRevisionStamp() above, applied to the on-document meta-table
     * label (every customer-facing template prints "{{ meta.
     * document_reference }} {{ meta.client_revision_label }}" in its
     * header) and to the buyer-visible filename below — a buyer's very
     * first-ever copy of a document showing "Rev.00" reads as if it's a
     * revision of something they were never shown, when it's actually the
     * original. From the second client-facing issue onward this is exactly
     * the zero-padded label it always was.
     */
    private static function clientRevisionLabel(int $clientRevisionNumber): string
    {
        return $clientRevisionNumber < 1 ? '' : 'Rev.' . str_pad((string) $clientRevisionNumber, 2, '0', STR_PAD_LEFT);
    }

    /** Same zero-suppression as clientRevisionLabel(), shaped for splicing into a filename (leading space only when non-empty). */
    private static function clientRevisionFilenameSuffix(int $clientRevisionNumber): string
    {
        return $clientRevisionNumber < 1 ? '' : ' Rev.' . str_pad((string) $clientRevisionNumber, 2, '0', STR_PAD_LEFT);
    }

    /**
     * QA batch 3 DOC-2: the stored render context of a revision with a new
     * watermark, or null when the row predates the snapshot.
     *
     * @param array<string,mixed> $watermark
     * @return array<string,mixed>|null
     */
    private static function fromStoredContext(int $documentId, array $watermark): ?array
    {
        $stored = DocumentRepository::renderContext($documentId);
        if ($stored === null) {
            return null;
        }
        $stored['watermark'] = $watermark;
        return $stored;
    }

    /**
     * Hardcoded rather than read from watermark_settings — there's no
     * admin need to customize how an INVALID stamp looks, and keeping it
     * out of the DB means it can never accidentally be reconfigured into
     * something less obvious. Deliberately impossible to miss: bright red,
     * large, steep angle — the opposite design intent of the DRAFT/final
     * watermarks, which are meant to be visible but unobtrusive.
     */
    private static function invalidWatermark(): array
    {
        $wm = [
            'enabled'        => true,
            'mode'           => 'text',
            'show_text'      => true,
            'show_image'     => false,
            'text'           => 'INVALID DOCUMENT — SUPERSEDED',
            'color'          => '#C0152F',
            'opacity'        => 0.35,
            'angle'          => 35,
            'font_size'      => 54,
            'image_data_uri' => null,
            'image_opacity'  => 0,
            'image_position' => 'center',
        ];
        $wm['text_css'] = self::watermarkTextCss($wm, 48.0, 56.64); // D-520
        return $wm;
    }

    /**
     * A newer revision of this (order, type) has just been fully approved
     * — this older, previously-approved/sent revision is no longer the
     * valid copy. Re-renders it from its own stored snapshot (exact same
     * pattern as finalizeApproval() above: same document_reference, same
     * revision_number, signatory/company read from the row's own
     * snapshot, never live data) with the INVALID DOCUMENT watermark
     * instead of the final one, writes the result as a new file_store row
     * (the previously-approved PDF is left alone on disk/DB, per the
     * soft-delete-only convention), and repoints pdf_file_id to it so
     * anyone who opens/downloads this document from here on sees the
     * invalidated copy, never the old clean one.
     */
    public static function markSuperseded(int $documentId): void
    {
        $document = DocumentRepository::find($documentId);
        $orderId = $document !== null && $document['order_id'] !== null ? (int) $document['order_id'] : null;
        if ($orderId === null) {
            self::markSupersededUnfrozen($documentId);
            return;
        }
        OrderSnapshotService::within($orderId, static function () use ($documentId): void {
            self::markSupersededUnfrozen($documentId);
        });
    }

    private static function markSupersededUnfrozen(int $documentId): void
    {
        $document = DocumentRepository::find($documentId);
        if (!$document || $document['order_id'] === null) {
            return;
        }

        $orderId = (int) $document['order_id'];
        $order = OrderRepository::find($orderId);
        $documentTypeCode = $document['document_type_code'];

        $data = DocumentDataAssembler::assemble($orderId, $documentTypeCode);
        $balanceTriggerOption = $order['balance_trigger_option'] ?? null;
        $terms = self::resolveTerms($documentTypeCode, $data, $balanceTriggerOption);
        $legalTerms = self::resolveClauseGroup($documentTypeCode, 'legal_terms', $data, $balanceTriggerOption);
        $definitions = self::resolveClauseGroup($documentTypeCode, 'definitions', $data, $balanceTriggerOption);
        $sectionNumbers = self::sectionNumbers(
            $documentTypeCode,
            (bool) ($data['show_consignee_section'] ?? true),
            (bool) ($data['show_notify_party_section'] ?? true)
        );

        $context = array_merge($data, [
            'meta' => [
                'document_reference' => $document['document_reference'],
                'revision_number'    => (int) $document['revision_number'],
                'revision_label'     => 'Rev.' . str_pad((string) $document['revision_number'], 2, '0', STR_PAD_LEFT),
                'client_revision_number' => (int) $document['client_revision_number'],
                'client_revision_label'  => self::clientRevisionLabel((int) $document['client_revision_number']),
                'generated_date'     => (new \DateTimeImmutable(DocumentRepository::printedDate($document)))->format('d F Y'),
            ],
            'watermark' => self::invalidWatermark(),
            'doc_title' => self::titleFor($documentTypeCode),
            'section1_title' => self::section1TitleFor($documentTypeCode),
            'section_numbers' => $sectionNumbers,
            'terms' => $terms,
            'terms_section_number' => $sectionNumbers['terms'],
            'terms_section_title'  => self::termsSectionTitleFor($documentTypeCode),
            'legal_terms_clauses' => $legalTerms,
            'definition_clauses' => $definitions,
            'legal_terms_section_number' => $sectionNumbers['legal_terms'],
            'signatory' => DocumentDataAssembler::signatoryFromSnapshot($document),
            'company' => DocumentDataAssembler::companyFromSnapshot($document),
        ]);

        // QA batch 3 DOC-2 (owner confirmed twice): the SUPERSEDED copy keeps the
        // figures this revision really carried — the stored context, with the
        // INVALID watermark — never the newer revision's live data.
        $context = self::fromStoredContext($documentId, self::invalidWatermark()) ?? $context;

        $twig = self::twigEnvironment();
        $html = $twig->render(self::templateFileFor($documentTypeCode), $context);
        $pdfBytes = self::renderPdf($html, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::forGeneratedDocument($order, $documentTypeCode);
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filenameSafeReference = $document['document_reference'] !== null
            ? str_replace('/', '-', $document['document_reference'])
            : $documentTypeCode;
        $supersededUuidName = self::uuidFilename('pdf');
        $supersededPath = "{$targetDir}/{$supersededUuidName}";
        file_put_contents($supersededPath, $pdfBytes);

        $supersededPdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $supersededPath,
            $supersededUuidName,
            "{$documentTypeCode} {$filenameSafeReference} Rev.{$document['client_revision_number']} (SUPERSEDED).pdf",
            strlen($pdfBytes),
            'application/pdf',
            null,
            false
        );

        DocumentRepository::markSuperseded($documentId, $supersededPdfFileId);
        AuditLogRepository::log(null, 'DOCUMENT_SUPERSEDED', 'documents', $documentId, 'status', $document['status'], 'superseded');
    }

    /**
     * Called right after a document is fully approved (finalizeApproval()
     * above) — every OTHER document of the same (order, type) is now
     * stale: only the revision that was just approved may legitimately be
     * sent to or relied on by the buyer going forward. Finds every
     * sibling revision via DocumentRepository::allForOrderAndType() and
     * invalidates each one not already 'superseded'.
     *
     * 90-item backlog #47: this used to only catch siblings already
     * 'approved'/'sent', leaving a sibling still sitting in 'draft' or
     * 'in_review' — e.g. a slower-moving earlier revision whose reviewer
     * hadn't acted yet when a later regeneration got approved first —
     * stuck visibly in "My Review Queue" and the order's own document
     * list forever, with no way for anyone to tell it was already moot
     * (ReviewWorkflowService::approve() refuses to let it actually be
     * approved, but never says so until someone tries). Superseding it
     * too, the same way, closes that gap — the reviewer simply stops
     * seeing it (DocumentReviewRepository::pendingForReviewer() excludes
     * superseded documents) instead of discovering the hard way that
     * their pending review was already dead.
     */
    public static function supersedeOtherApprovedRevisions(int $documentId): void
    {
        $document = DocumentRepository::find($documentId);
        if (!$document || $document['order_id'] === null) {
            return;
        }

        $siblings = DocumentRepository::allForOrderAndType((int) $document['order_id'], (int) $document['document_type_id']);
        foreach ($siblings as $sibling) {
            if ((int) $sibling['id'] === $documentId) {
                continue;
            }
            if ($sibling['status'] !== 'superseded') {
                self::markSuperseded((int) $sibling['id']);
            }
        }
    }

    /**
     * Section 8 — Payment Terms Amendment Agreement. Unlike every other
     * document type, this one's content comes entirely from a single
     * `amendments` row (frozen at request time — original_terms_snapshot
     * — plus the amended terms typed in alongside it), not from
     * DocumentDataAssembler::assemble()'s live order snapshot: an
     * amendment is a legal record of what changed and when, so it must
     * render the same way even if the order's live data moves on
     * afterwards. Can only be called after MD approval (enforced by
     * AmendmentController, not here) — this method just renders whatever
     * status the amendment is in.
     */
    public static function generateAmendment(int $amendmentId, int $generatedByUserId): array
    {
        $stmt = Database::connection()->prepare('SELECT order_id FROM amendments WHERE id = :id');
        $stmt->execute(['id' => $amendmentId]);
        $orderId = (int) ($stmt->fetchColumn() ?: 0);
        return $orderId > 0
            ? OrderSnapshotService::within($orderId, fn (): array => self::generateAmendmentUnfrozen($amendmentId, $generatedByUserId))
            : self::generateAmendmentUnfrozen($amendmentId, $generatedByUserId);
    }

    private static function generateAmendmentUnfrozen(int $amendmentId, int $generatedByUserId): array
    {
        $amendment = AmendmentRepository::find($amendmentId);
        if (!$amendment) {
            throw new \RuntimeException("Amendment {$amendmentId} not found");
        }
        $orderId = (int) $amendment['order_id'];
        $order = OrderRepository::find($orderId);
        if (!$order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }

        $docTypeId = self::documentTypeIdFor('AMD');
        if (!$docTypeId) {
            throw new \RuntimeException('AMD document type is not seeded.');
        }

        $snapshot = $amendment['original_terms_snapshot'] ?? [];
        $company = DocumentDataAssembler::companyBlock();
        $assets = DocumentDataAssembler::assetsBlock();
        $signatory = DocumentDataAssembler::signatoryBlock($docTypeId);

        $context = [
            'company' => $company,
            'assets'  => $assets,
            'signatory' => $signatory,
            'order'   => ['incoterm_code' => null], // suppresses the default header incoterm chip — not relevant to a legal amendment record
            'doc_title' => self::titleFor('AMD'),
            'section1_title' => self::section1TitleFor('AMD'),
            'watermark' => self::draftWatermark(),
            'meta' => [
                'document_reference' => $amendment['amendment_reference'],
                'revision_number'    => 0,
                'revision_label'     => '',
                'generated_date'     => (new \DateTimeImmutable())->format('d F Y'),
            ],
            'amendment' => [
                'amendment_reference' => $amendment['amendment_reference'],
                'buyer_inquiry_ref'    => $amendment['buyer_inquiry_ref'],
                'order_reference'      => $amendment['order_reference'], // D-342: printed by the products amendment only
                'effective_from'       => DocumentDataAssembler::formatDate($amendment['effective_from']),
                'reason'               => $amendment['reason'],
                'requested_by'         => $amendment['requested_by'] === 'importer' ? 'The Importer' : 'NexaCrest International Private Limited',
                'md_approved_at'       => DocumentDataAssembler::formatDate($amendment['md_approved_at']),
                'original' => [
                    'quotation_ref'    => $snapshot['quotation_ref'] ?? null,
                    'quotation_date'   => $snapshot['quotation_date'] ?? null,
                    'pi_ref'           => $snapshot['pi_ref'] ?? null,
                    'pi_date'          => $snapshot['pi_date'] ?? null,
                    'oc_ref'           => $snapshot['oc_ref'] ?? null,
                    'product_summary'  => $snapshot['product_summary'] ?? null,
                    'total_fob_value'  => $snapshot['total_fob_value'] ?? null,
                    'advance_terms_text' => $snapshot['advance_terms_text'] ?? null,
                    'advance_amount'   => $snapshot['advance_amount'] ?? null,
                    'balance_terms_text' => $snapshot['balance_terms_text'] ?? null,
                    'balance_amount'   => $snapshot['balance_amount'] ?? null,
                    'freight_terms'    => $snapshot['freight_terms'] ?? null,
                    'currency'         => $snapshot['currency'] ?? null,
                    'port_of_loading'  => $snapshot['port_of_loading'] ?? null,
                    'incoterm_label'   => $snapshot['incoterm_label'] ?? null,
                    'lut_number'       => $snapshot['lut_number'] ?? null,
                    'gstin'            => $snapshot['gstin'] ?? null,
                    'iec_pan'          => $snapshot['iec_pan'] ?? null,
                ],
                'amended' => [
                    // The amendments table stores the amended ADVANCE side as
                    // a percentage + amount only (no separate free-text
                    // trigger-condition column) — real-world amendments per
                    // the spec's own example almost always renegotiate the
                    // BALANCE side, not the advance trigger condition, so the
                    // advance description below reuses the original PI's
                    // trigger wording (frozen in the snapshot) with just the
                    // percentage swapped in. Any wording change beyond the
                    // percentage belongs in the Reason field, which prints
                    // in full on this document.
                    'advance_pct'      => $amendment['amended_advance_pct'],
                    'advance_terms_text' => $amendment['amended_advance_pct'] !== null
                        ? rtrim(rtrim(number_format((float) $amendment['amended_advance_pct'], 2), '0'), '.') . '% advance T/T on FOB Value ' . ($snapshot['advance_trigger_text'] ?? '')
                        : null,
                    'advance_amount'   => $amendment['amended_advance_amount'] !== null ? DocumentDataAssembler::formatMoney($amendment['amended_advance_amount']) : null,
                    'balance_terms'    => $amendment['amended_balance_terms'],
                    'balance_amount'   => $amendment['amended_balance_amount'] !== null ? DocumentDataAssembler::formatMoney($amendment['amended_balance_amount']) : null,
                ],
            ],
            'buyer' => [
                'company_legal_name' => $order['company_legal_name'],
                'billing_address'    => $order['billing_address'],
                'vat_eori_tax_no'    => $order['vat_eori_tax_no'],
                'contact_person'     => $order['contact_person'],
                'phone'              => $order['client_phone'],
                'email'              => $order['client_email'],
            ],
        ];

        $twig = self::twigEnvironment();
        // Owner decision D-342: a "Products & prices" amendment prints its own sections (products, effect on
        // payment, acceptance); the payment-terms amendment above prints exactly as before.
        if (($amendment['amendment_type'] ?? 'payment_terms') === 'products') {
            $context['doc_title'] = 'AMENDMENT — PRODUCTS & PRICES';
            $context['products_amendment'] = ProductsAmendmentService::documentBlock($amendment);
            $html = $twig->render('AMD/products_amendment.html.twig', $context);
        } else {
            $html = $twig->render('AMD/payment_terms_amendment.html.twig', $context);
        }
        $pdfBytes = self::renderPdf($html, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::folder($order, 'amendments', \App\Helpers\OrderStorage::segment((string) $amendment['amendment_reference']) . '/generated');
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        $amdUuidName = self::uuidFilename('pdf');
        $pdfPath = "{$targetDir}/{$amdUuidName}";
        file_put_contents($pdfPath, $pdfBytes);

        $pdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $pdfPath,
            $amdUuidName,
            'AMD ' . str_replace('/', '-', $amendment['amendment_reference']) . '.pdf',
            strlen($pdfBytes),
            'application/pdf',
            $generatedByUserId,
            false
        );

        $documentId = DocumentRepository::create(
            $orderId,
            $docTypeId,
            $amendment['amendment_reference'],
            0,
            $pdfFileId,
            null,
            $generatedByUserId,
            $signatory,
            $company
        );

        AmendmentRepository::attachDocument($amendmentId, $documentId);

        return ['document_id' => $documentId, 'pdf_file_id' => $pdfFileId];
    }

    /**
     * Point 2 follow-up (2026-09-30) — the internal-only "CA Financial
     * Annexure": every RODTEP/export-benefit claim and every expense
     * (ECGC insurance, inspection, CHA, transport, ...) linked to one
     * order, collected into one printable record for staff/CA use.
     *
     * This is a HARD, structural separation from every client-facing
     * document type, not a checkbox on an existing one:
     *   - Its own document_types row (CAFIN, category='internal') — the
     *     exact mechanism this app already uses to keep SUPPO/BLI/
     *     COOPREP/AMD/checklists out of DocumentRepository::
     *     customerFacingForOrder() (that query filters on
     *     category = 'customer_facing'), so this can never appear in the
     *     client portal's document list, whatever CaController does.
     *   - Its own Twig template (CAFIN/ca_financial_annexure.html.twig)
     *     that does NOT extend _layout.html.twig — deliberately no
     *     shared header/footer/signature-block markup with any buyer
     *     document, so it can never be visually mistaken for one even if
     *     it somehow ended up in the wrong hands. Carries a bright red
     *     "INTERNAL ONLY" banner top and bottom instead.
     *   - Stored under the order's own "internal-ca" path segment, not
     *     alongside stage-based generated documents.
     *   - file_store.internal_only = true (same flag content-parity
     *     DOCX renders already use) and excluded from the general
     *     dossier ZIP (OrderController::downloadDossier()) so a staff
     *     member holding only the broad manage_orders permission can't
     *     pull it in bulk — DocumentController::download() separately
     *     requires ca_module_view specifically for this one document
     *     type before serving it.
     *
     * Owner request (2026-10-27): available whenever it is wanted — no
     * per-order "enable" step any more (the ca_internal_doc_manage
     * permission on the route is what guards it). No stage-gate or
     * locked-order check: unlike buyer documents, this one is often only
     * generated well after an order has closed (RODTEP can take months
     * to actually be credited), so it must remain generatable regardless
     * of the order's own lifecycle state.
     */
    public static function generateCaInternalAnnexure(int $orderId, int $generatedByUserId): array
    {
        return OrderSnapshotService::within($orderId, fn (): array => self::generateCaInternalAnnexureUnfrozen($orderId, $generatedByUserId));
    }

    private static function generateCaInternalAnnexureUnfrozen(int $orderId, int $generatedByUserId): array
    {
        $order = OrderRepository::find($orderId);
        if (!$order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }

        $docTypeId = self::documentTypeIdFor('CAFIN');
        if (!$docTypeId) {
            throw new \RuntimeException('CAFIN document type is not seeded.');
        }

        // Owner request (2026-10-27, approved mockup, confirmed twice): the
        // complete order snapshot, A to F — see CaFinancialSnapshotService.
        $snapshot = \App\Services\CaFinancialSnapshotService::build($orderId);

        $revisionNumber = ReferenceNumberService::nextDocumentRevisionNumber($orderId, $docTypeId);
        $existing = DocumentRepository::findLatestForOrderAndType($orderId, $docTypeId);
        $documentReference = $existing['document_reference'] ?? ReferenceNumberService::generateDocumentRef($docTypeId);

        $context = [
            'company' => DocumentDataAssembler::companyBlock(),
            'order' => [
                'order_reference' => $order['order_reference'],
                'company_legal_name' => $order['company_legal_name'],
            ],
            'meta' => [
                'document_reference' => $documentReference,
                'revision_number'    => $revisionNumber,
                'generated_date'     => (new \DateTimeImmutable())->format('d F Y H:i'),
                'generated_by_name'  => \App\Repositories\UserRepository::findById($generatedByUserId)['name'] ?? 'Unknown',
            ],
            'snapshot' => $snapshot,
        ];

        $twig = self::twigEnvironment();
        $html = $twig->render('CAFIN/ca_financial_annexure.html.twig', $context);
        $pdfBytes = self::renderPdf($html, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::forGeneratedDocument($order, 'CAFIN');
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filenameSafeReference = str_replace('/', '-', $documentReference);
        $uuidName = self::uuidFilename('pdf');
        $pdfPath = "{$targetDir}/{$uuidName}";
        file_put_contents($pdfPath, $pdfBytes);

        $pdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $pdfPath,
            $uuidName,
            "CAFIN {$filenameSafeReference} (INTERNAL ONLY - not for client).pdf",
            strlen($pdfBytes),
            'application/pdf',
            $generatedByUserId,
            true // internal_only — never emailed/sent to buyer, never in the client portal
        );

        $documentId = DocumentRepository::create(
            $orderId,
            $docTypeId,
            $documentReference,
            $revisionNumber,
            $pdfFileId,
            null,
            $generatedByUserId
        );

        return [
            'document_id'        => $documentId,
            'document_reference' => $documentReference,
            'revision_number'    => $revisionNumber,
            'pdf_file_id'        => $pdfFileId,
        ];
    }

    /**
     * docs/schema.sql Section BC — the Bill of Lading Endorsement print.
     * Unlike CAFIN above, this one IS a genuine buyer-facing document
     * (category='customer_facing' — it carries the exact "Pay to the
     * order of (Consignee)" / BL / vessel / PI / CI detail staff are
     * about to physically write/stamp onto each of the 3 original BLs
     * before couriering them to the buyer), so it is deliberately left
     * visible to DocumentRepository::customerFacingForOrder() and the
     * client portal, never excluded the way CAFIN/BLI/SUPPO are.
     *
     * It skips the normal draft->review->approve cycle: DocumentRepository
     * ::create() always starts a document at status='draft', so this
     * calls markApproved() immediately afterwards — there is no
     * meaningful second-person review step for a mechanical restatement
     * of data staff already entered and confirmed on the CRUD form
     * (OrderBlEndorsementRepository) one step earlier on the order page.
     *
     * Refused unless that CRUD row already exists for this order (staff
     * must save BL Number/Vessel-Voyage/Ports/Date of Endorsement first).
     */
    public static function generateBlEndorsement(int $orderId, int $generatedByUserId): array
    {
        return OrderSnapshotService::within($orderId, fn (): array => self::generateBlEndorsementUnfrozen($orderId, $generatedByUserId));
    }

    private static function generateBlEndorsementUnfrozen(int $orderId, int $generatedByUserId): array
    {
        $order = OrderRepository::find($orderId);
        if (!$order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }

        $endorsement = \App\Repositories\OrderBlEndorsementRepository::find($orderId);
        if (!$endorsement) {
            throw new \RuntimeException("BL Endorsement details have not been saved for order {$orderId} yet.");
        }

        $docTypeId = self::documentTypeIdFor('BLE');
        if (!$docTypeId) {
            throw new \RuntimeException('BLE document type is not seeded.');
        }

        $consignee = DocumentDataAssembler::resolveConsignee($order);
        $piDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'PI');
        $ciDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'CI');
        $signatory = DocumentDataAssembler::signatoryBlock($docTypeId);

        $revisionNumber = ReferenceNumberService::nextDocumentRevisionNumber($orderId, $docTypeId);
        $existing = DocumentRepository::findLatestForOrderAndType($orderId, $docTypeId);
        $documentReference = $existing['document_reference'] ?? ReferenceNumberService::generateDocumentRef($docTypeId);

        $context = [
            'company' => DocumentDataAssembler::companyBlock(),
            'assets' => DocumentDataAssembler::assetsBlock(),
            'order' => [
                'order_reference' => $order['order_reference'],
            ],
            'meta' => [
                'document_reference' => $documentReference,
                'revision_number'    => $revisionNumber,
                'generated_date'     => (new \DateTimeImmutable())->format('d F Y'),
            ],
            'consignee' => $consignee,
            'endorsement' => [
                'bl_number'           => $endorsement['bl_number'],
                'vessel_voyage'       => $endorsement['vessel_voyage'],
                'port_of_loading'     => $endorsement['port_of_loading'],
                'port_of_discharge'   => $endorsement['port_of_discharge'],
                'date_of_endorsement' => $endorsement['date_of_endorsement']
                    ? (new \DateTimeImmutable($endorsement['date_of_endorsement']))->format('d F Y')
                    : null,
            ],
            'pi_reference' => $piDoc['document_reference'] ?? null,
            'ci_reference' => $ciDoc['document_reference'] ?? null,
            'signatory' => $signatory,
        ];

        $twig = self::twigEnvironment();
        $html = $twig->render('BLE/bl_endorsement.html.twig', $context);
        $pdfBytes = self::renderPdf($html, $context);

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = $storageBase . '/' . \App\Helpers\OrderStorage::forGeneratedDocument($order, 'BLE');
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filenameSafeReference = str_replace('/', '-', $documentReference);
        $uuidName = self::uuidFilename('pdf');
        $pdfPath = "{$targetDir}/{$uuidName}";
        file_put_contents($pdfPath, $pdfBytes);

        $pdfFileId = FileStoreRepository::insertGenerated(
            null,
            $orderId,
            null,
            $pdfPath,
            $uuidName,
            "BLE {$filenameSafeReference}.pdf",
            strlen($pdfBytes),
            'application/pdf',
            $generatedByUserId,
            false
        );

        $documentId = DocumentRepository::create(
            $orderId,
            $docTypeId,
            $documentReference,
            $revisionNumber,
            $pdfFileId,
            null,
            $generatedByUserId,
            $signatory
        );
        DocumentRepository::markApproved($documentId, $pdfFileId);
        EmailDispatchService::markSentIfMailDisabled($documentId);

        return [
            'document_id'        => $documentId,
            'document_reference' => $documentReference,
            'revision_number'    => $revisionNumber,
            'pdf_file_id'        => $pdfFileId,
        ];
    }

    private static function twigEnvironment(): TwigEnvironment
    {
        $loader = new TwigFilesystemLoader(dirname(__DIR__, 2) . '/templates');
        $twig = new TwigEnvironment($loader, [
            'cache' => false, // Bluehost-shared-hosting-safe default; enable a cache dir once storage permissions are confirmed
            'autoescape' => 'html',
        ]);
        // 90-item backlog Phase 5: renders a clause's **bold**/*italic*/
        // _underline_ markers (see App\Helpers\MarkdownLite's own
        // docblock) — is_safe because toHtml() already HTML-escapes
        // every segment itself before wrapping it, so Twig must not
        // escape it a second time.
        $twig->addFilter(new TwigFilter('markdown_lite', [MarkdownLite::class, 'toHtml'], ['is_safe' => ['html']]));
        return $twig;
    }

    private static function templateFileFor(string $code): string
    {
        return match ($code) {
            'QT' => 'QT/quotation.html.twig',
            'ANNEXA' => 'ANNEXA/annexure.html.twig',
            'PI' => 'PI/proforma_invoice.html.twig',
            'OC' => 'OC/order_confirmation.html.twig',
            'BUYERPO' => 'BUYERPO/buyer_po.html.twig',
            'SUPPO' => 'SUPPO/supplier_po.html.twig',
            'FDN' => 'FDN/freight_debit_note.html.twig',
            'PL' => 'PL/packing_list.html.twig',
            'BLI' => 'BLI/bl_instruction.html.twig',
            'CI' => 'CI/commercial_invoice.html.twig',
            'ESI' => 'ESI/export_service_invoice.html.twig',
            'COOPREP' => 'COOPREP/coo_prep.html.twig',
            'AMD' => 'AMD/payment_terms_amendment.html.twig',
            default => throw new \RuntimeException("No template mapped for document type {$code}"),
        };
    }

    /**
     * Document fidelity rebuild (2026-09-21): the real source templates
     * (the .docx files NexaCrest actually hands a buyer, and uses offline
     * to build one by hand) set every run to "Aptos" — Microsoft's current
     * Office default, not freely redistributable and not installed on any
     * Bluehost/VPS host this app will ever run on. Carlito (SIL Open Font
     * License, bundled in app/assets/fonts/) is the closest freely
     * redistributable substitute available — same humanist-sans category
     * Microsoft's own Calibri/Aptos lineage sits in. Registering it AS the
     * "Aptos" family name (rather than changing every template's CSS to
     * say "Carlito") means: every template can keep writing
     * font-family:'Aptos' to stay literally traceable to the source
     * template's own font choice, this embedded copy is what actually
     * renders regardless of what's installed on the host, and if a real
     * licensed Aptos ever gets installed server-side under this exact
     * family name, DOMPDF's registration below still wins — so nothing
     * silently changes without a deliberate code edit.
     */
    private static function registerDocumentFonts(Dompdf $dompdf): void
    {
        $fontDir = dirname(__DIR__, 2) . '/assets/fonts';
        $metrics = $dompdf->getFontMetrics();
        // data:// URIs, not file:// paths — DOMPDF's file:// protocol rule
        // enforces its own chroot (defaults to the dompdf package's own
        // vendor directory), which would reject anything under this app's
        // own assets/ folder. data:// carries no such restriction and is
        // the same technique this app already uses for the logo/seal
        // images (see DocumentDataAssembler::assetsBlock()'s *_data_uri
        // fields) — one consistent way to hand DOMPDF a local file.
        foreach ([
            ['normal', 'normal', 'Carlito-Regular.ttf'],
            ['normal', 'bold', 'Carlito-Bold.ttf'],
            ['italic', 'normal', 'Carlito-Italic.ttf'],
            ['italic', 'bold', 'Carlito-BoldItalic.ttf'],
        ] as [$style, $weight, $file]) {
            $uri = 'data://font/ttf;base64,' . base64_encode((string) file_get_contents("{$fontDir}/{$file}"));
            $metrics->registerFont(['family' => 'Aptos', 'style' => $style, 'weight' => $weight], $uri);
        }
    }

    /**
     * Owner decision D-257 Phase 2: a self-contained page (the Domestic Trade
     * documents) through the same PDF renderer and running footer as every
     * other document. The export documents do not use this.
     */
    /** @param array<string,mixed>|null $watermark D-501: the watermark whose logo is drawn on every page (finalWatermark()) */
    public static function renderStandalonePdf(string $html, ?string $reference, ?array $watermark = null): string
    {
        return self::renderPdf($html, ['meta' => ['document_reference' => $reference]] + ($watermark !== null ? ['watermark' => $watermark] : []));
    }

    /**
     * D-501 (owner 5 Dec 2026, confirmed twice): the watermark TEXT layer for a document whose HTML is not built on
     * _layout.html.twig (the associate agreement PDF) — the same CSS as the layout. The logo is drawn per page by
     * renderStandalonePdf(…, $watermark).
     *
     * @param array<string,mixed> $wm
     * @return array{style: string, div: string}
     */
    public static function watermarkTextHtml(array $wm): array
    {
        if (empty($wm['enabled']) || empty($wm['show_text'])) {
            return ['style' => '', 'div' => ''];
        }
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        // D-520: centred on the logo (the agreement PDF's @page margin is 12.7 mm top, 15 mm left).
        return ['style' => self::watermarkTextCss($wm, 48.0, 56.69),
            'div' => '<div class="watermark-text"><table><tr><td>' . $e($wm['text']) . '</td></tr></table></div>'];
    }

    private static function renderPdf(string $html, array $context = []): string
    {
        $options = new DompdfOptions();
        $options->set('isRemoteEnabled', false); // security: never fetch remote resources into a generated PDF
        $options->set('defaultFont', 'Aptos');
        // registerFont() below doesn't just read the source TTFs — it also
        // WRITES its own converted copy + metrics cache to fontDir/fontCache.
        // Left at DOMPDF's default, that's inside app/vendor/dompdf/dompdf/
        // itself: on Bluehost, vendor/ is a delivered, not-necessarily-writable
        // tree (and even where it is writable, generated cache files don't
        // belong inside a vendor snapshot). storage/ is this app's one
        // guaranteed-writable directory (STORAGE_BASE_PATH), so the cache
        // goes there instead — same reasoning as every generated PDF/DOCX
        // already living under storage/, not under app/.
        $fontCacheDir = rtrim(Env::storageBasePath(), '/') . '/font_cache';
        if (!is_dir($fontCacheDir)) {
            mkdir($fontCacheDir, 0755, true);
        }
        $options->setFontDir($fontCacheDir);
        $options->setFontCache($fontCacheDir);
        $dompdf = new Dompdf($options);
        self::registerDocumentFonts($dompdf);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        self::addRunningHeaderFooter($dompdf, $context);
        return $dompdf->output();
    }

    /**
     * External QA report L-04: CSS `position: fixed` (the Twig layout's own
     * .watermark-image/.watermark-text + a running footer would have been)
     * is not reliable for a REPLACED element (an <img>) across every page
     * in DOMPDF — confirmed exactly as reported: with watermark mode
     * 'both', the logo painted on page 1 only, continuation pages got
     * neither the logo nor any document reference at all (the only place
     * the reference appears is the doc-header table, an ordinary in-flow
     * element that only exists once, on page 1).
     *
     * Canvas::page_script() runs its callback once per ACTUAL final page,
     * after pagination is complete — this is DOMPDF's own documented
     * mechanism for a guaranteed-repeating header/footer, unaffected by
     * the replaced-element bug above. Used here for both the new running
     * footer (reference + page x/y) and the watermark logo image itself;
     * the CSS watermark-text layer is left as-is since the report never
     * reported it missing, only the image.
     */
    private static function addRunningHeaderFooter(Dompdf $dompdf, array $context): void
    {
        $documentReference = $context['meta']['document_reference'] ?? null;
        $watermark = $context['watermark'] ?? [];
        $footerFont = $dompdf->getFontMetrics()->getFont('Aptos', 'normal');

        $dompdf->getCanvas()->page_script(static function (int $pageNumber, int $pageCount, $canvas) use ($documentReference, $footerFont, $watermark) {
            $pageWidth = $canvas->get_width();
            $pageHeight = $canvas->get_height();

            if ($documentReference !== null && $documentReference !== '') {
                $canvas->text(42.5, $pageHeight - 24, "{$documentReference}  —  Page {$pageNumber} of {$pageCount}", $footerFont, 8, [0.35, 0.37, 0.45]);
            }

            if (!empty($watermark['enabled']) && !empty($watermark['show_image']) && !empty($watermark['image_data_uri'])) {
                $size = @getimagesize($watermark['image_data_uri']);
                $naturalW = ($size[0] ?? 0) > 0 ? $size[0] : 1;
                $naturalH = ($size[1] ?? 0) > 0 ? $size[1] : 1;
                $position = $watermark['image_position'] ?? 'center';
                $corner = in_array($position, ['top-left', 'top-right', 'bottom-left', 'bottom-right'], true);
                $w = $corner ? $pageWidth * 0.25 : $pageWidth * 0.50;
                $h = $w * ($naturalH / $naturalW);
                switch ($position) {
                    case 'top-left':     $x = 20;                   $y = 20;                    break;
                    case 'top-right':    $x = $pageWidth - $w - 20; $y = 20;                     break;
                    case 'bottom-left':  $x = 20;                   $y = $pageHeight - $h - 20;  break;
                    case 'bottom-right': $x = $pageWidth - $w - 20; $y = $pageHeight - $h - 20;   break;
                    default:             $x = $pageWidth * 0.25;    $y = $pageHeight * 0.35;
                }
                $canvas->set_opacity((float) ($watermark['image_opacity'] ?? 0.15));
                $canvas->image($watermark['image_data_uri'], $x, $y, $w, $h);
                $canvas->set_opacity(1.0);
            }
        });
    }

    /**
     * Document-fidelity internal DOCX — one PHPWord render method per
     * document type (App\Services\Docx\DocxDocumentBuilder), each mirroring
     * its own Twig template's sections/labels/colors via the shared
     * App\Services\Docx\DocxComponents toolkit, not a single generic body
     * (see class docblock and DocxDocumentBuilder's own docblock).
     */
    private static function renderDocx(string $path, string $documentTypeCode, array $context): void
    {
        \App\Services\Docx\DocxDocumentBuilder::render($path, $documentTypeCode, $context);
    }

    private static function titleFor(string $code): string
    {
        return match ($code) {
            'QT' => 'QUOTATION',
            'ANNEXA' => 'ANNEXURE A',
            'PI' => 'PROFORMA INVOICE',
            'OC' => 'ORDER CONFIRMATION',
            'BUYERPO' => 'PURCHASE ORDER',
            'SUPPO' => 'PURCHASE ORDER — MATERIAL PROCUREMENT',
            'FDN' => 'DEBIT NOTE',
            'PL' => 'PACKING LIST',
            'BLI' => 'BILL OF LADING INSTRUCTION SHEET',
            'CI' => 'COMMERCIAL INVOICE',
            'ESI' => 'EXPORT SERVICE INVOICE',
            'COOPREP' => 'COO PREPARATION SHEET',
            'AMD' => 'PAYMENT TERMS AMENDMENT AGREEMENT',
            default => $code,
        };
    }

    /**
     * Section 1 of every business document is always NexaCrest's own
     * company block (see _layout.html.twig) — only the heading above it
     * changes, because in a Supplier PO NexaCrest is the "buyer" of raw
     * material, not the "seller", and a Buyer PO calls NexaCrest the
     * "supplier". Wording is taken verbatim from each source template.
     */
    private static function section1TitleFor(string $code): string
    {
        return match ($code) {
            'BUYERPO' => 'SUPPLIER',
            'SUPPO' => 'BUYER (NexaCrest International Private Limited)',
            'FDN' => 'FROM (SELLER / EXPORTER)',
            'CI' => 'EXPORTER / SELLER',
            'ESI' => 'EXPORTER / SELLER',
            'BLI' => 'SHIPPER / EXPORTER (APPEARS ON BL EXACTLY AS WRITTEN)',
            'AMD' => 'PARTIES TO THIS AMENDMENT',
            'PL' => 'EXPORTER',
            default => 'SELLER / EXPORTER', // QT, PI, OC
        };
    }

    /**
     * Every named section number for $code, accounting for whether the
     * CONSIGNEE DETAILS / NOTIFY PARTY sections actually render this time
     * (see DocumentDataAssembler::sectionDisplayFlags() — "always show"
     * company settings, overridden the moment the section is genuinely
     * different from the Buyer). Replaces the old hardcoded
     * termsSectionNumberFor()/legalTermsSectionNumberFor() match
     * statements, which assumed both sections were always present —
     * since they can now be omitted, every later numbered section (and
     * the cross-referenced Legal Terms & Definitions section) has to
     * shift to match.
     *
     * $showConsignee/$showNotify are ignored for document types that
     * never carry these two sections in the first place (BUYERPO, SUPPO,
     * FDN, BLI, ANNEXA, COOPREP, AMD, ...) — those keep their historical
     * fixed numbers unchanged.
     *
     * @return array<string,int|null>
     */
    private static function sectionNumbers(string $code, bool $showConsignee, bool $showNotify): array
    {
        $slotsByType = [
            'QT' => ['product', 'shipping', 'payment', 'documents_provided'],
            'PI' => ['product', 'shipping', 'payment', 'bank', 'export_doc'],
            'OC' => ['order_summary', 'payment_status', 'production', 'documents_provided'],
            'PL' => ['product_summary', 'crate_breakdown', 'declaration'],
            'CI' => ['shipping_details', 'product', 'invoice_value', 'bank', 'documents_provided', 'declaration'],
        ];
        // QT/OC never carry a Notify Party section at all (Developer Spec
        // Section 6 — PI/PL/CI only), regardless of $showNotify.
        $hasNotifySlot = ['PI' => true, 'PL' => true, 'CI' => true];

        if (!isset($slotsByType[$code])) {
            // Not one of the 5 types with a toggleable Consignee/Notify
            // Party section — unaffected by either setting, same fixed
            // numbers as before this feature existed.
            return [
                'terms' => match ($code) {
                    'BUYERPO' => 5,
                    'SUPPO' => 6, // "6. QUALITY & INSPECTION" in the source template
                    default => 9,
                },
                'legal_terms' => match ($code) {
                    'FDN' => 7,
                    'BUYERPO' => 8,
                    'ANNEXA' => 8,
                    default => null,
                },
            ];
        }

        $n = 2; // "1." is always SELLER/EXPORTER; "2." is always BUYER DETAILS
        $numbers = ['buyer' => $n];
        $n++;
        if ($showConsignee) {
            $numbers['consignee'] = $n;
            $n++;
        }
        if (!empty($hasNotifySlot[$code]) && $showNotify) {
            $numbers['notify_party'] = $n;
            $n++;
        }
        foreach ($slotsByType[$code] as $slot) {
            $numbers[$slot] = $n;
            $n++;
        }

        // PL and CI never have Terms & Conditions clauses configured (see
        // resolveTerms()'s caller / termsSectionTitleFor()'s docblock) —
        // Legal Terms & Definitions follows the last visible named
        // section directly, with no number reserved for the
        // never-rendered Terms & Conditions heading, matching the
        // historical fixed numbering this replaces (PL legal_terms=8
        // right after Declaration=7; CI legal_terms=11 right after
        // Declaration=10 — never terms+1).
        if (in_array($code, ['PL', 'CI'], true)) {
            $numbers['terms'] = $n;
            $numbers['legal_terms'] = $n;
        } else {
            $numbers['terms'] = $n;
            $numbers['legal_terms'] = $n + 1;
        }
        return $numbers;
    }

    private static function termsSectionTitleFor(string $code): string
    {
        // The real Order Confirmation template calls this section "ORDER
        // CONDITIONS", and the Supplier PO calls it "QUALITY & INSPECTION"
        // — wording differences preserved from each source document, not
        // an inconsistency. PL/FDN/CI/BLI/COOPREP have no clauses linked
        // to them (see seed.sql), so `terms` comes back empty and
        // _layout.html.twig's `{% if terms %}` guard skips this section
        // for them entirely rather than showing an empty heading.
        return match ($code) {
            'OC' => 'ORDER CONDITIONS',
            'SUPPO' => 'QUALITY & INSPECTION',
            default => 'TERMS & CONDITIONS',
        };
    }

    /** @return string[] fully-substituted clause text, in order */
    private static function resolveTerms(string $documentTypeCode, array $data, ?string $balanceTriggerOption = null): array
    {
        $clauses = TermsClauseRepository::forDocumentTypeCodeAndGroup($documentTypeCode, 'standard', $balanceTriggerOption, $data['category_documents']['clause_sets'] ?? null);
        return array_map(
            static fn(array $c) => strtr($c['text'], self::clauseTextReplacements($data, $documentTypeCode)),
            $clauses
        );
    }

    /**
     * Legal Terms (red box) / Definitions (blue box) — Section [N] of
     * every buyer-facing document (never BLI). Same admin-editable
     * tc_clauses table as resolveTerms() above, filtered to
     * clause_group instead of 'standard', and run through the same
     * placeholder substitution for consistency even though neither
     * group's seeded text currently uses one.
     *
     * @return array<int, array{title:string, text:string}>
     */
    private static function resolveClauseGroup(string $documentTypeCode, string $clauseGroup, array $data, ?string $balanceTriggerOption): array
    {
        $clauses = TermsClauseRepository::forDocumentTypeCodeAndGroup($documentTypeCode, $clauseGroup, $balanceTriggerOption, $data['category_documents']['clause_sets'] ?? null);
        $replacements = self::clauseTextReplacements($data, $documentTypeCode);
        return array_map(
            static fn(array $c) => ['title' => $c['title'], 'text' => strtr($c['text'], $replacements)],
            $clauses
        );
    }

    /** @return array<string,string> */
    private static function clauseTextReplacements(array $data, string $documentTypeCode = ''): array
    {
        $tolerance = CompanySettingsRepository::get('quantity_shortfall_tolerance_pct') ?? '5';
        $quotationValidityDays = CompanySettingsRepository::get('quotation_validity_days') ?? '30';
        $piValidityDays = CompanySettingsRepository::get('pi_validity_days') ?? '15';

        return [
            // Owner decision (2026-10-28): with no advance (e.g. Letter of
            // Credit) the PI Validity clause doesn't ask the buyer to
            // "initiate the 0% advance payment". strtr() matches this longer
            // key before {advance_pct}.
            ' and initiate the {advance_pct}% advance payment' => empty($data['financial']['has_advance']) ? '' : ' and initiate the ' . $data['financial']['advance_pct'] . '% advance payment',
            // Owner decision (2026-10-28): on a QT / PI with no advance the
            // Production Commencement clause no longer waits for a "0% advance
            // payment" — production follows the Letter of Credit (or the
            // buyer's written acceptance on other no-advance terms).
            "after {advance_pct}% advance payment is received and CLEARED in NexaCrest's bank account" => (!in_array($documentTypeCode, ['QT', 'PI'], true) || !empty($data['financial']['has_advance']))
                ? 'after ' . $data['financial']['advance_pct'] . "% advance payment is received and CLEARED in NexaCrest's bank account"
                : ((($data['financial']['payment_method'] ?? null) === 'LC') ? "after the Letter of Credit is opened and confirmed by NexaCrest's bank" : "after the Buyer's written acceptance of this document"),
            // Owner decision (2026-10-28): the Quotation's bank-details and
            // quantity notices don't speak of an "advance payment" when the
            // order has none.
            'Bank details for advance payment' => empty($data['financial']['has_advance']) ? 'Bank details for payment' : 'Bank details for advance payment',
            'bank details for advance payment' => empty($data['financial']['has_advance']) ? 'bank details for payment' : 'bank details for advance payment',
            'Total order value and advance payment amount will be confirmed' => empty($data['financial']['has_advance']) ? 'Total order value will be confirmed' : 'Total order value and advance payment amount will be confirmed',
            '{tolerance}'                => rtrim(rtrim($tolerance, '0'), '.'),
            '{advance_pct}'              => $data['financial']['advance_pct'],
            '{balance_pct}'              => $data['financial']['balance_pct'],
            '{quotation_validity_days}'  => $quotationValidityDays,
            '{pi_validity_days}'         => $piValidityDays,
            // Owner decision D-331 (11 Nov 2026, confirmed twice): the T/T definition names the bank
            // from Settings › Company › Bank name (the document's own company snapshot), not fixed text.
            '{bank_name}'                => (string) ($data['company']['bank_name'] ?? ''),
        ];
    }

    /**
     * Section number of "LEGAL TERMS & DEFINITIONS" per document type —
     * matches the real position of that section in each type's own
     * numbering (NexaCrest_Developer_Spec.txt Section 3), not a fixed
     * constant across all of them, since some documents (PI/CI) carry
     * more preceding sections than others. null = this document type
     * never gets the section at all (BLI, and every internal-only type:
     * SUPPO/COOPREP/AMD/CAFIN/CHECKLIST* — none of those are buyer-facing
     * contracts, so there is nothing here for a buyer to need defined).
     */
    /**
     * Spec Section 14 — "PDF filenames = UUIDs — never guessable." The
     * folder path (clients/{client}/{order}/{step}/generated/ — see
     * App\Helpers\OrderStorage) stays
     * human-navigable — that's just organization, never web-reachable
     * since storage/ sits outside public_html/ — but the leaf filename
     * itself must not be derivable from the document reference the way
     * `qt_SC-QT-2026-1809001_rev0.pdf` is. FileStoreRepository::find()'s
     * caller only ever reads `server_path` from the DB row (never
     * reconstructs it), and downloads present `original_filename` for
     * Content-Disposition, so this is a pure storage-layer change with no
     * effect on what a user sees or downloads.
     */
    private static function uuidFilename(string $extension): string
    {
        return bin2hex(random_bytes(16)) . '.' . $extension;
    }
}
