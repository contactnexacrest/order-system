'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const nunjucks = require('nunjucks');

const env = require('../config/env');
const orderStorage = require('../helpers/orderStorage');
const documentImageOptimizer = require('../helpers/documentImageOptimizer');
const db = require('../config/db');
const amendmentRepository = require('../repositories/amendmentRepository');
const companySettingsRepository = require('../repositories/companySettingsRepository');
const documentRepository = require('../repositories/documentRepository');
const fileStoreRepository = require('../repositories/fileStoreRepository');
const orderBlEndorsementRepository = require('../repositories/orderBlEndorsementRepository');
const orderRepository = require('../repositories/orderRepository');
const orderStageRepository = require('../repositories/orderStageRepository');
const orderSupplierPoRepository = require('../repositories/orderSupplierPoRepository');
const termsClauseRepository = require('../repositories/termsClauseRepository');
const userRepository = require('../repositories/userRepository');
const documentDataAssembler = require('./documentDataAssembler');
const orderSnapshotService = require('./orderSnapshotService');
const emailDispatchService = require('./emailDispatchService');
const markdownLite = require('../helpers/markdownLite');
const { renderPdfFromHtml } = require('./pdfRenderService');
const docxDocumentBuilder = require('./docx/docxDocumentBuilder');

/**
 * Nunjucks -> Puppeteer/Chromium (buyer-facing PDF, always) and, when
 * docx_generation_settings.is_enabled for that document type, also -> the
 * `docx` npm package (internal-only DOCX, content-parity not pixel-parity
 * — the PDF is what carries visual fidelity; matches the PHP build's
 * Twig+Dompdf / Twig+PHPWord split, see README's Phase B scope note).
 */
const TEMPLATES_DIR = path.join(__dirname, '..', '..', 'templates');

/**
 * Thrown by generate() when an order is locked or the target document
 * type's stage hasn't unlocked yet — a distinct type (rather than a plain
 * Error) so the controller can show its message to the user directly
 * instead of the generic "check the server log" treatment every other
 * generation failure gets. The message itself is always safe to show: it
 * only ever describes order/stage state, never internal detail.
 */
class StageGateBlockedError extends Error {}

let njkEnv = null;
function templatesEnvironment() {
  if (njkEnv) return njkEnv;
  njkEnv = new nunjucks.Environment(new nunjucks.FileSystemLoader(TEMPLATES_DIR, { noCache: true }), {
    autoescape: true,
  });
  // Twig's |date('d F Y') — only ever called with that one format string in
  // these templates, so the format argument is accepted but ignored.
  njkEnv.addFilter('date', (value) => documentDataAssembler.formatDate(value));
  // Nunjucks ships its OWN built-in `nl2br`, but it only copies the input's
  // existing "safe" mark onto its output (nunjucks/src/filters.js) rather
  // than marking freshly-inserted <br /> tags safe itself — since
  // annexure_products text is a plain unmarked string, autoescape then
  // re-escapes those tags into literal "<br />" text on the page. This
  // override matches server.js's app-views environment: escape first
  // (autoescape is on globally, so this filter must do its own escaping
  // since it returns markup), then turn newlines into <br>, then mark safe.
  njkEnv.addFilter('nl2br', (value) => {
    const escaped = nunjucks.runtime.suppressValue(value == null ? '' : String(value), true);
    return new nunjucks.runtime.SafeString(escaped.replace(/\r\n|\r|\n/g, '<br>\n'));
  });
  // Twig's |split(delimiter, limit) — used by BUYERPO to pull the bold
  // "LABEL:" lead-in off an already-fully-substituted T&C clause string
  // (see resolveTerms()'s output shape) for its own bold-label rendering.
  njkEnv.addFilter('split', (value, delimiter, limit) => {
    const parts = String(value == null ? '' : value).split(delimiter);
    if (limit && parts.length > limit) {
      return parts.slice(0, limit - 1).concat(parts.slice(limit - 1).join(delimiter));
    }
    return parts;
  });
  // Twig's |format() (sprintf) — only used by CAFIN/ca_financial_annexure.njk
  // so far, and only with the two directives that template needs: %.Nf
  // (fixed-decimal money) and %0Nd (zero-padded revision number).
  njkEnv.addFilter('format', (fmt, ...args) => {
    let i = 0;
    return String(fmt).replace(/%(0?)(\d*)(?:\.(\d+))?([df])/g, (match, zeroFlag, width, precision, type) => {
      const val = args[i++];
      if (type === 'f') {
        const p = precision !== undefined ? parseInt(precision, 10) : 6;
        return Number(val).toFixed(p);
      }
      let s = String(Math.trunc(Number(val)));
      const w = width ? parseInt(width, 10) : 0;
      if (zeroFlag && s.length < w) {
        s = '0'.repeat(w - s.length) + s;
      }
      return s;
    });
  });
  // 90-item backlog Phase 5: renders a clause's **bold**/*italic*/
  // _underline_ markers (see src/helpers/markdownLite.js's own
  // docblock) — wrapped SafeString because toHtml() already
  // HTML-escapes every segment itself before wrapping it, so Nunjucks
  // must not escape it a second time.
  njkEnv.addFilter('markdown_lite', (value) => new nunjucks.runtime.SafeString(markdownLite.toHtml(value)));
  return njkEnv;
}

let fontsBlockCache = null;

/**
 * Document fidelity rebuild (2026-09-21): the real source templates set
 * every run to "Aptos" — Microsoft's current Office default, not freely
 * redistributable and not installed on any VPS this app will ever run on.
 * Carlito (SIL Open Font License, bundled in app/assets/fonts/) is the
 * closest freely redistributable substitute — same humanist-sans category
 * Microsoft's own Calibri/Aptos lineage sits in. Puppeteer/Chromium has no
 * "chroot" restriction the way DOMPDF does (see the PHP stack's
 * registerDocumentFonts() for that story) — a plain @font-face pointing at
 * a data: URI is all it needs, embedded directly in the same self-contained
 * HTML string as the logo/seal images (see documentDataAssembler.assetsBlock()),
 * so page.setContent() still has nothing external to fetch. Read once and
 * cached in memory — these 4 files never change while the process is
 * running, and re-reading + re-base64-encoding ~2.5MB on every single
 * document generation would be pure waste in a long-lived Node process.
 */
function fontsBlock() {
  if (fontsBlockCache) return fontsBlockCache;
  const fontDir = path.join(__dirname, '..', '..', 'assets', 'fonts');
  const toDataUri = (file) => `data:font/ttf;base64,${fs.readFileSync(path.join(fontDir, file)).toString('base64')}`;
  fontsBlockCache = {
    regular_data_uri: toDataUri('Carlito-Regular.ttf'),
    bold_data_uri: toDataUri('Carlito-Bold.ttf'),
    italic_data_uri: toDataUri('Carlito-Italic.ttf'),
    bolditalic_data_uri: toDataUri('Carlito-BoldItalic.ttf'),
  };
  return fontsBlockCache;
}

/** D-262: runs with the order's frozen company values and clauses once its PI is approved (no-op before). */
async function generate(orderId, documentTypeCode, generatedByUserId, signatoryOverrideUserId = null, generateDocx = false, allowOverride = false, documentDate = null) {
  return orderSnapshotService.within(orderId, () => generateUnfrozen(orderId, documentTypeCode, generatedByUserId, signatoryOverrideUserId, generateDocx, allowOverride, documentDate));
}

async function generateUnfrozen(orderId, documentTypeCode, generatedByUserId, signatoryOverrideUserId = null, generateDocx = false, allowOverride = false, documentDate = null) {
  const docType = await findDocumentType(documentTypeCode);
  if (!docType) {
    throw new Error(`Unknown document type: ${documentTypeCode}`);
  }

  const order = await orderRepository.find(orderId);
  if (!order) {
    throw new Error(`Order ${orderId} not found`);
  }

  // Real, dangerous gap this closes (found 2026-09-25): the order-detail
  // view only ever hides a "Generate"/"Regenerate" button once the order
  // is locked/complete or the relevant stage hasn't unlocked yet —
  // generate() itself never checked either condition, so posting the
  // route directly (or a bug in the view's own condition) could still
  // generate ANY document type at ANY time, including regenerating an
  // early-stage document (QT, PI, ...) after the order has already closed.
  // allowOverride is the one deliberately narrow escape hatch — callers
  // must have already verified the caller holds edit_locked_data (Super
  // Admin bypasses this check automatically — see permissionService.can())
  // and captured a mandatory reason before setting it true; see
  // documentController.js's generate().
  if (!allowOverride) {
    if (order.is_locked) {
      throw new StageGateBlockedError(
        `Order #${orderId} is locked (status: ${order.status}) — documents can no longer be generated or regenerated for it. ` +
        'A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.'
      );
    }

    const requiredStage = stageSequenceFor(documentTypeCode);
    if (requiredStage !== null) {
      const stage = await orderStageRepository.findByOrderAndStageNumber(orderId, requiredStage);
      if (!stage || stage.status === 'locked') {
        throw new StageGateBlockedError(
          `Stage ${requiredStage} isn't open yet for order #${orderId} — ${documentTypeCode} can't be generated out of sequence. ` +
          'A user with the "Override locked data" permission can force this through with a reason if absolutely necessary.'
        );
      }
    }
  }

  // Real bug this fixes: orderRepository.setPiDates() existed but was never
  // called anywhere — every PI ever generated showed "VALID UNTIL * TBC" on
  // the document itself, and the PI-send email template's {pi_valid_until}
  // placeholder (docs/seed.sql) would render blank for every buyer.
  // pi_date/pi_valid_until mirror quotation_date/quotation_valid_until (set
  // at order creation) but can only be set here, at actual PI-generation
  // time — set (or reset, on a re-issued PI) every time a PI is generated
  // so the validity window always reflects the most recent issue.
  // Owner decision D-245 P2: no Quotation or PI while a line is below its floor (or has no price) without the MD's approval.
  if (documentTypeCode === 'QT' || documentTypeCode === 'PI') {
    const priceBlock = await require('./orderLinePricing').documentBlockReason(orderId, documentTypeCode);
    if (priceBlock !== null) throw new Error(priceBlock);
  }
  // Owner decision D-342: no PI, OC, Buyer PO or CI with a goods line above the price fixed by the approved Quotation.
  const lockBlock = await require('./priceLock').documentGuard(orderId, documentTypeCode);
  if (lockBlock !== null) throw new Error(lockBlock);
  // Owner decision D-336: a line "As per annexure" needs a product entry in the annexure that document prints.
  const annexureBlock = await require('./annexureChoice').blockReason(orderId, documentTypeCode);
  if (annexureBlock !== null) throw new Error(annexureBlock);
  if (documentTypeCode === 'PI') {
    const piValidityDays = parseInt((await companySettingsRepository.get('pi_validity_days')) || '15', 10);
    const fmt = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const today = new Date();
    const validUntil = new Date(today);
    validUntil.setDate(validUntil.getDate() + piValidityDays);
    await orderRepository.setPiDates(orderId, fmt(today), fmt(validUntil));
  }

  const data = await documentDataAssembler.assemble(orderId, documentTypeCode);

  const existing = await documentRepository.findLatestForOrderAndType(orderId, docType.id);
  // QA-5 CONC-04: reserved atomically, up front — see
  // referenceNumberService.nextDocumentRevisionNumber()'s docblock for why
  // a plain `existing.revision_number + 1` read (with the actual INSERT
  // not landing until after PDF/DOCX rendering finished) let two
  // concurrent regenerations of the same document silently share one
  // revision number.
  const revisionNumber = await require('./referenceNumberService').nextDocumentRevisionNumber(orderId, docType.id);

  // Client-facing revision (docs/schema.sql Section AH) — how many
  // documents of this (order, type) the client has actually already been
  // sent. Deliberately NOT derived from revisionNumber: staff can
  // regenerate as many times as needed to fix an internal mistake before
  // the first real send, and none of that churn should ever reach the
  // client as a jump from "Rev.00" to "Rev.09".
  const clientRevisionNumber = await documentRepository.countPriorSent(orderId, docType.id);

  const documentReference =
    (existing && existing.document_reference) ||
    (await preAssignedReferenceFor(documentTypeCode, orderId)) ||
    (await require('./referenceNumberService').generateDocumentRef(docType.id));

  const watermark = withRevisionStamp(await draftWatermark(), clientRevisionNumber, docType.category);
  const balanceTriggerOption = order.balance_trigger_option ?? null;
  const terms = await resolveTerms(documentTypeCode, data, balanceTriggerOption);
  const legalTerms = await resolveClauseGroup(documentTypeCode, 'legal_terms', data, balanceTriggerOption);
  const definitions = await resolveClauseGroup(documentTypeCode, 'definitions', data, balanceTriggerOption);
  const signatory = await documentDataAssembler.signatoryBlock(docType.id, signatoryOverrideUserId);

  const sectionNumbers = sectionNumbersFor(
    documentTypeCode,
    data.show_consignee_section ?? true,
    data.show_notify_party_section ?? true
  );

  const context = {
    fonts: fontsBlock(),
    ...data,
    meta: {
      document_reference: documentReference,
      revision_number: revisionNumber,
      revision_label: `Rev.${String(revisionNumber).padStart(2, '0')}`,
      client_revision_number: clientRevisionNumber,
      client_revision_label: clientRevisionLabel(clientRevisionNumber),
      // Owner request (2026-10-27): a date staff picked (the CI, to match the BL) prints instead of today.
      generated_date: documentDate ? documentDataAssembler.formatDate(documentDate) : formatNow(),
    },
    watermark,
    doc_title: titleFor(documentTypeCode),
    section1_title: section1TitleFor(documentTypeCode),
    section_numbers: sectionNumbers,
    terms,
    terms_section_number: sectionNumbers.terms,
    terms_section_title: termsSectionTitleFor(documentTypeCode),
    legal_terms_clauses: legalTerms,
    definition_clauses: definitions,
    legal_terms_section_number: sectionNumbers.legal_terms,
    signatory,
  };

  const twig = templatesEnvironment();
  const templateFile = templateFileFor(documentTypeCode);
  const html = twig.render(templateFile, context);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.forGeneratedDocument(order, documentTypeCode));
  fs.mkdirSync(targetDir, { recursive: true });

  // documentReference itself keeps its real "/" separators (that's the
  // correct on-document display format, e.g. SC/QT/2026/1809001) — but a
  // filename can't contain "/", so the download's displayed filename uses
  // a dash-joined version instead of the raw reference.
  const filenameSafeReference = documentReference !== null ? documentReference.replace(/\//g, '-') : documentTypeCode;

  // --- PDF (always) ---
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);
  const pdfUuidName = uuidFilename('pdf');
  const pdfPath = path.join(targetDir, pdfUuidName);
  fs.writeFileSync(pdfPath, pdfBytes);
  const pdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    pdfPath,
    pdfUuidName,
    `${documentTypeCode} ${filenameSafeReference} Rev.${clientRevisionNumber}.pdf`,
    pdfBytes.length,
    'application/pdf',
    generatedByUserId,
    false
  );

  // --- DOCX (only if the user asked for it AND it's admin-enabled for this document type) ---
  let docxFileId = null;
  if (generateDocx && (await docxEnabledFor(docType.id))) {
    const docxUuidName = uuidFilename('docx');
    const docxPath = path.join(targetDir, docxUuidName);
    await renderDocx(docxPath, documentTypeCode, context);
    const docxStat = fs.statSync(docxPath);
    docxFileId = await fileStoreRepository.insertGenerated(
      null,
      orderId,
      null,
      docxPath,
      docxUuidName,
      `${documentTypeCode} ${filenameSafeReference} Rev.${clientRevisionNumber} (internal).docx`, // QA batch 3 DOC-3: same revision as the PDF's name
      docxStat.size,
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      generatedByUserId,
      true // internal_only — never emailed to buyer, per ARCHITECTURE.md diagram 2
    );
  }

  const documentId = await documentRepository.create(
    orderId,
    docType.id,
    documentReference,
    revisionNumber,
    pdfFileId,
    docxFileId,
    generatedByUserId,
    signatory,
    data.company,
    clientRevisionNumber
  );
  if (documentDate) {
    await documentRepository.setDocumentDate(documentId, documentDate);
  }
  // QA batch 3 DOC-2 (owner confirmed twice): keep what this revision was rendered from (fonts are re-added on load).
  const { fonts: _fonts, ...storedContext } = context;
  await documentRepository.storeRenderContext(documentId, storedContext);
  // QA batch 3 MAIL-1: the order's freight record points at its latest Freight Debit Note.
  if (documentTypeCode === 'FDN') {
    await require('../repositories/orderFreightRepository').setFdnDocumentId(orderId, documentId);
  }

  // External QA report M-08: "Regenerating an earlier-stage document
  // after later stages passed: ... 'drift' notices on affected stages."
  // A persistent flag on each already-existing later-stage document,
  // rather than only the one-time flash message the controller already
  // showed — see documentRepository.flagDrift()'s own docblock for why
  // no explicit "clear" step is needed. Only on an actual regeneration
  // (revisionNumber > 0), same condition as downstreamDocumentsAtRisk()
  // itself.
  if (revisionNumber > 0) {
    for (const downstreamCode of await downstreamDocumentsAtRisk(orderId, documentTypeCode)) {
      const downstreamDoc = await documentRepository.findLatestForOrderAndTypeCode(orderId, downstreamCode);
      if (downstreamDoc) {
        await documentRepository.flagDrift(
          downstreamDoc.id,
          `${documentTypeCode} was revised (Rev.${revisionNumber}) after this document was generated — its data may be out of step.`
        );
      }
    }
  }

  // Owner decision D-245 P2: the PI fixes each checked line's price figures.
  if (documentTypeCode === 'PI') await require('./orderLinePricing').snapshotForPi(orderId);

  return {
    document_id: documentId,
    document_reference: documentReference,
    revision_number: revisionNumber,
    client_revision_number: clientRevisionNumber,
    pdf_file_id: pdfFileId,
    docx_file_id: docxFileId,
  };
}

/**
 * SUPPO is the one document type whose reference has to exist before this
 * function ever runs: order_supplier_po.supplier_po_reference is NOT NULL
 * and is entered (via referenceNumberService, same generator this module
 * would otherwise call) at the point NexaCrest fills the Supplier PO's
 * material/commercial terms — the render needs that data to already be
 * there (documentDataAssembler's supplierPoBlock pulls it from
 * order_supplier_po), so that row is created first. On the first-ever
 * generate() call for a SUPPO (no `documents` row yet, so `existing` is
 * null above), reuse that pre-assigned reference instead of minting a
 * second, different one from the same day's sequence.
 */
async function preAssignedReferenceFor(code, orderId) {
  if (code !== 'SUPPO') {
    return null;
  }
  const row = await orderSupplierPoRepository.findLatestForOrder(orderId);
  return row ? row.supplier_po_reference : null;
}

async function findDocumentType(code) {
  return db.queryOne('SELECT * FROM document_types WHERE code = :code', { code });
}

/**
 * Where a document type sits in the order lifecycle (stages_master
 * sequence) — used both to detect a stage-regeneration cascade risk
 * (downstreamDocumentsAtRisk() below) AND, since 2026-09-25, as the
 * server-side stage-gate check in generate() itself — the order-detail
 * view already hides a document type's "Generate" button until its stage
 * unlocks, but generate() never verified that server-side, so posting the
 * route directly could generate any document type at any time regardless
 * of stage. Two types can legitimately share a stage (ANNEXA rides with
 * QT; PL and BLI both belong to the packing/BL stage) since both are
 * produced from the same stage's data and neither is "downstream" of the
 * other. AMD isn't part of the buyer-facing document sequence a
 * regeneration would meaningfully cascade into, so it's excluded (it has
 * its own approval workflow instead — see amendmentService.js).
 */
function stageSequenceFor(code) {
  switch (code) {
    case 'QT':
    case 'ANNEXA':
      return 1;
    case 'BUYERPO':
      return 2;
    case 'PI':
      return 3;
    case 'OC':
      return 4;
    case 'SUPPO':
      return 5;
    case 'FDN':
      return 6;
    case 'PL':
    case 'BLI':
      return 7;
    // Owner 2 Nov 2026 (point 14): the COO Prep Sheet is internal and may be prepared as soon as
    // Stage 8 opens, so the Certificate of Origin application is ready when the balance clears.
    case 'CI':
    case 'COOPREP':
      return 8;
    default:
      return null;
  }
}

/**
 * Real risk this guards against: every document type's data comes from a
 * live read of the order at the moment generate() runs (see assemble()
 * above) — there is no propagation from an earlier-stage document to a
 * later one beyond a cross-reference number (PI cites the QT ref, OC
 * cites the PI ref). So if QT is REGENERATED (a new revision of a
 * document type that already existed) after OC has already been
 * generated, OC's already-rendered PDF still reflects whatever data was
 * live when OC was made — it does not silently pick up whatever changed
 * about QT. Nothing technically breaks, but a later-stage document can
 * now be quietly out of step with an earlier-stage one a reviewer or the
 * buyer might compare it against. Called only for a REGENERATION
 * (revisionNumber > 0) — the first-ever generation of a type is normal
 * forward progress, not a cascade risk.
 *
 * @returns {Promise<string[]>} document type codes with an existing
 *          generated document at a later stage than regeneratedCode
 */
async function downstreamDocumentsAtRisk(orderId, regeneratedCode) {
  const sequence = stageSequenceFor(regeneratedCode);
  if (sequence === null) {
    return [];
  }

  const documents = await documentRepository.forOrder(orderId);
  const seen = new Set();
  const atRisk = [];
  for (const doc of documents) {
    const code = doc.document_type_code;
    if (seen.has(code)) {
      continue;
    }
    const docSequence = stageSequenceFor(code);
    if (docSequence !== null && docSequence > sequence) {
      seen.add(code);
      atRisk.push(code);
    }
  }
  return atRisk;
}

/**
 * 90-item backlog Phase 6 Item 3 — Stage 9 ("Close Order") requires both
 * the BL Instruction Sheet (BLI) and COO Prep Sheet (COOPREP) to exist
 * in an approved/sent state. Stage 9 only unlocks after the Stage 8
 * balance payment clears, which itself sits downstream of the
 * freight/BL stages — so by construction, any order reaching this
 * point has already shipped. This applies unconditionally: a dispute
 * never exempts it (disputes are tracked on their own table and never
 * touch order status/stage progression — see docs/SOP/11-disputes.md),
 * and ordersController.markLost()'s own caller-side guard refuses to
 * mark an order lost once a real Bill of Lading already exists, so
 * "lost" can no longer be used to dodge this requirement either.
 * Previously this exact check existed ONLY in show.njk for display (the
 * "Before closing: ..." note) — never re-checked server-side, so
 * posting the close route directly skipped it entirely. Centralized
 * here so both the view and ordersController.closeOrder() read the
 * same answer.
 *
 * @returns {Promise<string[]>} human-readable labels of required
 *          document types still missing or not yet approved/sent
 */
async function closureBlockedBy(orderId) {
  const required = { BLI: 'BL Instruction Sheet', COOPREP: 'COO Prep Sheet' };
  const documents = await documentRepository.forOrder(orderId);
  const blockedBy = [];
  for (const [code, label] of Object.entries(required)) {
    const latest = documents.find((doc) => doc.document_type_code === code) || null;
    if (!latest || !['approved', 'sent'].includes(latest.status)) {
      blockedBy.push(label);
    }
  }
  return blockedBy;
}

/**
 * The document(s) each stage produces, whose completion that stage's gate
 * now waits on (owner decision 2026-10-25: "a stage with a generated
 * document is not complete until that document is approved — or, with
 * email sending on, sent"). Stage 9's own BLI + COOPREP rule is
 * closureBlockedBy() above, unchanged.
 */
const STAGE_DOCUMENTS = {
  1: ['QT'],
  2: ['BUYERPO'],
  3: ['PI'],
  4: ['OC'],
  5: ['SUPPO'],
  6: ['FDN'],
  7: ['PL', 'BLI'],
  8: ['CI'],
};

/**
 * QA batch 3 DOC-6 (port of PHP latestReleasedDocument): the newest revision
 * of a type the buyer may rely on, skipping a newer draft or one in review.
 */
async function latestReleasedDocument(orderId, documentTypeCode) {
  const mailEnabled = await require('./emailDispatchService').mailSendingEnabled();
  for (const document of await documentRepository.liveRevisionsForOrderAndTypeCode(orderId, documentTypeCode)) {
    if (document.pdf_file_id && isDocumentComplete(document, mailEnabled)) return document;
  }
  return null;
}

/**
 * Whether a document counts as finished for its stage: an internal
 * never-shown-to-buyer type (SUPPO, BLI) once approved; a buyer-facing one
 * once approved while email sending is off (approval marks it sent anyway —
 * emailDispatchService.markSentIfMailDisabled()), but only once actually
 * sent while email sending is on. Synchronous (mailSendingEnabled passed
 * in) so the order page template can use it too.
 */
function isDocumentComplete(document, mailSendingEnabled) {
  if (Number(document.document_type_never_shown_to_buyer) || !mailSendingEnabled) {
    return ['approved', 'sent'].includes(document.status);
  }
  return document.status === 'sent';
}

/**
 * @returns {Promise<string[]>} names of this stage's documents not yet
 *          generated, or whose latest revision isn't complete — empty when
 *          the stage may pass
 */
async function stageDocumentBlockedBy(orderId, stageNumber) {
  const documents = await documentRepository.forOrder(orderId);
  const mailEnabled = await emailDispatchService.mailSendingEnabled();
  const blockedBy = [];
  for (const code of STAGE_DOCUMENTS[stageNumber] || []) {
    const latest = documents.find((doc) => doc.document_type_code === code && doc.status !== 'superseded') || null;
    if (!latest || !isDocumentComplete(latest, mailEnabled)) {
      blockedBy.push(latest ? latest.document_type_name : (((await findDocumentType(code)) || {}).name || code));
    }
  }
  return blockedBy;
}

/**
 * Owner decision 2026-10-30: the order page says, before the click, what
 * a stage's documents still need — the same rule stageDocumentBlockedBy()
 * enforces. One entry per unfinished document: 'generate' (none yet),
 * 'approve' (internal, or email sending off), 'approve_send' (buyer-facing,
 * email on, not approved yet) or 'send' (approved, not sent yet).
 *
 * @returns {Promise<Array<{name: string, todo: string, buyer_facing: boolean}>>}
 */
async function stageDocumentGate(orderId, stageNumber) {
  const documents = await documentRepository.forOrder(orderId);
  const mailOn = await emailDispatchService.mailSendingEnabled();
  const out = [];
  for (const code of STAGE_DOCUMENTS[stageNumber] || []) {
    const latest = documents.find((doc) => doc.document_type_code === code && doc.status !== 'superseded') || null;
    if (latest && isDocumentComplete(latest, mailOn)) {
      continue;
    }
    const type = latest || (await findDocumentType(code)) || {};
    const name = String((latest && latest.document_type_name) || type.name || code);
    const internal = Boolean(Number(latest ? latest.document_type_never_shown_to_buyer : type.never_shown_to_buyer));
    let todo;
    if (!latest) todo = 'generate';
    else if (internal || !mailOn) todo = 'approve';
    else if (latest.status === 'approved') todo = 'send';
    else todo = 'approve_send';
    out.push({ name, todo, buyer_facing: !internal });
  }
  return out;
}

/** The error shown when a stage gate is refused by stageDocumentBlockedBy(). */
async function stageDocumentBlockedMessage(blockedBy) {
  const what = (await emailDispatchService.mailSendingEnabled()) ? 'approved and sent to the buyer' : 'approved';
  return `This stage can only be completed once its document is ${what} — still outstanding: ${blockedBy.join(', ')}. Generate it if needed, then get it through Document Review & Approval.`;
}

/**
 * Public lookup for callers outside this service that need a
 * document_types.id before generate() itself runs — currently just
 * ordersController's saveSupplierPo, which must mint SUPPO's reference
 * number up front (see preAssignedReferenceFor() above).
 */
async function documentTypeIdFor(code) {
  const docType = await findDocumentType(code);
  return docType ? docType.id : null;
}

async function docxEnabledFor(documentTypeId) {
  const row = await db.queryOne('SELECT is_enabled FROM docx_generation_settings WHERE document_type_id = :id', { id: documentTypeId });
  return row ? !!row.is_enabled : false;
}

async function draftWatermark() {
  const row = await db.queryOne("SELECT * FROM watermark_settings WHERE scope = 'global' AND is_draft_mode = 1 LIMIT 1");
  return watermarkFromRow(row);
}

/**
 * mode ('text'|'image'|'both') decides what the Nunjucks watermark block
 * actually renders (see _layout.njk) — both a text overlay and an image
 * overlay can be present on the same document at once, they're independent
 * layers, not mutually exclusive.
 */
async function watermarkFromRow(row) {
  if (!row) return { enabled: false };
  const mode = row.mode || 'text';
  let imageDataUri = null;
  if ((mode === 'image' || mode === 'both') && row.image_asset_id) {
    const asset = await db.queryOne('SELECT * FROM assets WHERE id = :id', { id: row.image_asset_id });
    imageDataUri = await assetDataUri(asset);
  }
  return {
    enabled: true,
    mode,
    show_text: mode === 'text' || mode === 'both',
    show_image: (mode === 'image' || mode === 'both') && imageDataUri !== null,
    text: row.text_content,
    color: row.color,
    opacity: row.opacity,
    angle: row.angle,
    font_size: row.font_size,
    image_data_uri: imageDataUri,
    image_opacity: row.image_opacity != null ? row.image_opacity : 0.15,
    image_position: row.image_position || 'center',
  };
}

async function assetDataUri(asset) {
  if (!asset) return null;
  if (!fs.existsSync(asset.server_path)) {
    // Point 8 fix — this used to fail silently: mode 'both' would quietly
    // render only the text layer with no error anywhere, looking exactly
    // like the image branch was never coded. Now it's at least visible in
    // the logs, and watermarkController additionally refuses to save
    // 'image'/'both' with no on-disk file in the first place (see its own
    // comment).
    console.error(`[WATERMARK] Asset id ${asset.id} references missing file: ${asset.server_path}`);
    return null;
  }
  return documentImageOptimizer.dataUriForEmbed(asset.server_path, asset.mime_type || 'image/png');
}

/**
 * The watermark a document switches to once reviewWorkflowService considers
 * it fully approved (finalizeApproval() below) — still a visible watermark
 * (Business Rule #8: "No clean PDF exists in this system"), just no longer
 * the amber DRAFT one.
 */
async function finalWatermark() {
  const row = await db.queryOne("SELECT * FROM watermark_settings WHERE scope = 'global' AND is_draft_mode = 0 LIMIT 1");
  return watermarkFromRow(row);
}

/**
 * D-501 (owner 5 Dec 2026, confirmed twice): the watermark layers for a document whose HTML is not built on _layout.njk
 * (the associate agreement PDF) — the same CSS and markup as the layout (logo and text, fixed, so Chromium prints them on
 * every page). PHP twin: DocumentGenerationService::watermarkTextHtml (dompdf draws the logo per page there).
 */
function watermarkHtml(wm) {
  if (!wm || !wm.enabled) return { style: '', html: '' };
  const e = (v) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  // D-520 (owner 6 Dec 2026, confirmed twice): the text is centred on the logo — the centred logo and the text share one
  // fixed box (the page's middle when there is no centred logo). Same as templates/_layout.njk.
  const centreLogo = !!(wm.show_image && wm.image_data_uri && (!wm.image_position || wm.image_position === 'center'));
  const corner = { 'top-left': 'top: 20pt; left: 20pt;', 'top-right': 'top: 20pt; right: 20pt;', 'bottom-left': 'bottom: 20pt; left: 20pt;',
    'bottom-right': 'bottom: 20pt; right: 20pt;' }[wm.image_position] || 'bottom: 20pt; right: 20pt;';
  let style = '';
  let html = '';
  if (wm.show_image && wm.image_data_uri && !centreLogo) {
    style += `.watermark-image { position: fixed; ${corner} width: 25%; opacity: ${Number(wm.image_opacity)}; z-index: 0; }`;
    html += `<img class="watermark-image" src="${e(wm.image_data_uri)}">`;
  }
  if (wm.show_text || centreLogo) {
    style += `.watermark-box { position: fixed; z-index: 0; ${centreLogo ? 'top: 35%; left: 25%; width: 50%;' : 'top: 50%; left: 50%; width: 0; height: 0;'} }`;
    let inner = '';
    if (centreLogo) {
      style += `.watermark-box .watermark-image { display: block; width: 100%; opacity: ${Number(wm.image_opacity)}; }`;
      inner += `<img class="watermark-image" src="${e(wm.image_data_uri)}">`;
    }
    if (wm.show_text) {
      style += `.watermark-text { position: absolute; top: 50%; left: 50%; width: 720px; text-align: center; line-height: 1.2; font-size: ${Number(wm.font_size)}px; color: ${e(wm.color)}; opacity: ${Number(wm.opacity)}; transform: translate(-50%, -50%) rotate(-${Number(wm.angle)}deg); }`;
      inner += `<div class="watermark-text">${e(wm.text)}</div>`;
    }
    html += `<div class="watermark-box">${inner}</div>`;
  }
  return { style, html };
}

/** QA batch 3 DOC-2: a revision's stored render context with a new watermark (and the fonts), or null for rows older than the snapshot. */
async function fromStoredContext(documentId, watermark) {
  const stored = await documentRepository.renderContext(documentId);
  if (!stored) return null;
  return { fonts: fontsBlock(), ...stored, watermark };
}

/**
 * Spec Section 9 — once every required reviewer has approved a document
 * (reviewWorkflowService::approve() decides when that's true), the DRAFT
 * watermark is replaced by the final one. Re-renders the exact same
 * revision (same document_reference, same revision_number) from the
 * order's current data — safe because nothing legitimately changes an
 * order's data between "document generated" and "all reviewers approved"
 * (locked fields, no new stage progression until this document is
 * actually released) — and writes the result as a NEW file_store row
 * rather than overwriting the draft PDF on disk, so the draft copy stays
 * on record for audit purposes (file_store rows are soft-delete-only,
 * never actually removed).
 */
async function finalizeApproval(documentId) {
  const document = await documentRepository.find(documentId);
  const orderId = document && document.order_id !== null && document.order_id !== undefined ? Number(document.order_id) : null;
  if (orderId === null) return finalizeApprovalUnfrozen(documentId);
  await orderSnapshotService.within(orderId, () => finalizeApprovalUnfrozen(documentId));
  // D-262: the order keeps its own copy of what printed it from the moment its PI is first approved.
  if (document.document_type_code === 'PI') await orderSnapshotService.freeze(orderId);
  // D-342 (owner, confirmed twice): the first approved Quotation fixes the rate, the prices and the products.
  if (document.document_type_code === 'QT') await require('./priceLock').fixAtQtApproval(orderId, documentId);
  // D-370 (owner "go", 13 Nov 2026; QA HNT-L05): no Quotation approved first — the first approved PI fixes them
  // (after the D-262 freeze above, so the PI's rate is the one fixed). Does nothing once a Quotation fixed them.
  if (document.document_type_code === 'PI') await require('./priceLock').fixAtPiApproval(orderId, documentId);
}

async function finalizeApprovalUnfrozen(documentId) {
  const document = await documentRepository.find(documentId);
  if (!document) {
    throw new Error(`Document ${documentId} not found`);
  }
  if (document.order_id === null) {
    // Internal, order-less documents (SOPs, StageGate, WallRef) never go
    // through the buyer-facing review/approval pipeline.
    throw new Error('This document type is not order-scoped and cannot be finalized here.');
  }

  const orderId = document.order_id;
  const order = await orderRepository.find(orderId);
  const documentTypeCode = document.document_type_code;

  const data = await documentDataAssembler.assemble(orderId, documentTypeCode);
  const balanceTriggerOption = order.balance_trigger_option ?? null;
  const terms = await resolveTerms(documentTypeCode, data, balanceTriggerOption);
  const legalTerms = await resolveClauseGroup(documentTypeCode, 'legal_terms', data, balanceTriggerOption);
  const definitions = await resolveClauseGroup(documentTypeCode, 'definitions', data, balanceTriggerOption);
  const sectionNumbers = sectionNumbersFor(
    documentTypeCode,
    data.show_consignee_section ?? true,
    data.show_notify_party_section ?? true
  );

  let context = {
    fonts: fontsBlock(),
    ...data,
    meta: {
      document_reference: document.document_reference,
      revision_number: document.revision_number,
      revision_label: `Rev.${String(document.revision_number).padStart(2, '0')}`,
      client_revision_number: document.client_revision_number,
      client_revision_label: clientRevisionLabel(document.client_revision_number),
      generated_date: documentDataAssembler.formatDate(documentRepository.printedDate(document)),
    },
    watermark: withRevisionStamp(await finalWatermark(), document.client_revision_number, document.document_type_category),
    doc_title: titleFor(documentTypeCode),
    section1_title: section1TitleFor(documentTypeCode),
    section_numbers: sectionNumbers,
    terms,
    terms_section_number: sectionNumbers.terms,
    terms_section_title: termsSectionTitleFor(documentTypeCode),
    legal_terms_clauses: legalTerms,
    definition_clauses: definitions,
    legal_terms_section_number: sectionNumbers.legal_terms,
    // Re-rendering the SAME document (draft -> final watermark swap) must
    // keep showing the same signatory it was originally generated with —
    // read from the row's own snapshot, never re-resolved from current
    // defaults (see PHP-side "Real bugs found" note: without this, the
    // buyer-facing FINAL PDF rendered with a blank signature/seal block,
    // since this render path never included a `signatory` key at all).
    signatory: await documentDataAssembler.signatoryFromSnapshot(document),
    // Same reasoning, extended to company/bank/LUT details: `data` above
    // re-read company_settings LIVE via assemble() -> companyBlock(), so a
    // bank account switch or LUT renewal made during the review window
    // would have silently changed what the buyer-facing FINAL PDF shows
    // versus the DRAFT a reviewer actually approved. Override with the
    // row's own snapshot.
    company: await documentDataAssembler.companyFromSnapshot(document),
  };
  // QA batch 3 DOC-2 (owner confirmed twice): the FINAL copy shows exactly what
  // was generated and reviewed — the stored context, only the watermark swapped.
  context = (await fromStoredContext(documentId, context.watermark)) || context;

  const twig = templatesEnvironment();
  const html = twig.render(templateFileFor(documentTypeCode), context);
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.forGeneratedDocument(order, documentTypeCode));
  fs.mkdirSync(targetDir, { recursive: true });

  const filenameSafeReference = document.document_reference !== null ? document.document_reference.replace(/\//g, '-') : documentTypeCode;
  const finalUuidName = uuidFilename('pdf');
  const finalPath = path.join(targetDir, finalUuidName);
  fs.writeFileSync(finalPath, pdfBytes);

  const finalPdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    finalPath,
    finalUuidName,
    `${documentTypeCode} ${filenameSafeReference}${clientRevisionFilenameSuffix(document.client_revision_number)}.pdf`,
    pdfBytes.length,
    'application/pdf',
    null,
    false
  );

  await documentRepository.markApproved(documentId, finalPdfFileId);
}

/**
 * The buyer's own copy must be unmistakable about which revision they're
 * looking at — not just in the on-page revision labels but stamped into
 * the watermark itself, since the watermark is the one thing visible on
 * every page of a printed or forwarded copy. Only applied from the second
 * client-facing issue onward (client_revision_number 0 is the first-ever
 * send — nothing to distinguish it from) and only for customer_facing
 * document types (BLI/COOPREP/SUPPO etc. are never buyer-facing, so a
 * revision count on them would mean nothing to whoever's reading one).
 */
function withRevisionStamp(watermark, clientRevisionNumber, documentTypeCategory) {
  if (!watermark.enabled || !watermark.show_text || !clientRevisionNumber || clientRevisionNumber < 1 || documentTypeCategory !== 'customer_facing') {
    return watermark;
  }
  return {
    ...watermark,
    text: `${String(watermark.text ?? '').trim()} — REVISION ${String(clientRevisionNumber).padStart(2, '0')}`,
  };
}

/**
 * 90-item backlog #44: same "nothing to distinguish it from" reasoning as
 * withRevisionStamp() above, applied to the on-document meta-table label
 * (every customer-facing template prints "{{ meta.document_reference }}
 * {{ meta.client_revision_label }}" in its header) and to the buyer-
 * visible filename below — a buyer's very first-ever copy of a document
 * showing "Rev.00" reads as if it's a revision of something they were
 * never shown, when it's actually the original. From the second
 * client-facing issue onward this is exactly the zero-padded label it
 * always was.
 */
function clientRevisionLabel(clientRevisionNumber) {
  return clientRevisionNumber < 1 ? '' : `Rev.${String(clientRevisionNumber).padStart(2, '0')}`;
}

/** Same zero-suppression as clientRevisionLabel(), shaped for splicing into a filename (leading space only when non-empty). */
function clientRevisionFilenameSuffix(clientRevisionNumber) {
  return clientRevisionNumber < 1 ? '' : ` Rev.${String(clientRevisionNumber).padStart(2, '0')}`;
}

/**
 * Hardcoded rather than read from watermark_settings — there's no admin
 * need to customize how an INVALID stamp looks, and keeping it out of the
 * DB means it can never accidentally be reconfigured into something less
 * obvious. Deliberately impossible to miss: bright red, large, steep
 * angle — the opposite design intent of the DRAFT/final watermarks, which
 * are meant to be visible but unobtrusive.
 */
function invalidWatermark() {
  return {
    enabled: true,
    mode: 'text',
    show_text: true,
    show_image: false,
    text: 'INVALID DOCUMENT — SUPERSEDED',
    color: '#C0152F',
    opacity: 0.35,
    angle: 35,
    font_size: 54,
    image_data_uri: null,
    image_opacity: 0,
    image_position: 'center',
  };
}

/**
 * A newer revision of this (order, type) has just been fully approved —
 * this older, previously-approved/sent revision is no longer the valid
 * copy. Re-renders it from its own stored snapshot (exact same pattern as
 * finalizeApproval() above: same document_reference, same revision_number,
 * signatory/company read from the row's own snapshot, never live data)
 * with the INVALID DOCUMENT watermark instead of the final one, writes
 * the result as a new file_store row (the previously-approved PDF is left
 * alone on disk/DB, per the soft-delete-only convention), and repoints
 * pdf_file_id to it so anyone who opens/downloads this document from here
 * on sees the invalidated copy, never the old clean one.
 */
async function markSuperseded(documentId) {
  const document = await documentRepository.find(documentId);
  const orderId = document && document.order_id !== null && document.order_id !== undefined ? Number(document.order_id) : null;
  if (orderId === null) return markSupersededUnfrozen(documentId);
  return orderSnapshotService.within(orderId, () => markSupersededUnfrozen(documentId));
}

async function markSupersededUnfrozen(documentId) {
  const document = await documentRepository.find(documentId);
  if (!document || document.order_id === null) {
    return;
  }

  const orderId = document.order_id;
  const order = await orderRepository.find(orderId);
  const documentTypeCode = document.document_type_code;

  const data = await documentDataAssembler.assemble(orderId, documentTypeCode);
  const balanceTriggerOption = order.balance_trigger_option ?? null;
  const terms = await resolveTerms(documentTypeCode, data, balanceTriggerOption);
  const legalTerms = await resolveClauseGroup(documentTypeCode, 'legal_terms', data, balanceTriggerOption);
  const definitions = await resolveClauseGroup(documentTypeCode, 'definitions', data, balanceTriggerOption);
  const sectionNumbers = sectionNumbersFor(
    documentTypeCode,
    data.show_consignee_section ?? true,
    data.show_notify_party_section ?? true
  );

  let context = {
    fonts: fontsBlock(),
    ...data,
    meta: {
      document_reference: document.document_reference,
      revision_number: document.revision_number,
      revision_label: `Rev.${String(document.revision_number).padStart(2, '0')}`,
      client_revision_number: document.client_revision_number,
      client_revision_label: clientRevisionLabel(document.client_revision_number),
      generated_date: documentDataAssembler.formatDate(documentRepository.printedDate(document)),
    },
    watermark: invalidWatermark(),
    doc_title: titleFor(documentTypeCode),
    section1_title: section1TitleFor(documentTypeCode),
    section_numbers: sectionNumbers,
    terms,
    terms_section_number: sectionNumbers.terms,
    terms_section_title: termsSectionTitleFor(documentTypeCode),
    legal_terms_clauses: legalTerms,
    definition_clauses: definitions,
    legal_terms_section_number: sectionNumbers.legal_terms,
    signatory: await documentDataAssembler.signatoryFromSnapshot(document),
    company: await documentDataAssembler.companyFromSnapshot(document),
  };
  // QA batch 3 DOC-2 (owner confirmed twice): the SUPERSEDED copy keeps the
  // figures this revision really carried — the stored context, INVALID watermark.
  context = (await fromStoredContext(documentId, invalidWatermark())) || context;

  const twig = templatesEnvironment();
  const html = twig.render(templateFileFor(documentTypeCode), context);
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.forGeneratedDocument(order, documentTypeCode));
  fs.mkdirSync(targetDir, { recursive: true });

  const filenameSafeReference = document.document_reference !== null ? document.document_reference.replace(/\//g, '-') : documentTypeCode;
  const supersededUuidName = uuidFilename('pdf');
  const supersededPath = path.join(targetDir, supersededUuidName);
  fs.writeFileSync(supersededPath, pdfBytes);

  const supersededPdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    supersededPath,
    supersededUuidName,
    `${documentTypeCode} ${filenameSafeReference} Rev.${document.client_revision_number} (SUPERSEDED).pdf`,
    pdfBytes.length,
    'application/pdf',
    null,
    false
  );

  await documentRepository.markSuperseded(documentId, supersededPdfFileId);
  await require('../repositories/auditLogRepository').log(null, 'DOCUMENT_SUPERSEDED', 'documents', documentId, 'status', document.status, 'superseded');
}

/**
 * Called right after a document is fully approved (finalizeApproval()
 * above) — every OTHER document of the same (order, type) is now stale:
 * only the revision that was just approved may legitimately be sent to or
 * relied on by the buyer going forward. Finds every sibling revision via
 * documentRepository.allForOrderAndType() and invalidates each one not
 * already 'superseded'.
 *
 * 90-item backlog #47: this used to only catch siblings already
 * 'approved'/'sent', leaving a sibling still sitting in 'draft' or
 * 'in_review' — e.g. a slower-moving earlier revision whose reviewer
 * hadn't acted yet when a later regeneration got approved first — stuck
 * visibly in "My Review Queue" and the order's own document list forever,
 * with no way for anyone to tell it was already moot
 * (reviewWorkflowService.approve() refuses to let it actually be
 * approved, but never says so until someone tries). Superseding it too,
 * the same way, closes that gap — the reviewer simply stops seeing it
 * (documentReviewRepository.pendingForReviewer() excludes superseded
 * documents) instead of discovering the hard way that their pending
 * review was already dead.
 */
async function supersedeOtherApprovedRevisions(documentId) {
  const document = await documentRepository.find(documentId);
  if (!document || document.order_id === null) {
    return;
  }

  const siblings = await documentRepository.allForOrderAndType(document.order_id, document.document_type_id);
  for (const sibling of siblings) {
    if (sibling.id === documentId) {
      continue;
    }
    if (sibling.status !== 'superseded') {
      await markSuperseded(sibling.id);
    }
  }
}

/**
 * Section 8 — Payment Terms Amendment Agreement. Unlike every other
 * document type, this one's content comes entirely from a single
 * `amendments` row (frozen at request time — original_terms_snapshot —
 * plus the amended terms typed in alongside it), not from
 * documentDataAssembler.assemble()'s live order snapshot: an amendment is
 * a legal record of what changed and when, so it must render the same way
 * even if the order's live data moves on afterwards. Can only be called
 * after MD approval (enforced by the amendments controller, not here) —
 * this function just renders whatever status the amendment is in.
 */
async function generateAmendment(amendmentId, generatedByUserId) {
  const row = await db.queryOne('SELECT order_id FROM amendments WHERE id = :id', { id: amendmentId });
  const orderId = row ? Number(row.order_id || 0) : 0;
  return orderId > 0
    ? orderSnapshotService.within(orderId, () => generateAmendmentUnfrozen(amendmentId, generatedByUserId))
    : generateAmendmentUnfrozen(amendmentId, generatedByUserId);
}

async function generateAmendmentUnfrozen(amendmentId, generatedByUserId) {
  const amendment = await amendmentRepository.find(amendmentId);
  if (!amendment) {
    throw new Error(`Amendment ${amendmentId} not found`);
  }
  const orderId = amendment.order_id;
  const order = await orderRepository.find(orderId);
  if (!order) {
    throw new Error(`Order ${orderId} not found`);
  }

  const docTypeId = await documentTypeIdFor('AMD');
  if (!docTypeId) {
    throw new Error('AMD document type is not seeded.');
  }

  const snapshot = amendment.original_terms_snapshot || {};
  const company = await documentDataAssembler.companyBlock();
  const assets = await documentDataAssembler.assetsBlock();
  const signatory = await documentDataAssembler.signatoryBlock(docTypeId);

  const context = {
    fonts: fontsBlock(),
    company,
    assets,
    signatory,
    order: { incoterm_code: null }, // suppresses the default header incoterm chip — not relevant to a legal amendment record
    doc_title: titleFor('AMD'),
    section1_title: section1TitleFor('AMD'),
    watermark: await draftWatermark(),
    meta: {
      document_reference: amendment.amendment_reference,
      revision_number: 0,
      revision_label: '',
      generated_date: formatNow(),
    },
    amendment: {
      amendment_reference: amendment.amendment_reference,
      buyer_inquiry_ref: amendment.buyer_inquiry_ref,
      order_reference: amendment.order_reference, // D-342: printed by the products amendment only
      effective_from: documentDataAssembler.formatDate(amendment.effective_from),
      reason: amendment.reason,
      requested_by: amendment.requested_by === 'importer' ? 'The Importer' : 'NexaCrest International Private Limited',
      md_approved_at: documentDataAssembler.formatDate(amendment.md_approved_at),
      original: {
        quotation_ref: snapshot.quotation_ref ?? null,
        quotation_date: snapshot.quotation_date ?? null,
        pi_ref: snapshot.pi_ref ?? null,
        pi_date: snapshot.pi_date ?? null,
        oc_ref: snapshot.oc_ref ?? null,
        product_summary: snapshot.product_summary ?? null,
        total_fob_value: snapshot.total_fob_value ?? null,
        advance_terms_text: snapshot.advance_terms_text ?? null,
        advance_amount: snapshot.advance_amount ?? null,
        balance_terms_text: snapshot.balance_terms_text ?? null,
        balance_amount: snapshot.balance_amount ?? null,
        freight_terms: snapshot.freight_terms ?? null,
        currency: snapshot.currency ?? null,
        port_of_loading: snapshot.port_of_loading ?? null,
        incoterm_label: snapshot.incoterm_label ?? null,
        lut_number: snapshot.lut_number ?? null,
        gstin: snapshot.gstin ?? null,
        iec_pan: snapshot.iec_pan ?? null,
      },
      amended: {
        // The amendments table stores the amended ADVANCE side as a
        // percentage + amount only (no separate free-text
        // trigger-condition column) — real-world amendments per the
        // spec's own example almost always renegotiate the BALANCE side,
        // not the advance trigger condition, so the advance description
        // below reuses the original PI's trigger wording (frozen in the
        // snapshot) with just the percentage swapped in. Any wording
        // change beyond the percentage belongs in the Reason field, which
        // prints in full on this document.
        advance_pct: amendment.amended_advance_pct,
        advance_terms_text:
          amendment.amended_advance_pct !== null
            ? `${trimTrailingZeros(Number(amendment.amended_advance_pct).toFixed(2))}% advance T/T on FOB Value ${snapshot.advance_trigger_text ?? ''}`
            : null,
        advance_amount: amendment.amended_advance_amount !== null ? documentDataAssembler.formatMoney(amendment.amended_advance_amount) : null,
        balance_terms: amendment.amended_balance_terms,
        balance_amount: amendment.amended_balance_amount !== null ? documentDataAssembler.formatMoney(amendment.amended_balance_amount) : null,
      },
    },
    buyer: {
      company_legal_name: order.company_legal_name,
      billing_address: order.billing_address,
      vat_eori_tax_no: order.vat_eori_tax_no,
      contact_person: order.contact_person,
      phone: order.client_phone,
      email: order.client_email,
    },
  };

  const twig = templatesEnvironment();
  // Owner decision D-342: a "Products & prices" amendment prints its own sections (products, effect on
  // payment, acceptance); the payment-terms amendment above prints exactly as before.
  let html;
  if ((amendment.amendment_type || 'payment_terms') === 'products') {
    context.doc_title = 'AMENDMENT — PRODUCTS & PRICES';
    context.products_amendment = await require('./productsAmendmentService').documentBlock(amendment);
    html = twig.render('AMD/products_amendment.njk', context);
  } else {
    html = twig.render('AMD/payment_terms_amendment.njk', context);
  }
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.folder(order, 'amendments', `${orderStorage.segment(amendment.amendment_reference)}/generated`));
  fs.mkdirSync(targetDir, { recursive: true });
  const amdUuidName = uuidFilename('pdf');
  const pdfPath = path.join(targetDir, amdUuidName);
  fs.writeFileSync(pdfPath, pdfBytes);

  const pdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    pdfPath,
    amdUuidName,
    `AMD ${amendment.amendment_reference.replace(/\//g, '-')}.pdf`,
    pdfBytes.length,
    'application/pdf',
    generatedByUserId,
    false
  );

  const documentId = await documentRepository.create(orderId, docTypeId, amendment.amendment_reference, 0, pdfFileId, null, generatedByUserId, signatory, company);

  await amendmentRepository.attachDocument(amendmentId, documentId);

  return { document_id: documentId, pdf_file_id: pdfFileId };
}

/**
 * Point 2 follow-up (2026-09-30) — the internal-only "CA Financial
 * Annexure": every RODTEP/export-benefit claim and every expense (ECGC
 * insurance, inspection, CHA, transport, ...) linked to one order,
 * collected into one printable record for staff/CA use.
 *
 * This is a HARD, structural separation from every client-facing
 * document type, not a checkbox on an existing one:
 *   - Its own document_types row (CAFIN, category='internal') — the
 *     exact mechanism this app already uses to keep SUPPO/BLI/COOPREP/
 *     AMD/checklists out of documentRepository.customerFacingForOrder()
 *     (that query filters on category = 'customer_facing'), so this can
 *     never appear in the client portal's document list, whatever
 *     caController does.
 *   - Its own Nunjucks template (CAFIN/ca_financial_annexure.njk) that
 *     is NOT rendered through any shared buyer-document layout — no
 *     shared header/footer/signature-block markup with any buyer
 *     document, so it can never be visually mistaken for one even if it
 *     somehow ended up in the wrong hands. Carries a bright red
 *     "INTERNAL ONLY" banner top and bottom instead.
 *   - Stored under the order's own "internal-ca" path segment, not
 *     alongside stage-based generated documents.
 *   - file_store.internal_only = true (same flag content-parity DOCX
 *     renders already use) and excluded from the general dossier ZIP
 *     (ordersController.downloadDossier()) so a staff member holding
 *     only the broad manage_orders permission can't pull it in bulk —
 *     documentController.download() separately requires ca_module_view
 *     specifically for this one document type before serving it.
 *
 * Owner request (2026-10-27): available whenever it is wanted — no
 * per-order "enable" step any more (the ca_internal_doc_manage
 * permission on the route is what guards it). No stage-gate or locked-
 * order check: unlike buyer documents, this one is often only generated
 * well after an order has closed (RODTEP can take months to actually be
 * credited), so it must remain generatable regardless of the order's own
 * lifecycle state.
 */
async function generateCaInternalAnnexure(orderId, generatedByUserId) {
  return orderSnapshotService.within(orderId, () => generateCaInternalAnnexureUnfrozen(orderId, generatedByUserId));
}

async function generateCaInternalAnnexureUnfrozen(orderId, generatedByUserId) {
  const order = await orderRepository.find(orderId);
  if (!order) {
    throw new Error(`Order ${orderId} not found`);
  }

  const docTypeId = await documentTypeIdFor('CAFIN');
  if (!docTypeId) {
    throw new Error('CAFIN document type is not seeded.');
  }

  // Owner request (2026-10-27, approved mockup, confirmed twice): the
  // complete order snapshot, A to F — see caFinancialSnapshotService.
  const snapshot = await require('./caFinancialSnapshotService').build(orderId);

  const referenceNumberService = require('./referenceNumberService');
  const revisionNumber = await referenceNumberService.nextDocumentRevisionNumber(orderId, docTypeId);
  const existing = await documentRepository.findLatestForOrderAndType(orderId, docTypeId);
  const documentReference = existing ? existing.document_reference : await referenceNumberService.generateDocumentRef(docTypeId);

  const generatedByUser = await userRepository.findById(generatedByUserId);

  const context = {
    company: await documentDataAssembler.companyBlock(),
    order: {
      order_reference: order.order_reference,
      company_legal_name: order.company_legal_name,
    },
    meta: {
      document_reference: documentReference,
      revision_number: revisionNumber,
      generated_date: formatNowWithTime(),
      generated_by_name: (generatedByUser && generatedByUser.name) || 'Unknown',
    },
    snapshot,
  };

  const twig = templatesEnvironment();
  const html = twig.render('CAFIN/ca_financial_annexure.njk', context);
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.forGeneratedDocument(order, 'CAFIN'));
  fs.mkdirSync(targetDir, { recursive: true });

  const filenameSafeReference = documentReference.replace(/\//g, '-');
  const uuidName = uuidFilename('pdf');
  const pdfPath = path.join(targetDir, uuidName);
  fs.writeFileSync(pdfPath, pdfBytes);

  const pdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    pdfPath,
    uuidName,
    `CAFIN ${filenameSafeReference} (INTERNAL ONLY - not for client).pdf`,
    pdfBytes.length,
    'application/pdf',
    generatedByUserId,
    true // internal_only — never emailed/sent to buyer, never in the client portal
  );

  const documentId = await documentRepository.create(orderId, docTypeId, documentReference, revisionNumber, pdfFileId, null, generatedByUserId);

  return {
    document_id: documentId,
    document_reference: documentReference,
    revision_number: revisionNumber,
    pdf_file_id: pdfFileId,
  };
}

/**
 * docs/schema.sql Section BC — the Bill of Lading Endorsement print.
 * Unlike generateCaInternalAnnexure above, this one IS a genuine
 * buyer-facing document (category='customer_facing' — it carries the
 * exact "Pay to the order of (Consignee)" / BL / vessel / PI / CI detail
 * staff are about to physically write/stamp onto each of the 3 original
 * BLs before couriering them to the buyer), so it is deliberately left
 * visible to documentRepository.customerFacingForOrder() and the client
 * portal, never excluded the way CAFIN/BLI/SUPPO are.
 *
 * It skips the normal draft->review->approve cycle: documentRepository
 * .create() always starts a document at status='draft', so this calls
 * markApproved() immediately afterwards — there is no meaningful
 * second-person review step for a mechanical restatement of data staff
 * already entered and confirmed on the CRUD form
 * (orderBlEndorsementRepository) one step earlier on the order page.
 *
 * Refused unless that CRUD row already exists for this order (staff
 * must save BL Number/Vessel-Voyage/Ports/Date of Endorsement first).
 */
async function generateBlEndorsement(orderId, generatedByUserId) {
  return orderSnapshotService.within(orderId, () => generateBlEndorsementUnfrozen(orderId, generatedByUserId));
}

async function generateBlEndorsementUnfrozen(orderId, generatedByUserId) {
  const order = await orderRepository.find(orderId);
  if (!order) {
    throw new Error(`Order ${orderId} not found`);
  }

  const endorsement = await orderBlEndorsementRepository.find(orderId);
  if (!endorsement) {
    throw new Error(`BL Endorsement details have not been saved for order ${orderId} yet.`);
  }

  const docTypeId = await documentTypeIdFor('BLE');
  if (!docTypeId) {
    throw new Error('BLE document type is not seeded.');
  }

  const consignee = documentDataAssembler.resolveConsignee(order);
  const piDoc = await documentRepository.findLatestForOrderAndTypeCode(orderId, 'PI');
  const ciDoc = await documentRepository.findLatestForOrderAndTypeCode(orderId, 'CI');
  const signatory = await documentDataAssembler.signatoryBlock(docTypeId);

  const referenceNumberService = require('./referenceNumberService');
  const revisionNumber = await referenceNumberService.nextDocumentRevisionNumber(orderId, docTypeId);
  const existing = await documentRepository.findLatestForOrderAndType(orderId, docTypeId);
  const documentReference = existing ? existing.document_reference : await referenceNumberService.generateDocumentRef(docTypeId);

  const context = {
    company: await documentDataAssembler.companyBlock(),
    assets: await documentDataAssembler.assetsBlock(),
    order: {
      order_reference: order.order_reference,
    },
    meta: {
      document_reference: documentReference,
      revision_number: revisionNumber,
      generated_date: formatNow(),
    },
    consignee,
    endorsement: {
      bl_number: endorsement.bl_number,
      vessel_voyage: endorsement.vessel_voyage,
      port_of_loading: endorsement.port_of_loading,
      port_of_discharge: endorsement.port_of_discharge,
      date_of_endorsement: endorsement.date_of_endorsement || null,
    },
    pi_reference: piDoc ? piDoc.document_reference : null,
    ci_reference: ciDoc ? ciDoc.document_reference : null,
    signatory,
  };

  const twig = templatesEnvironment();
  const html = twig.render('BLE/bl_endorsement.njk', context);
  const pdfBytes = await renderPdfFromHtml(html, context.meta && context.meta.document_reference);

  const storageBase = (env.storageBasePath() || '').replace(/\/+$/, '');
  const targetDir = path.join(storageBase, orderStorage.forGeneratedDocument(order, 'BLE'));
  fs.mkdirSync(targetDir, { recursive: true });

  const filenameSafeReference = documentReference.replace(/\//g, '-');
  const uuidName = uuidFilename('pdf');
  const pdfPath = path.join(targetDir, uuidName);
  fs.writeFileSync(pdfPath, pdfBytes);

  const pdfFileId = await fileStoreRepository.insertGenerated(
    null,
    orderId,
    null,
    pdfPath,
    uuidName,
    `BLE ${filenameSafeReference}.pdf`,
    pdfBytes.length,
    'application/pdf',
    generatedByUserId,
    false
  );

  const documentId = await documentRepository.create(orderId, docTypeId, documentReference, revisionNumber, pdfFileId, null, generatedByUserId, signatory);
  await documentRepository.markApproved(documentId, pdfFileId);
  await emailDispatchService.markSentIfMailDisabled(documentId);

  return {
    document_id: documentId,
    document_reference: documentReference,
    revision_number: revisionNumber,
    pdf_file_id: pdfFileId,
  };
}

function templateFileFor(code) {
  const map = {
    QT: 'QT/quotation.njk',
    ANNEXA: 'ANNEXA/annexure.njk',
    PI: 'PI/proforma_invoice.njk',
    OC: 'OC/order_confirmation.njk',
    BUYERPO: 'BUYERPO/buyer_po.njk',
    SUPPO: 'SUPPO/supplier_po.njk',
    FDN: 'FDN/freight_debit_note.njk',
    PL: 'PL/packing_list.njk',
    BLI: 'BLI/bl_instruction.njk',
    CI: 'CI/commercial_invoice.njk',
    ESI: 'ESI/export_service_invoice.njk',
    COOPREP: 'COOPREP/coo_prep.njk',
    AMD: 'AMD/payment_terms_amendment.njk',
  };
  const file = map[code];
  if (!file) {
    throw new Error(`No template mapped for document type ${code}`);
  }
  return file;
}

/**
 * Document-fidelity internal DOCX — delegates to docxDocumentBuilder.js,
 * the Node sibling of the PHP stack's DocxDocumentBuilder.php, which
 * visually matches the company's real Word templates (fonts, colors,
 * tables, signature block, logo, watermark) using the `docx` npm package.
 */
async function renderDocx(targetPath, documentTypeCode, context) {
  const buffer = await docxDocumentBuilder.render(documentTypeCode, context);
  fs.writeFileSync(targetPath, buffer);
}

function titleFor(code) {
  const map = {
    QT: 'QUOTATION',
    ANNEXA: 'ANNEXURE A',
    PI: 'PROFORMA INVOICE',
    OC: 'ORDER CONFIRMATION',
    BUYERPO: 'PURCHASE ORDER',
    SUPPO: 'PURCHASE ORDER — MATERIAL PROCUREMENT',
    FDN: 'DEBIT NOTE',
    PL: 'PACKING LIST',
    BLI: 'BILL OF LADING INSTRUCTION SHEET',
    CI: 'COMMERCIAL INVOICE',
    ESI: 'EXPORT SERVICE INVOICE',
    COOPREP: 'COO PREPARATION SHEET',
    AMD: 'PAYMENT TERMS AMENDMENT AGREEMENT',
  };
  return map[code] ?? code;
}

/**
 * Section 1 of every business document is always NexaCrest's own company
 * block (see _layout.njk) — only the heading above it changes, because in
 * a Supplier PO NexaCrest is the "buyer" of raw material, not the
 * "seller", and a Buyer PO calls NexaCrest the "supplier". Wording is
 * taken verbatim from each source template.
 */
function section1TitleFor(code) {
  const map = {
    BUYERPO: 'SUPPLIER',
    SUPPO: 'BUYER (NexaCrest International Private Limited)',
    FDN: 'FROM (SELLER / EXPORTER)',
    CI: 'EXPORTER / SELLER',
    ESI: 'EXPORTER / SELLER',
    BLI: 'SHIPPER / EXPORTER (APPEARS ON BL EXACTLY AS WRITTEN)',
    AMD: 'PARTIES TO THIS AMENDMENT',
    PL: 'EXPORTER',
  };
  return map[code] ?? 'SELLER / EXPORTER'; // QT, PI, OC
}

/**
 * Every named section number for `code`, accounting for whether the
 * CONSIGNEE DETAILS / NOTIFY PARTY sections actually render this time (see
 * documentDataAssembler.js's sectionDisplayFlags() — "always show" company
 * settings, overridden the moment the section is genuinely different from
 * the Buyer). Replaces the old hardcoded termsSectionNumberFor()/
 * legalTermsSectionNumberFor() lookup maps, which assumed both sections
 * were always present — since they can now be omitted, every later
 * numbered section (and the cross-referenced Legal Terms & Definitions
 * section) has to shift to match.
 *
 * showConsignee/showNotify are ignored for document types that never carry
 * these two sections in the first place (BUYERPO, SUPPO, FDN, BLI, ANNEXA,
 * COOPREP, AMD, ...) — those keep their historical fixed numbers unchanged.
 */
function sectionNumbersFor(code, showConsignee, showNotify) {
  const slotsByType = {
    QT: ['product', 'shipping', 'payment', 'documents_provided'],
    PI: ['product', 'shipping', 'payment', 'bank', 'export_doc'],
    OC: ['order_summary', 'payment_status', 'production', 'documents_provided'],
    PL: ['product_summary', 'crate_breakdown', 'declaration'],
    CI: ['shipping_details', 'product', 'invoice_value', 'bank', 'documents_provided', 'declaration'],
  };
  // QT/OC never carry a Notify Party section at all (Developer Spec
  // Section 6 — PI/PL/CI only), regardless of showNotify.
  const hasNotifySlot = { PI: true, PL: true, CI: true };

  if (!slotsByType[code]) {
    // Not one of the 5 types with a toggleable Consignee/Notify Party
    // section — unaffected by either setting, same fixed numbers as
    // before this feature existed.
    const termsMap = { BUYERPO: 5, SUPPO: 6 }; // SUPPO: "6. QUALITY & INSPECTION" in the source template
    const legalTermsMap = { FDN: 7, BUYERPO: 8, ANNEXA: 8 };
    return {
      terms: termsMap[code] ?? 9,
      legal_terms: legalTermsMap[code] ?? null,
    };
  }

  let n = 2; // "1." is always SELLER/EXPORTER; "2." is always BUYER DETAILS
  const numbers = { buyer: n };
  n++;
  if (showConsignee) {
    numbers.consignee = n;
    n++;
  }
  if (hasNotifySlot[code] && showNotify) {
    numbers.notify_party = n;
    n++;
  }
  for (const slot of slotsByType[code]) {
    numbers[slot] = n;
    n++;
  }

  // PL and CI never have Terms & Conditions clauses configured (see
  // resolveTerms()'s caller / termsSectionTitleFor()'s docblock) — Legal
  // Terms & Definitions follows the last visible named section directly,
  // with no number reserved for the never-rendered Terms & Conditions
  // heading, matching the historical fixed numbering this replaces (PL
  // legal_terms=8 right after Declaration=7; CI legal_terms=11 right
  // after Declaration=10 — never terms+1).
  if (code === 'PL' || code === 'CI') {
    numbers.terms = n;
    numbers.legal_terms = n;
  } else {
    numbers.terms = n;
    numbers.legal_terms = n + 1;
  }
  return numbers;
}

function termsSectionTitleFor(code) {
  // The real Order Confirmation template calls this section "ORDER
  // CONDITIONS", and the Supplier PO calls it "QUALITY & INSPECTION" —
  // wording differences preserved from each source document, not an
  // inconsistency. PL/FDN/CI/BLI/COOPREP have no clauses linked to them
  // (see seed.sql), so `terms` comes back empty and _layout.njk's
  // `{% if terms %}` guard skips this section for them entirely rather
  // than showing an empty heading.
  if (code === 'OC') return 'ORDER CONDITIONS';
  if (code === 'SUPPO') return 'QUALITY & INSPECTION';
  return 'TERMS & CONDITIONS';
}

/** @returns {Promise<string[]>} fully-substituted clause text, in order */
async function resolveTerms(documentTypeCode, data, balanceTriggerOption = null) {
  const clauses = await termsClauseRepository.forDocumentTypeCodeAndGroup(documentTypeCode, 'standard', balanceTriggerOption, (data.category_documents && data.category_documents.clause_sets) || null);
  const replacements = await clauseTextReplacements(data, documentTypeCode);
  return clauses.map((c) => applyReplacements(c.text, replacements));
}

/**
 * Legal Terms (red box) / Definitions (blue box) — Section [N] of every
 * buyer-facing document (never BLI). Same admin-editable tc_clauses table
 * as resolveTerms() above, filtered to clause_group instead of 'standard',
 * and run through the same placeholder substitution for consistency even
 * though neither group's seeded text currently uses one.
 *
 * @returns {Promise<Array<{title:string,text:string}>>}
 */
async function resolveClauseGroup(documentTypeCode, clauseGroup, data, balanceTriggerOption = null) {
  const clauses = await termsClauseRepository.forDocumentTypeCodeAndGroup(documentTypeCode, clauseGroup, balanceTriggerOption, (data.category_documents && data.category_documents.clause_sets) || null);
  const replacements = await clauseTextReplacements(data, documentTypeCode);
  return clauses.map((c) => ({ title: c.title, text: applyReplacements(c.text, replacements) }));
}

async function clauseTextReplacements(data, documentTypeCode = '') {
  const tolerance = (await companySettingsRepository.get('quantity_shortfall_tolerance_pct')) || '5';
  const quotationValidityDays = (await companySettingsRepository.get('quotation_validity_days')) || '30';
  const piValidityDays = (await companySettingsRepository.get('pi_validity_days')) || '15';

  return {
    // Owner decision (2026-10-28): with no advance (e.g. Letter of Credit)
    // the PI Validity clause doesn't ask the buyer to "initiate the 0%
    // advance payment". Listed first so it is replaced before {advance_pct}.
    ' and initiate the {advance_pct}% advance payment': data.financial.has_advance ? ` and initiate the ${data.financial.advance_pct}% advance payment` : '',
    // Owner decision (2026-10-28): on a QT / PI with no advance the Production
    // Commencement clause no longer waits for a "0% advance payment" —
    // production follows the Letter of Credit (or the buyer's written
    // acceptance on other no-advance terms).
    "after {advance_pct}% advance payment is received and CLEARED in NexaCrest's bank account": !['QT', 'PI'].includes(documentTypeCode) || data.financial.has_advance
      ? `after ${data.financial.advance_pct}% advance payment is received and CLEARED in NexaCrest's bank account`
      : (data.financial.payment_method === 'LC' ? "after the Letter of Credit is opened and confirmed by NexaCrest's bank" : "after the Buyer's written acceptance of this document"),
    // Owner decision (2026-10-28): the Quotation's bank-details and quantity
    // notices don't speak of an "advance payment" when the order has none.
    'Bank details for advance payment': data.financial.has_advance ? 'Bank details for advance payment' : 'Bank details for payment',
    'bank details for advance payment': data.financial.has_advance ? 'bank details for advance payment' : 'bank details for payment',
    'Total order value and advance payment amount will be confirmed': data.financial.has_advance ? 'Total order value and advance payment amount will be confirmed' : 'Total order value will be confirmed',
    '{tolerance}': trimTrailingZeros(String(tolerance)),
    '{advance_pct}': data.financial.advance_pct,
    '{balance_pct}': data.financial.balance_pct,
    '{quotation_validity_days}': quotationValidityDays,
    '{pi_validity_days}': piValidityDays,
    // Owner decision D-331 (11 Nov 2026, confirmed twice): the T/T definition names the bank
    // from Settings › Company › Bank name (the document's own company snapshot), not fixed text.
    '{bank_name}': String((data.company && data.company.bank_name) || ''),
  };
}

function applyReplacements(text, replacements) {
  let out = text;
  for (const [needle, value] of Object.entries(replacements)) {
    out = out.split(needle).join(String(value));
  }
  return out;
}

/**
 * Spec Section 14 — "PDF filenames = UUIDs — never guessable." The folder
 * path (clients/{client}/{order}/{step}/generated/ — see helpers/orderStorage)
 * stays human-navigable
 * — that's just organization, never web-reachable since storage/ sits
 * outside the app's static-file root — but the leaf filename itself must
 * not be derivable from the document reference the way
 * `qt_SC-QT-2026-1809001_rev0.pdf` is. fileStoreRepository.find()'s caller
 * only ever reads `server_path` from the DB row (never reconstructs it),
 * and downloads present `original_filename` for Content-Disposition, so
 * this is a pure storage-layer change with no effect on what a user sees
 * or downloads.
 */
function uuidFilename(extension) {
  return `${crypto.randomBytes(16).toString('hex')}.${extension}`;
}

function trimTrailingZeros(numStr) {
  if (!numStr.includes('.')) return numStr;
  return numStr.replace(/0+$/, '').replace(/\.$/, '');
}

function formatNow() {
  const months = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
  ];
  const d = new Date();
  // QA batch 3 DOC-1: two-digit day, as PHP's 'd F Y'.
  return `${String(d.getDate()).padStart(2, '0')} ${months[d.getMonth()]} ${d.getFullYear()}`;
}

function formatNowWithTime() {
  const d = new Date();
  const hh = String(d.getHours()).padStart(2, '0');
  const mm = String(d.getMinutes()).padStart(2, '0');
  return `${formatNow()} ${hh}:${mm}`;
}

module.exports = {
  latestReleasedDocument,
  generate,
  finalizeApproval,
  markSuperseded,
  supersedeOtherApprovedRevisions,
  generateAmendment,
  generateCaInternalAnnexure,
  generateBlEndorsement,
  documentTypeIdFor,
  downstreamDocumentsAtRisk,
  closureBlockedBy,
  STAGE_DOCUMENTS,
  isDocumentComplete,
  stageDocumentBlockedBy,
  stageDocumentGate,
  stageDocumentBlockedMessage,
  templatesEnvironment,
  StageGateBlockedError,
  // Exported for tests only (Point 8 watermark fix) — Node has no
  // PHP-style reflection to reach a private method, so this is the
  // idiomatic equivalent for exercising the mode/show_image logic
  // directly instead of only through a full generate() pipeline.
  watermarkFromRow,
  finalWatermark, // D-501: also the associate agreement and payment advice
  watermarkHtml,
  // Exported for tests only — Puppeteer is stubbed out under Jest, so
  // Node tests can't exercise generate()'s real PDF path the way PHP's
  // PHPUnit tests do (dompdf runs cheaply in-process there). Rendering
  // the Nunjucks template directly with titleFor/section1TitleFor/
  // templateFileFor is the equivalent way to verify actual document
  // output without a real browser.
  titleFor,
  section1TitleFor,
  templateFileFor,
  // Exported for tests only — same reasoning as titleFor/etc above: lets
  // Jest verify the Consignee/Notify Party show/hide renumbering logic
  // directly for every document type/scenario, mirroring PHP's
  // reflection-based test of the equivalent private method.
  sectionNumbersFor,
};
