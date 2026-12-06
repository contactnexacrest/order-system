'use strict';

const fs = require('fs');
const db = require('../config/db');
const csv = require('../helpers/csv');
const dates = require('../helpers/dates');
const flash = require('../helpers/flash');
const recordCheck = require('../helpers/recordCheck');
const associateBankRepository = require('../repositories/associateBankRepository');
const associateDocumentRepository = require('../repositories/associateDocumentRepository');
const associateEventRepository = require('../repositories/associateEventRepository');
const associateInvitationRepository = require('../repositories/associateInvitationRepository');
const associatePortalRepository = require('../repositories/associatePortalRepository');
const associateRepository = require('../repositories/associateRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const clientRepository = require('../repositories/clientRepository');
const fileStoreRepository = require('../repositories/fileStoreRepository');
const incentiveRepository = require('../repositories/incentiveRepository');
const lookupRepository = require('../repositories/lookupRepository');
const orderRepository = require('../repositories/orderRepository');
const userRepository = require('../repositories/userRepository');
const associateKyc = require('../services/associateKyc');
const associatePortalService = require('../services/associatePortalService');
const associateService = require('../services/associateService');
const fileUploadService = require('../services/fileUploadService');
const incentiveService = require('../services/incentiveService');
const uiTemplateService = require('../services/uiTemplateService');
const pricingRepository = require('../repositories/pricingRepository');
const pricingService = require('../services/pricingService');
const { round2 } = require('../helpers/money'); // HNT-L01: PHP round()

/**
 * Port of AssociateAdminController.php. Owner decision 1 Nov 2026 ("AS all
 * as recommended"): the staff side of the associate system — the register
 * (Standard list and Kanban board, kept parallel), each associate's page,
 * their rates, portal access and personal code, client links (changed only
 * by the MD, with a reason), bank details (two different Accounts people
 * verify a change), documents, messages, payouts on hold and claw-backs, the
 * global ladder and the associates report.
 *
 * view_associates (Sales) sees who introduced which client, never amounts,
 * rates, bank details or agreements. manage_associates (MD, ED, Admin)
 * manages everything but the full bank number. manage_associate_bank
 * (Finance, MD, Admin) sees and verifies bank details.
 */

const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const len = (v) => [...String(v ?? '')].length;
const isNum = (v) => v !== undefined && v !== null && String(v).trim() !== '' && Number.isFinite(Number(v));
const fmt2 = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const trimPct = (v) => `${fmt2(v).replace(/0+$/, '').replace(/\.$/, '')}%`;

function can(req, key) {
  return !!(req.user && req.permissions && req.permissions[key]);
}

function back(res, id, anchor = '') {
  res.redirect(`/associates/${id}${anchor ? `#${anchor}` : ''}`);
}

async function found(req, res) {
  const a = await associateRepository.find(parseInt(req.params.id, 10));
  if (!a) {
    res.status(404).send('Associate not found.');
  }
  return a;
}

/** D-431: the Brand filter value ('' = all, 'none' = no brand, or the id of a listed brand). */
function brandFilter(req, brands) {
  const b = String(req.query.brand || '');
  if (b !== '' && b !== 'none' && !brands.some((x) => Number(x.id) === (parseInt(b, 10) || 0))) return '';
  return b;
}

function brandMatches(brandId, brand) {
  if (brand === '') return true;
  return brand === 'none' ? !brandId : Number(brandId || 0) === (parseInt(brand, 10) || 0);
}

/** D-245 P3: "Fixed: Level 2" or "Ladder" (or no commission) — the register's terms column. */
function termsText(a) {
  if (Number(a.no_commission) === 1) return 'No commission';
  if ((a.commission_mode || 'ladder') === 'fixed') return `Fixed %: ${a.commission_level_name || '?'}`;
  return (a.commission_mode || 'ladder') === 'own_ladder' ? 'Own ladder' : 'Standard ladder'; // D-292
}

// ------------------------------------------------------------ register

/** The register: Standard list or Kanban board by status, with the same filters, links and actions. */
async function index(req, res) {
  let status = String(req.query.status || 'all');
  if (status !== 'all' && !Object.prototype.hasOwnProperty.call(associateRepository.STATUSES, status)) {
    status = 'all';
  }
  const q = String(req.query.q || '').trim();
  // D-431: the Brand filter ('' = all, 'none' = NexaCrest / no brand, or a brand id) — list and board alike.
  const brands = await require('../repositories/associateBrandRepository').all();
  const brand = brandFilter(req, brands);
  const brandNames = {};
  for (const b of brands) brandNames[Number(b.id)] = String(b.name);
  const rows = (await associateRepository.all()).filter((a) => (status === 'all' || a.status === status)
    && brandMatches(a.brand_id, brand)
    && (q === '' || `${a.name} ${a.email || ''} ${a.personal_code || ''} ${a.country || ''}`.toLowerCase().includes(q.toLowerCase())));
  for (const r of rows) {
    r.clients = await associateRepository.clients(Number(r.id));
    r.pending_bank = Number((await db.queryOne("SELECT COUNT(*) AS n FROM associate_bank_accounts WHERE status = 'pending' AND associate_id = :a", { a: r.id })).n);
    // D-293: new details still waiting for the associate's confirmation.
    r.awaiting_bank = Number((await db.queryOne("SELECT COUNT(*) AS n FROM associate_bank_accounts WHERE status = 'awaiting_confirmation' AND associate_id = :a", { a: r.id })).n);
    r.terms = termsText(r);
  }
  const data = {
    rows,
    status,
    q,
    brands, brand, brandNames, // D-431
    counts: await associateRepository.statusCounts(),
    statuses: associateRepository.STATUSES,
    canManage: can(req, 'manage_associates'),
    canBank: can(req, 'manage_associate_bank'),
    canRules: can(req, 'view_associate_commission_rules'), // D-292
    pendingBank: await associateBankRepository.pendingCount(),
    pendingRegistrations: await require('../repositories/associateRegistrationRepository').pendingCount(),
    pendingPriceRequests: await require('../services/priceRequestService').pendingCount(),
    kanbanUser: (await uiTemplateService.resolve(req.user.ui_template_preference_id || null)) === 'kanban',
  };
  if (await uiTemplateService.showsBoard(req)) {
    res.renderView('associates/index_kanban', data, 'layout/base');
    return;
  }
  res.renderView('associates/index', data, 'layout/base');
}

async function form(req, res, a) {
  res.renderView('associates/form', {
    editing: a,
    currencies: await lookupRepository.currencies(),
    users: await userRepository.listActive(),
    // Owner decision D-245 (4 Nov 2026): commission level (fixed) or the ladder — MD only.
    commissionLevels: (await pricingRepository.levels()).map((l) => ({ ...l, label: pricingService.levelLabel(l) })),
    canPricing: can(req, 'manage_associate_rules'), // D-411
    defaultMode: await require('../services/associateRateCard').defaultMode(a && a.brand_id ? Number(a.brand_id) : null), // D-450: Option 2 by default
  }, 'layout/base');
}

/** Owner decision D-245: the associate's commission mode and level, read only for people with manage_associate_rules (D-411). */
async function readCommissionLevel(req, existing) {
  // D-291 (11 Nov 2026): an existing associate's rule is changed on their page (Commission rule), with a reason.
  if (!can(req, 'manage_associate_rules') || existing) return [null, null];
  const body = req.body || {};
  const mode = String(body.commission_mode ?? '');
  if (!['rate_card', 'fixed', 'ladder'].includes(mode)) return [null, 'Choose the commission: Option 2 (per-client rate card), the ladder or a fixed level.'];
  let level = null;
  if (mode === 'fixed') {
    const l = await pricingRepository.findLevel(parseInt(body.commission_level_id, 10) || 0);
    const keeping = l && existing && Number(existing.commission_level_id || 0) === Number(l.id);
    if (!l || (Number(l.is_active) !== 1 && !keeping)) return [null, 'Choose an active commission level for a fixed level.'];
    level = Number(l.id);
  }
  return [{ mode, level }, null];
}

async function describeCommission(mode, levelId) {
  if (mode !== 'fixed') return mode === 'rate_card' ? 'Option 2 — per-client rate card' : 'Option 1 — the ladder';
  const l = await pricingRepository.findLevel(levelId);
  return `Fixed: ${l ? `${l.name} — ${pricingService.levelLabel(l)}` : '?'}`;
}

async function create(req, res) {
  await form(req, res, null);
}

async function edit(req, res) {
  const a = await found(req, res);
  if (a) await form(req, res, a);
}

/** D-264: the currencies an associate abroad can be paid in — the active currencies other than INR. */
async function abroadCurrencyCodes() {
  return (await lookupRepository.currencies()).map((c) => String(c.code || '')).filter((c) => c !== '' && c !== 'INR');
}

async function save(req, res) {
  const user = req.user;
  const id = req.params.id !== undefined ? parseInt(req.params.id, 10) : null;
  if (id !== null && await recordCheck.missing(req, res, 'associates', id, '/associates', 'associate')) return;
  const existing = id !== null ? await associateRepository.find(id) : null;
  const body = req.body || {};
  const data = {};
  for (const f of associateRepository.FIELDS) {
    const v = typeof body[f] === 'string' ? body[f].trim() : (Array.isArray(body[f]) ? '' : String(body[f] ?? '').trim());
    data[f] = v === '' ? null : v;
  }
  data.no_commission = body.no_commission ? 1 : 0;
  data.pan = data.pan !== null ? data.pan.toUpperCase() : null;
  data.gstin = data.gstin !== null ? data.gstin.toUpperCase() : null;
  // The status changes only through "Change status" (with a reason); a new associate starts as Invited.
  data.status = existing ? existing.status : 'invited';
  const errors = [];
  if (data.name === null || len(data.name) > 150) {
    errors.push('Enter the associate\'s name (up to 150 characters).');
  }
  if (!['india', 'abroad'].includes(data.based_in)) {
    errors.push('Choose whether the associate is in India or abroad.');
  }
  // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4): every associate is paid in rupees — the
  // commission is fixed in rupees at the exchange rate of the buyer's payment; abroad, his bank converts it.
  data.currency_code = 'INR';
  // D-461 (owner 4 Dec 2026): country, e-mail and phone are required. D-505 (owner 5 Dec 2026, changes D-461): the
  // address may be left empty when adding him — he completes it at registration, and his agreement waits for it
  // (D-504); once saved it stays required, so it is never cleared by mistake.
  for (const [f, l] of [['country', 'the country'], ['email', 'the e-mail (their portal login)'], ['phone', 'the phone number']]) {
    if (data[f] === null || String(data[f]).trim() === '') errors.push(`Enter ${l} — it is needed for their agreement.`);
  }
  const hadAddress = existing != null && String(existing.address || '').trim() !== '';
  if (data.address === null && hadAddress) {
    errors.push("Keep the associate's full address (house / flat no., street, city, postal code, country) — it is needed for their agreement.");
  } else if (data.address !== null && [...String(data.address)].length < 10) {
    errors.push("Enter the associate's full address (house / flat no., street, city, postal code, country), or leave it empty for them to complete.");
  }
  if (data.email !== null && (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email) || len(data.email) > 190)) {
    errors.push('Enter a valid email address.');
  } else if (data.email !== null) {
    const other = await associateRepository.findByEmail(data.email);
    if (other && Number(other.id) !== Number(id)) {
      errors.push('Another associate already uses this e-mail — it is their portal login.');
    }
  }
  for (const d of ['agreement_signed_on', 'agreement_ends_on']) {
    if (data[d] !== null && !DATE_RE.test(data[d])) {
      errors.push('Enter the agreement dates as dates.');
      break;
    }
  }
  if (data.agreement_signed_on !== null && data.agreement_ends_on !== null && data.agreement_ends_on <= data.agreement_signed_on) {
    errors.push('The agreement must end after it was signed.');
  }
  if (data.pan !== null && data.based_in === 'india' && !/^[A-Z]{5}\d{4}[A-Z]$/.test(data.pan)) {
    errors.push('Enter the PAN as on the card (e.g. ABCDE1234F).');
  }
  if (data.gstin !== null && !/^\d{2}[A-Z0-9]{13}$/.test(data.gstin)) {
    errors.push('Enter the 15-character GSTIN, or leave it empty.');
  }
  if (data.relationship_manager_id !== null && (!/^\d+$/.test(data.relationship_manager_id) || !(await userRepository.findById(parseInt(data.relationship_manager_id, 10))))) {
    errors.push('Choose who the associate reports to from the list.');
  }
  for (const [f, max] of [['country', 80], ['phone', 40], ['tax_id', 50], ['notes', 500], ['address', 1000]]) {
    if (data[f] !== null && len(data[f]) > max) {
      errors.push(`The ${f} is too long (up to ${max} characters).`);
    }
  }
  // Owner decision 2026-10-30: the signed agreement is kept with its date.
  const hasUpload = Boolean(req.file && req.file.originalname);
  if (data.agreement_signed_on !== null && !hasUpload && !(existing && existing.agreement_file_id)) {
    errors.push('Attach the signed agreement (PDF, photo or Word) with its signing date.');
  }
  if ((hasUpload || (existing && existing.agreement_file_id)) && data.agreement_signed_on === null) {
    errors.push('Enter the date the agreement was signed with its signed copy.');
  }
  const [commission, commissionError] = await readCommissionLevel(req, existing);
  if (commissionError) errors.push(commissionError);
  const backTo = id ? `/associates/${id}/edit` : '/associates/new';
  if (errors.length) {
    flash.set(req, 'error', errors.join(' '));
    res.redirect(backTo);
    return;
  }
  let fileId = null;
  if (hasUpload) {
    try {
      fileId = await fileUploadService.handleUpload(req, 'agreement_file', 'associate_agreement', 'associates/agreements', null, null, user.id, null, data.name, 'Signed associate agreement');
    } catch (e) {
      flash.setErrorFromException(req, e);
      res.redirect(backTo);
      return;
    }
  }
  let savedId = id;
  if (id === null) {
    savedId = await associateRepository.create(data, user.id);
    await associateRepository.setFields(savedId, { access_level: 'starter' }); // D-261: a new associate starts on Starter
    await auditLogRepository.log(user.id, 'ASSOCIATE_ADDED', 'associates', savedId, null, null, data.name);
    await associateEventRepository.add(savedId, 'registered', `Associate registered by ${user.name}.`, null, null, null, user.id, false);
    flash.set(req, 'success', `Associate "${data.name}" added. Next: upload their KYC, have Accounts verify their bank, then send portal access and set them Active.`);
  } else {
    await associateRepository.update(id, data);
    await auditLogRepository.log(user.id, 'ASSOCIATE_UPDATED', 'associates', id, null, null, JSON.stringify(data));
    if (Number(existing.no_commission || 0) !== Number(data.no_commission || 0)) {
      await associateEventRepository.add(id, 'rates_changed', `Commission terms changed by ${user.name} — applies to new quotes; orders with a Proforma Invoice keep the level fixed on them.`, null, null, null, user.id, true);
    }
    flash.set(req, 'success', `Associate "${data.name}" saved.`);
  }
  if (commission !== null) {
    const before = `${(existing && existing.commission_mode) || 'ladder'}:${(existing && existing.commission_level_id) || ''}`;
    const after = `${commission.mode}:${commission.level || ''}`;
    await pricingRepository.setAssociateCommission(savedId, commission.mode, commission.level);
    if (!existing || before !== after) {
      const oldText = existing ? await describeCommission((existing.commission_mode) || 'ladder', existing.commission_level_id) : null;
      const newText = await describeCommission(commission.mode, commission.level);
      await auditLogRepository.log(user.id, 'ASSOCIATE_COMMISSION_LEVEL_CHANGED', 'associates', savedId, 'commission_level', oldText, newText);
      if (existing) {
        await associateEventRepository.add(savedId, 'rates_changed', `Commission level changed by ${user.name} to ${newText} — applies to new quotes only.`, null, null, null, user.id, false);
      }
    }
  }
  if (fileId !== null) {
    await associateRepository.setAgreementFile(savedId, fileId);
    await auditLogRepository.log(user.id, 'ASSOCIATE_AGREEMENT_UPLOADED', 'associates', savedId, 'agreement_file_id', existing && existing.agreement_file_id ? String(existing.agreement_file_id) : null, String(fileId));
  }
  res.redirect(`/associates/${savedId}`);
}

/** One associate: profile, rates, portal, clients, invitations, bank, documents, commission, history, messages. */
async function show(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const id = Number(a.id);
  const canManage = can(req, 'manage_associates');
  const canBank = can(req, 'manage_associate_bank');
  // Owner decision D-245: the fixed commission level, when the associate has one.
  let commissionLevel = null;
  if ((a.commission_mode || 'ladder') === 'fixed' && a.commission_level_id) {
    const l = await pricingRepository.findLevel(a.commission_level_id);
    if (l) commissionLevel = { ...l, label: pricingService.levelLabel(l) };
  }
  const docs = await associateDocumentRepository.forAssociate(id);
  const data = {
    a,
    commissionLevel,
    canManage,
    canBank,
    canBrand: can(req, 'manage_divisions') && require('../services/associateBrands').userBrandId(req.user) === null, // D-431/D-432: only the MD (and Admin), never a brand manager
    brandOf: await require('../services/associateBrands').forAssociate(a),
    usableBrands: await require('../repositories/associateBrandRepository').usable(),
    // D-292: the rule, level and progress only with "See associate commission rules"; others see "Set by the MD".
    rule: can(req, 'view_associate_commission_rules') ? await require('../services/associateCommission').ruleProgress(a) : null,
    // D-410: the price rule, what comes from the margin, and the ladder status per order (same permission as the rule).
    priceRule: can(req, 'view_associate_commission_rules') ? await require('../services/associateRules').priceRuleFor(a) : null,
    rightNow: can(req, 'view_associate_commission_rules')
      ? await require('../services/associateRules').rightNow(a, (await require('../services/associateCommission').levelForAssociate(a, null))[0]) : null,
    marginSoFar: can(req, 'view_associate_commission_rules') ? await require('../services/associateRules').marginSoFar(Number(a.id)) : null,
    advices: can(req, 'manage_associates') ? await require('../services/associatePaymentAdvice').forAssociate(Number(a.id)) : [], // D-410 (8)
    priceRules: require('../services/associateRules').PRICE_RULES,
    priceRuleText: require('../services/associateRules').PRICE_RULE_TEXT,
    companyPriceRule: (await require('../services/associateRules').companyPriceRule()).rule,
    groupDays: await require('../services/associateRules').groupDays(Number(a.id)), // D-431: the brand's value
    minOrderInr: await require('../services/associateRules').minOrderInr(Number(a.id)),
    canPricing: can(req, 'manage_associate_rules'), // D-411
    canChangeLink: await associateService.canChangeLink(req),
    clients: await associatePortalRepository.clients(id),
    me: req.user,
    statuses: associateRepository.STATUSES,
  };
  if (canManage || canBank) {
    const payouts = canManage ? await associatePortalRepository.payouts(id) : [];
    const invoiceByPayout = {};
    for (const p of payouts) {
      p.month_label = incentiveService.monthLabel(String(p.incentive_month));
      // D-245 P3: why a due commission cannot be paid yet (due date, buyer claim).
      p.block = p.status === 'due' ? await require('../services/associateCommission').payBlockReason(p, associateService.todayIst()) : null;
      const inv = await associateDocumentRepository.invoiceForPayout(Number(p.id));
      if (inv) invoiceByPayout[p.id] = { id: Number(inv.id), reference: inv.reference };
    }
    const banks = await associateBankRepository.forAssociate(id);
    // D-293: the confirmation / verification state of each request, and what this user may do.
    const bankConfirmation = require('../services/associateBankConfirmation');
    const bankDetailsCheck = require('../services/bankDetailsCheck');
    for (const b of banks) {
      b.masked = associateBankRepository.masked(b);
      b.status_text = bankConfirmation.staffStatus(b);
      b.checks_text = bankDetailsCheck.checksText(b);
      b.own = Number(b.requested_by_user || 0) === Number(req.user.id);
    }
    data.bankTwo = (await bankDetailsCheck.people()) === 'two';
    data.maySelfVerify = await bankDetailsCheck.maySelfVerify(req.user.id);
    data.bankWaitFirst = await bankDetailsCheck.waitDays(true);
    data.bankWaitChange = await bankDetailsCheck.waitDays(false);
    data.bankConfirmDays = bankDetailsCheck.CONFIRM_DAYS;
    data.myId = Number(req.user.id);
    const usableBank = await associateBankRepository.usable(id);
    const invitations = await associateInvitationRepository.forAssociate(id);
    for (const inv of invitations) inv.usable = associateInvitationRepository.isUsable(inv);
    Object.assign(data, {
      orders: canManage ? await associatePortalRepository.orders(id) : [],
      payouts,
      invoiceByPayout,
      invitations,
      buyerLinks: await require('../services/associateStaffLinks').rows(a), // D-483
      buyerLinksMin: require('../services/associateStaffLinks').plusDays(require('../helpers/dbDateTime').todayIst(), 1),
      buyerLinksMax: require('../services/associateStaffLinks').plusDays(require('../helpers/dbDateTime').todayIst(), require('../services/associateStaffLinks').MAX_DAYS),
      invitationStatuses: associateInvitationRepository.STATUSES,
      banks,
      usableBank,
      usableBankMasked: usableBank ? associateBankRepository.masked(usableBank) : null,
      documents: docs,
      docKinds: associateDocumentRepository.KINDS,
      kyc: await associateKyc.checklist(a, docs),
      kycToStart: await associateKyc.missingToStart(a, docs), // D-504
      kycBeforePayout: (await associateKyc.missingBeforePayout(a, docs)).map((l) => require('../services/associateStaffView').shortLabel(l)),
      addressGrace: await associateKyc.addressGraceNote(a), // D-290
      agreementState: await associateKyc.agreementStatus(a, docs), // D-459
      activeWait: a.status === 'invited' ? await associateKyc.missingForActive(a) : null,
      kycComplete: await associateKyc.complete(a),
      referenceLocked: associateKyc.REFERENCE_LOCKED_KINDS,
      videoGrace: associateKyc.videoGraceNote(a), // D-417
      videoKycByName: a.video_kyc_by ? ((await require('../repositories/userRepository').findById(Number(a.video_kyc_by))) || {}).name || '' : '',
      todayIst: require('../helpers/dbDateTime').todayIst(),
      kycLabels: associateKyc.STATUS_LABELS,
      docRules: associateKyc.REFERENCE_RULES, docOtherRule: associateKyc.OTHER_RULE, allDocKinds: associateDocumentRepository.uploadKinds(String(a.based_in || ''), true), videoStaffChecks: associateKyc.VIDEO_STAFF_CHECKS, idDocTypes: associateKyc.ID_DOC_TYPES,
      events: await associateEventRepository.forAssociate(id, null, 200),
      messages: await associateEventRepository.messages(id),
      unlinkedClients: await associateRepository.unlinkedClients(),
      allAssociates: (await associateRepository.all()).filter((o) => Number(o.id) !== id),
      // D-245 P3: commission level or ladder, counting orders so far, when commission is paid.
      commissionNow: await (async () => {
        const associateCommission = require('../services/associateCommission');
        const [lvl, count] = await associateCommission.levelForAssociate(a, null);
        const set = await associateCommission.settings();
        return { label: associateCommission.levelLabel(lvl), count: count || 0, set, runLabel: associateCommission.runLabel(set),
          gstText: String(set.gst_pct.toFixed(2)).replace(/0+$/, '').replace(/\.$/, ''), threshold: set.threshold_inr.toLocaleString('en-US', { maximumFractionDigits: 0 }) };
      })(),
      rm: a.relationship_manager_id ? await userRepository.findById(Number(a.relationship_manager_id)) : null,
      associateLoginUrl: await associateService.loginUrlFor(a), // D-282; D-431: the brand's own login address: the permanent login page, with Copy
      tdsPct: await associateService.tdsPct(),
      tdsPctText: trimPct(await associateService.tdsPct()),
      // D-261: portal access level, track record and the "Ready for Quoting?" suggestion.
      portalAccess: await (async () => {
        const access = require('../services/associateAccess');
        const track = await access.trackRecord(id);
        const feats = await access.features(a);
        return {
          track, history: await access.history(id, 20), isMd: await require('../services/associateRules').canManage(req.user) /* D-411: may change the level */, upgradeAfter: await access.upgradeAfter(),
          suggest: await access.suggestUpgrade(a, track.completed_paid), level: access.level(a), describe: await access.describe(a),
          levels: access.ALL_LEVELS, features: Object.entries(access.FEATURES).filter(([k]) => k !== 'profile').map(([k, [label, help]]) => ({ key: k, label, help, on: !!feats[k] })),
          valueText: Object.entries(track.value).map(([c, v]) => `${c} ${Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`).join(' · '),
          old: require('../helpers/flash').pullOld(req),
        };
      })(),
    });
  }
  data.agreementCard = await require('./agreementController').partyCard(req, 'associate', a.id);
  data.topRate = await require('../services/associateTopRate').viewModel(a); // D-442
  // D-450 / D-454: Option 2 — agreements and clients' rates (with "See associate commission rules").
  data.rateCard = data.rule && data.rule.mode === 'rate_card' ? await require('../services/associateRateCard').viewModel(a) : null;
  data.badgeOf = associatePortalRepository.badge; // D-453: the stage of each order's commission (data-stage)
  // D-451: Generate agreement — the defaults, the number, and what was missing at the last try.
  if (data.canPricing && canManage) {
    data.agreementPreview = await require('../services/associateAgreementFill').preview(a);
    data.agreementMissing = (req.session.agreement_missing || {})[Number(a.id)] || [];
    if (req.session.agreement_missing) delete req.session.agreement_missing[Number(a.id)];
    data.agreementDownload = (req.session.agreement_download || {})[Number(a.id)] || null; // D-477: auto-download after Generate
    if (req.session.agreement_download) delete req.session.agreement_download[Number(a.id)];
    data.canAgreementImages = await isMdOrEd(req);
  }
  // D-468: the next step, the five key facts, "Waiting for you" and the tab counts (staff with the full page).
  data.agreementCopies = data.documents ? await require('../services/associateAgreementCopies').forStaff(a, data.documents) : null; // D-475
  data.canReplaceFinal = await isMdOrEd(req); // D-476
  data.sv = data.documents && data.kyc ? await require('../services/associateStaffView').summary(a, data.kyc, data.documents, data.banks || [], data.usableBank || null, data.clients || [], data.orders || [], data.messages || []) : null;
  res.renderView('associates/show', data, 'layout/base');
}

// ------------------------------------------------------------ status, portal, code

async function changeStatus(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const user = req.user;
  const status = String((req.body || {}).status || '');
  const reason = String((req.body || {}).reason || '').trim();
  const STATUSES = associateRepository.STATUSES;
  if (!Object.prototype.hasOwnProperty.call(STATUSES, status) || status === 'inactive') {
    flash.set(req, 'error', 'Choose the new status.');
  } else if (status === a.status) {
    flash.set(req, 'error', 'The associate already has this status.');
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Give the reason for the change (10 to 300 characters).');
  } else if (status === 'active' && a.status === 'invited' && (await associateKyc.missingForActive(a)).length) {
    // D-459 / D-462 (owner 4 Dec 2026): an Invited associate becomes Active only after KYC and his accepted signed agreement (bank details may come later).
    flash.set(req, 'error', `Not yet — still needed: ${(await associateKyc.missingForActive(a)).join(', ')}.`);
  } else {
    await associateRepository.setFields(Number(a.id), { status, status_reason: reason });
    await auditLogRepository.log(user.id, 'ASSOCIATE_STATUS_CHANGED', 'associates', Number(a.id), 'status', String(a.status), status);
    // AS-3: suspension holds every due payout; reactivation leaves the held ones for the MD to release one by one.
    if (status === 'suspended') {
      await db.execute("UPDATE incentive_payouts SET status = 'held', hold_reason = 'The associate is suspended.' WHERE associate_id = :a AND payee_kind = 'associate' AND status = 'due' AND amount_inr > 0", { a: a.id });
    }
    await associateService.notify(a, 'status_changed', `Your associate status is now: ${STATUSES[status]}. Reason: ${reason}`, null, null, null, user.id);
    flash.set(req, 'success', `Status changed to ${STATUSES[status]}.`);
  }
  back(res, a.id);
}

/** D-431: only the MD (and Admin, "Manage divisions") moves an associate to another brand, with a reason. New orders follow the new brand's rules. */
async function changeBrand(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const repo = require('../repositories/associateBrandRepository');
  const brands = require('../services/associateBrands');
  const raw = String((req.body || {}).brand_id || '').trim();
  const reason = String((req.body || {}).reason || '').trim();
  const brand = raw !== '' ? await repo.find(parseInt(raw, 10) || 0) : null;
  const oldBrand = await brands.forAssociate(a);
  const len = (v) => [...v].length;
  if (raw !== '' && (!brand || brand.status === 'inactive')) {
    flash.set(req, 'error', 'Choose a brand from the list.');
  } else if (Number((oldBrand && oldBrand.id) || 0) === Number((brand && brand.id) || 0)) {
    flash.set(req, 'error', 'The associate already has this brand.');
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Give the reason for the change (10 to 300 characters).');
  } else {
    await repo.setAssociateBrand(Number(a.id), brand ? Number(brand.id) : null);
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_BRAND_CHANGED', 'associates', Number(a.id), 'brand_id',
      oldBrand ? String(oldBrand.name) : 'NexaCrest', brand ? String(brand.name) : 'NexaCrest', reason);
    flash.set(req, 'success', `Brand changed to ${brand ? brand.name : 'NexaCrest (no brand)'}. New orders follow its rules; existing orders keep theirs.`);
  }
  back(res, a.id);
}

async function invitePortal(req, res) {
  const a = await found(req, res);
  if (!a) return;
  try {
    const out = {};
    const link = await associateService.invitePortal(Number(a.id), req.user.id, out);
    // D-280: "e-mailed" only when it was; the link is always shown to copy.
    flash.set(req, 'success', associateService.inviteOutcome(String(a.email), out.sent), link);
  } catch (e) {
    flash.set(req, 'error', e.message);
  }
  back(res, a.id, 'portal');
}

async function disablePortal(req, res) {
  const a = await found(req, res);
  if (!a) return;
  await associateRepository.setFields(Number(a.id), { portal_enabled: 0 });
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_PORTAL_DISABLED', 'associates', Number(a.id));
  await associateEventRepository.add(Number(a.id), 'portal_disabled', `Portal switched off by ${req.user.name}.`, null, null, null, req.user.id, false);
  flash.set(req, 'success', 'Portal switched off. Their clients stay as they are.');
  back(res, a.id, 'portal');
}

/** Opens the associate's portal exactly as they see it, read-only (every form post is refused). */
async function viewAs(req, res) {
  const a = await found(req, res);
  if (!a) return;
  await associatePortalService.startViewAs(req, req.user.id, Number(a.id));
  res.redirect('/associate');
}

function sendFile(res, filePath, name, mime) {
  if (!filePath || !fs.existsSync(filePath)) {
    res.status(404).send('The file is missing from storage.');
    return;
  }
  // eslint-disable-next-line no-control-regex
  const safe = String(name).replace(/[\x00-\x1F\x7F"/\\]/g, '-') || 'file';
  res.setHeader('Content-Type', mime);
  res.setHeader('Content-Disposition', `attachment; filename="${safe}"`);
  res.setHeader('Content-Length', String(fs.statSync(filePath).size));
  res.setHeader('Cache-Control', 'private, no-store');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.send(fs.readFileSync(filePath));
}

async function downloadAgreement(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const file = a.agreement_file_id ? await fileStoreRepository.find(Number(a.agreement_file_id)) : null;
  if (!file || !fs.existsSync(file.server_path)) {
    res.status(404).send('No signed agreement is on file for this associate.');
    return;
  }
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', Number(a.id), null, null, file.original_filename);
  sendFile(res, file.server_path, file.original_filename, file.mime_type || 'application/pdf'); // D-477: PDF, photo or Word
}

/**
 * D-445 (2 Dec 2026): the Agreement or the Addendum filled with this associate's details, ladder, highest rate,
 * new-client target and minimum order value (other placeholders stay yellow). "Manage associate rules" only.
 */
/** D-451: the MD and the ED (the four MD role names) may print NexaCrest's seal and signature images. */
async function isMdOrEd(req) {
  if (!req.user || !req.user.role_id) return false;
  const r = await db.queryOne('SELECT name FROM roles WHERE id = :id', { id: Number(req.user.role_id) });
  return !!r && ['Managing Director', 'Founder & Managing Director', 'Executive Director', 'Founder & Executive Director'].includes(String(r.name)); // ReportAccess MD_ROLE_NAMES
}

/**
 * D-451 (owner 3 Dec 2026, confirmed twice): "Generate agreement" — document, NexaCrest's signature, file. Every field
 * is filled; if anything is missing the page says what and where, and no file is made. Audit Log + numbered register.
 */
async function generateAgreement(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const back = (msg) => {
    flash.set(req, 'error', msg);
    res.redirect(`/associates/${Number(a.id)}#generate-agreement`);
  };
  if (!can(req, 'manage_associate_rules')) {
    res.status(403).send('Generating an agreement needs "Manage associate rules".');
    return;
  }
  const fill = require('../services/associateAgreementFill');
  const body = req.body || {};
  const kind = String(body.kind || '');
  const signature = String(body.signature || '');
  const format = String(body.format || '');
  if (!fill.KINDS[kind] || !fill.SIGNATURES[signature] || !fill.FORMATS[format]) return back("Choose the document, NexaCrest's signature and the file.");
  if (signature === 'images' && !(await isMdOrEd(req))) return back('Only the MD or the ED can print the seal and signature images. Choose wet ink.');
  // D-517 (owner 6 Dec 2026): step 4 removed — Generate always keeps the copy and downloads it; Download is also on every copy in the Agreement list.
  // Any posted 'deliver' value is ignored.
  const input = { agreement_no: String(body.agreement_no || '').trim(), agreement_dated: String(body.agreement_dated || '').trim(),
    effective_on: String(body.effective_on || '').trim(), place: String(body.place || '').trim() };
  const { todayIst } = require('../helpers/dbDateTime');
  if (input.agreement_dated !== '' && (!/^\d{4}-\d{2}-\d{2}$/.test(input.agreement_dated) || input.agreement_dated > todayIst())) return back('The date of the signed agreement must be a real date, today or earlier.');
  if (len(input.agreement_no) > 40) return back('The agreement number is at most 40 characters.');
  if (input.effective_on !== '' && (!/^\d{4}-\d{2}-\d{2}$/.test(input.effective_on) || Number.isNaN(Date.parse(input.effective_on)))) return back('Agreement starts on: enter a real date.');
  if (len(input.place) > 100) return back('Place of signing: at most 100 characters.');
  const r = await fill.build(a, kind, signature, input);
  if (r.missing) {
    req.session.agreement_missing = { ...(req.session.agreement_missing || {}), [Number(a.id)]: r.missing }; // listed in the Generate agreement box
    return back('The agreement was not made — some details are missing (listed below, with where to add them).');
  }
  if (r.error) return back(r.error);
  const title = `${kind === 'addendum' ? 'Associate Agreement Addendum' : 'Associate Agreement'} ${String(r.number).replace(/\//g, '-')} - ${String(a.name).replace(/[^\p{L}\p{N} .-]/gu, '')}`;
  let buf = r.buffer;
  if (format === 'pdf') {
    const wm = await require('../services/documentGenerationService').finalWatermark(); // D-501
    buf = await require('../services/pdfRenderService').renderPdfFromHtml(await require('../services/associateAgreementPdf').htmlFromDocx(buf, wm), fill.pdfReference(kind, r.number));
  }
  // D-475 (owner 4 Dec 2026): every generated copy is kept on the associate's page (staff only) until "Make available to the associate".
  const fsm = require('fs');
  const dir = `${require('../config/env').storageBasePath().replace(/\/+$/, '')}/associates/agreements`;
  fsm.mkdirSync(dir, { recursive: true });
  const uuid = `${require('crypto').randomBytes(16).toString('hex')}.${format}`;
  fsm.writeFileSync(`${dir}/${uuid}`, buf);
  const mime = format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
  const fileId = await require('../repositories/fileStoreRepository').insertGenerated(null, null, null, `${dir}/${uuid}`, uuid, `${title}.${format}`, buf.length, mime, req.user.id, true);
  const docId = await fill.record(a, kind, signature, format, r.number, r.effective_on, req.user.id, fileId, false);
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_AGREEMENT_GENERATED', 'associates', Number(a.id), null, null,
    `${r.number} — ${kind === 'addendum' ? 'Addendum' : 'Agreement'}, Option ${fill.optionOf(a)}, ${signature === 'wet' ? 'wet ink' : 'seal and signature images'}, ${format.toUpperCase()}`);
  // The page always comes back (so the button does not stay on "Working…" and the new copy is listed at once);
  // the copy then downloads by itself from the list (D-477, app.js, data-auto-download) — always, since D-517.
  req.session.agreement_download = { ...(req.session.agreement_download || {}), [Number(a.id)]: docId };
  flash.set(req, 'success', `Agreement ${r.number} made, kept on the associate's page and downloaded (not shown to the associate yet).`);
  res.redirect(`/associates/${Number(a.id)}#agreement-copies`);
}

/** D-476 (owner 4 Dec 2026: "yes 1"): the MD / ED replace a wrong copy signed by both, with a reason; the old copy is kept. */
async function replaceAgreementSignedByBoth(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const back = (type, msg) => { flash.set(req, type, msg); res.redirect(`/associates/${Number(a.id)}#agreement-copies`); };
  if (!(await isMdOrEd(req))) return back('error', 'Only the MD or the ED can replace the copy signed by both.');
  const reason = String((req.body || {}).reason || '').trim();
  if (!a.agreement_file_id) return back('error', 'There is no copy signed by both to replace.');
  if ([...reason].length < 10 || [...reason].length > 300) return back('error', 'Say why the copy is replaced (10 to 300 characters).');
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'document', 'associate_agreement', 'associates/agreements', null, null, req.user.id, null, a.name, 'Associate agreement signed by both parties (replacement)');
  } catch (e) {
    return back('error', e.message);
  }
  const error = await associateKyc.replaceFinal(a, fileId, reason, req.user.id);
  return back(error ? 'error' : 'success', error || 'Copy signed by both replaced — the old copy stays in the list; the associate sees the new one and was told.');
}

/** D-476: staff download an earlier or replaced copy signed by both. */
async function downloadAgreementFinal(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const row = await db.queryOne('SELECT file_id FROM associate_agreement_finals WHERE id = :id AND associate_id = :a', { id: Number(req.params.finalId) || 0, a: Number(a.id) });
  const file = row ? await fileStoreRepository.find(Number(row.file_id)) : null;
  if (!file) {
    res.status(404).send('That copy was not found.');
    return;
  }
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', Number(a.id), null, null, file.original_filename);
  sendFile(res, file.server_path, file.original_filename, file.mime_type || 'application/pdf');
}

async function agreementDocument(associateId, docId) {
  return (await db.queryOne('SELECT * FROM associate_agreement_documents WHERE id = :id AND associate_id = :a', { id: Number(docId) || 0, a: Number(associateId) })) || null;
}

/** D-475: the generated copy NexaCrest chose is shown in his portal to sign; he is e-mailed (portal notice + e-mail). */
async function makeAgreementAvailable(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const back = (type, msg) => { flash.set(req, type, msg); res.redirect(`/associates/${Number(a.id)}#agreement-copies`); };
  const doc = await agreementDocument(a.id, req.params.docId);
  let error = null;
  if (!doc || !doc.file_id) error = 'That copy was not kept, so it cannot be made available — generate it again.';
  else if (doc.sent_to_portal_at) error = 'That copy is already available to the associate.';
  else if (!(await associateKyc.complete(a))) error = `Only once the associate's ID proof, address proof and details are in (D-459, D-504): ${(await associateKyc.missingToStart(a)).join(', ')}.`;
  else if ((await associateKyc.agreementStatus(a)).status === 'pending') error = 'The associate has already signed a copy — upload the copy signed by both, or send their copy back first.';
  if (error) return back('error', error);
  await db.execute('UPDATE associate_agreement_documents SET sent_to_portal_at = NOW() WHERE id = :id', { id: Number(doc.id) });
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_AGREEMENT_MADE_AVAILABLE', 'associates', Number(a.id), null, null, String(doc.agreement_no));
  await associateService.notify(a, 'agreement_to_sign', `Your agreement ${doc.agreement_no} is ready. Log in to your portal (My profile → Agreement), download it, sign every page and upload the signed copy there. Your account becomes active once NexaCrest has signed it too.`, null, null, null, req.user.id);
  return back('success', `Agreement ${doc.agreement_no} is now in the associate's portal to sign — the associate was told by e-mail and a portal notice.${a.agreement_file_id ? ' This is a later agreement: the associate stays Active and keeps their current copy until both have signed this one.' : ''}`);
}

/** D-475: staff download any kept generated copy. */
async function downloadAgreementDocument(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const doc = await agreementDocument(a.id, req.params.docId);
  const file = doc && doc.file_id ? await fileStoreRepository.find(Number(doc.file_id)) : null;
  if (!file) {
    res.status(404).send('That copy was not kept.');
    return;
  }
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', Number(a.id), null, null, file.original_filename);
  sendFile(res, file.server_path, file.original_filename, file.mime_type || 'application/pdf');
}

/** D-475: NexaCrest uploads the copy signed by both — that accepts his signed copy and (D-459) makes him Active. */
async function uploadAgreementSignedByBoth(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const back = (type, msg) => { flash.set(req, type, msg); res.redirect(`/associates/${Number(a.id)}#agreement-copies`); };
  if ((await associateKyc.agreementStatus(a)).status !== 'pending') return back('error', "The associate has not uploaded a signed agreement waiting for NexaCrest's signature.");
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'document', 'associate_agreement', 'associates/agreements', null, null, req.user.id, null, a.name, 'Associate agreement signed by both parties');
  } catch (e) {
    return back('error', e.message);
  }
  const error = await associateKyc.countersign(a, fileId, req.user.id);
  const now = await associateRepository.find(Number(a.id));
  return back(error ? 'error' : 'success', error || `Copy signed by both uploaded — the associate can download it in their portal.${now && now.status === 'active' && a.status !== 'active' ? ' The associate is now Active.' : ''}`);
}

// ------------------------------------------------------------ client links (guarantee 3)

/** A staff link: a client already on file that the associate introduced (manage_associates); the lock starts now. */
async function linkClient(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = req.body || {};
  const clientId = parseInt(body.client_id || 0, 10) || 0;
  const registeredOn = String(body.registered_on || '');
  const reason = String(body.reason || '').trim();
  const client = clientId > 0 ? await clientRepository.find(clientId) : null;
  if (!client || !DATE_RE.test(registeredOn) || registeredOn > associateService.todayIst()) {
    flash.set(req, 'error', 'Choose the client and the date the associate introduced them (today or earlier).');
  } else if (client.associate_id) {
    flash.set(req, 'error', 'This client is already linked to an associate — only the MD can change that link.');
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Say how the associate introduced this client (10 to 300 characters).');
  } else {
    await associateService.linkClient(clientId, Number(a.id), 'staff', null, registeredOn, req.user.id);
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_CLIENT_LINKED', 'clients', clientId, 'associate_id', null, String(a.id));
    const until = associateService.addMonths(associateService.todayIst(), await associateService.protectionMonths());
    await associateService.notify(a, 'client_accepted', `${client.company_legal_name} is now registered as your client (NexaCrest linked them to you: ${reason}). Once they place an order, they stay your client while your agreement runs; if they place no order by ${dates.short(until)}, the registration ends.`, clientId, null, null, req.user.id);
    flash.set(req, 'success', 'Client linked to the associate.');
  }
  back(res, a.id, 'clients');
}

/** D-483 (owner 4 Dec 2026): staff change a buyer registration link's expiry (tomorrow to 90 days), with a reason. */
async function changeLinkExpiry(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = req.body || {};
  const [ok, msg] = await require('../services/associateStaffLinks').changeExpiry(a, req.params.invId, body.expires_on, body.reason, req.user.id);
  flash.set(req, ok ? 'success' : 'error', msg);
  back(res, a.id, 'buyer-links');
}

/** D-483: staff end a buyer registration link now, with a reason; he is told. */
async function endLink(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const [ok, msg] = await require('../services/associateStaffLinks').end(a, req.params.invId, (req.body || {}).reason, req.user.id);
  flash.set(req, ok ? 'success' : 'error', msg);
  back(res, a.id, 'buyer-links');
}

/** Guarantee 3: only the MD removes or moves a client's associate, with a written reason; the associate is told at once. */
async function unlinkClient(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const clientId = parseInt(req.params.clientId, 10);
  const reason = String((req.body || {}).reason || '').trim();
  const moveTo = parseInt((req.body || {}).move_to || 0, 10) || 0;
  if (await recordCheck.missing(req, res, 'clients', clientId, `/associates/${a.id}`, 'client link', { associate_id: Number(a.id) })) return;
  if (!(await associateService.canChangeLink(req))) {
    flash.set(req, 'error', 'Only the MD, the ED and people with "Manage associate rules" can change or remove a client\'s associate.');
    res.status(403);
    back(res, a.id, 'clients');
    return;
  }
  const target = moveTo > 0 ? await associateRepository.find(moveTo) : null;
  if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Write the reason (10 to 300 characters) — the associate is shown it.');
  } else if (moveTo > 0 && (!target || moveTo === Number(a.id))) {
    flash.set(req, 'error', 'Choose the other associate.');
  } else {
    const client = await clientRepository.find(clientId);
    if (target) {
      await associateService.linkClient(clientId, Number(target.id), 'md_change', null, associateService.todayIst(), req.user.id);
      await associateService.notify(target, 'link_changed', `${client.company_legal_name} is now registered as your client (decided by NexaCrest management: ${reason}).`, clientId, null, null, req.user.id);
    } else {
      await db.execute('UPDATE clients SET associate_id = NULL, associate_registered_on = NULL, associate_locked_until = NULL, associate_source = NULL, associate_invitation_id = NULL WHERE id = :id', { id: clientId });
    }
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_CLIENT_UNLINKED', 'clients', clientId, 'associate_id', String(a.id), target ? String(target.id) : null);
    await associateService.notify(a, 'link_changed', `${client.company_legal_name} is no longer registered as your client. Decided by NexaCrest management. Reason: ${reason}`, clientId, null, null, req.user.id);
    flash.set(req, 'success', target ? `Client moved to ${target.name}; both associates were told.` : 'Client unlinked; the associate was told.');
  }
  back(res, a.id, 'clients');
}

// ------------------------------------------------------------ bank (AS-7)

/** Checks a bank form (associate's request or staff entry). Returns the error string, or the cleaned fields. */
function validateBank(associate, post) {
  const d = {};
  for (const f of ['holder_name', 'account_number', 'account_number_confirm', 'ifsc', 'swift', 'bank_name', 'bank_branch_address', 'intermediary_bank', 'account_currency']) {
    d[f] = typeof post[f] === 'string' ? post[f].trim() : '';
  }
  d.account_number = d.account_number.replace(/\s+/g, '').toUpperCase();
  d.account_number_confirm = d.account_number_confirm.replace(/\s+/g, '').toUpperCase();
  d.ifsc = d.ifsc.toUpperCase();
  d.swift = d.swift.toUpperCase();
  d.account_currency = (d.account_currency || String(associate.currency_code || 'INR')).toUpperCase();
  const india = (associate.based_in || 'india') === 'india';
  const SWIFT = /^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/;
  if (len(d.holder_name) < 2 || len(d.holder_name) > 150) return `Enter the account holder's name as the bank has it${india ? ' (as on the PAN)' : ''}.`;
  if (!/^[A-Z0-9]{6,34}$/.test(d.account_number)) return india ? 'Enter the account number (6 to 34 letters or digits).' : 'Enter the IBAN or account number (6 to 34 letters or digits).';
  if (d.account_number !== d.account_number_confirm) return 'The two account numbers do not match — type it again.';
  if (india && !/^[A-Z]{4}0[A-Z0-9]{6}$/.test(d.ifsc)) return 'Enter the 11-character IFSC (e.g. HDFC0001234).';
  if (!india && !SWIFT.test(d.swift)) return 'Enter the bank\'s SWIFT / BIC (8 or 11 characters).';
  if (d.swift !== '' && !SWIFT.test(d.swift)) return 'Enter the SWIFT / BIC as 8 or 11 characters, or leave it empty.';
  if (len(d.bank_name) < 2 || len(d.bank_name) > 150) return 'Enter the bank\'s name.';
  if (!india && len(d.bank_branch_address) < 5) return 'Enter the bank\'s address (needed for a foreign transfer).';
  if (len(d.bank_branch_address) > 300 || len(d.intermediary_bank) > 300) return 'The bank address or intermediary bank is too long.';
  if (!/^[A-Z]{3}$/.test(d.account_currency)) return 'Choose the account currency.';
  delete d.account_number_confirm;
  return d;
}

/** Accounts enter the bank details themselves (from the associate's signed form) — the holder confirms them, then one person (or two, by the setting) verifies them. */
/**
 * Accounts enter the bank details themselves (from the associate's signed form). D-293: the associate
 * confirms them first (portal + e-mailed code), then one person other than the enterer verifies them.
 */
async function addBank(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const result = validateBank(a, req.body || {});
  if (typeof result === 'string') {
    flash.set(req, 'error', result);
    back(res, a.id, 'bank');
    return;
  }
  try {
    result.proof_file_id = await fileUploadService.handleUpload(req, 'proof_file', 'associate_document', 'associates/bank', null, null, req.user.id, null, a.name, 'Bank proof');
  } catch (e) {
    flash.set(req, 'error', 'Attach a cancelled cheque or a bank letter (PDF or image).');
    back(res, a.id, 'bank');
    return;
  }
  const id = await associateBankRepository.request(Number(a.id), result, false, req.user.id);
  await require('../services/associateBankConfirmation').start(id, a, false, req.user.id);
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  flash.set(req, 'success', `Bank details recorded. The associate must now confirm them in their portal (they were e-mailed, ${bankDetailsCheck.CONFIRM_DAYS} days to answer); then `
    + ((await bankDetailsCheck.people()) === 'two' ? 'two people other than you check them.' : 'one person other than you verifies them.'));
  back(res, a.id, 'bank');
}

/** D-293: the checks every verifier must pass — confirmed by the associate, not the enterer (unless the self-approval rule allows, with a reason). */
async function bankCheckRefusal(bank, uid, body) {
  if (bank.status === 'awaiting_confirmation') return 'Verify is available once the associate confirms the new details.';
  if (bank.status !== 'pending') return 'This request is no longer waiting to be checked.';
  return require('../services/bankDetailsCheck').selfCheckError(bank.requested_by_user ?? null, uid, (body || {}).self_reason);
}

/** Two-people setting only: the first of the two checks (with the "how I checked" ticks). */
async function firstCheck(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  const bank = await associateBankRepository.find(parseInt(req.params.bankId, 10));
  const uid = Number(req.user.id);
  const body = req.body || {};
  const [checks, checkError] = bankDetailsCheck.readChecks(body);
  let refusal = null;
  if (!bank || Number(bank.associate_id) !== Number(a.id)) {
    flash.set(req, 'error', 'Bank request not found.');
  } else if ((await bankDetailsCheck.people()) !== 'two') {
    flash.set(req, 'error', 'One person verifies bank details — use Verify.');
  } else if ((refusal = await bankCheckRefusal(bank, uid, body)) !== null) {
    flash.set(req, 'error', refusal);
  } else if (checkError) {
    flash.set(req, 'error', checkError);
  } else if (!(await associateBankRepository.firstCheck(Number(bank.id), uid, bankDetailsCheck.checksText(checks)))) {
    flash.set(req, 'error', 'This request was already checked or is no longer pending.');
  } else {
    const selfReason = Number(bank.requested_by_user || 0) === uid ? String(body.self_reason || '').trim() : null;
    await associateBankRepository.saveChecks(Number(bank.id), checks, selfReason);
    await auditLogRepository.log(uid, 'ASSOCIATE_BANK_FIRST_CHECK', 'associate_bank_accounts', Number(bank.id), null, null, bankDetailsCheck.checksText(checks), selfReason);
    flash.set(req, 'success', 'First check recorded. A different person now verifies it.');
  }
  back(res, a.id, 'bank');
}

/**
 * D-293: Verify — one person (default), ticking at least 2 of the checks; with the "Two people" setting, the
 * second person after the first check. Usable after the waiting days (first account / change of account).
 * The associate is always e-mailed (the bank-changed alert, MUST).
 */
async function verifyBank(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  const bank = await associateBankRepository.find(parseInt(req.params.bankId, 10));
  const uid = Number(req.user.id);
  const body = req.body || {};
  const two = (await bankDetailsCheck.people()) === 'two';
  const [checks, checkError] = two ? [null, null] : bankDetailsCheck.readChecks(body);
  const wait = bank ? await bankDetailsCheck.waitDays(!(await associateBankRepository.hasVerified(Number(bank.associate_id), Number(bank.id)))) : 0;
  let refusal = null;
  if (!bank || Number(bank.associate_id) !== Number(a.id)) {
    flash.set(req, 'error', 'Bank request not found.');
  } else if ((refusal = await bankCheckRefusal(bank, uid, body)) !== null) {
    flash.set(req, 'error', refusal);
  } else if (two && !bank.first_checked_by) {
    flash.set(req, 'error', 'Record the first check before verifying.');
  } else if (two && Number(bank.first_checked_by) === uid) {
    flash.set(req, 'error', 'A different person must verify — you already acted on this request.');
  } else if (checkError) {
    flash.set(req, 'error', checkError);
  } else if (!(two ? await associateBankRepository.verify(Number(bank.id), uid, wait) : await associateBankRepository.verifyOne(Number(bank.id), uid, wait))) {
    flash.set(req, 'error', 'This request is no longer pending.');
  } else {
    const selfReason = Number(bank.requested_by_user || 0) === uid ? String(body.self_reason || '').trim() : null;
    if (checks) await associateBankRepository.saveChecks(Number(bank.id), checks, selfReason);
    const b = await associateBankRepository.find(Number(bank.id));
    await auditLogRepository.log(uid, 'ASSOCIATE_BANK_VERIFIED', 'associate_bank_accounts', Number(bank.id), 'status', 'pending', 'verified',
      `${checks ? `Checked: ${bankDetailsCheck.checksText(checks)}. ` : ''}${selfReason !== null ? `Own entry — reason: ${selfReason}` : ''}`.trim() || null);
    // ACCESS / SECURITY-CRITICAL e-mail (MUST — the bank-changed alert, kept): always sent through the existing mail send.
    const mailed = await associateService.notify(a, 'bank_changed', `We have checked your bank account ${associateBankRepository.masked(b)}. We will pay into it from `
      + `${dates.short(String(b.usable_from))}. If you did not ask for this change, contact NexaCrest at once.`, null, null, null, uid);
    // D-280: "e-mailed" only when it was.
    await associateKyc.activateIfReady(Number(a.id), uid); // D-459
    flash.set(req, 'success', `Verified. Usable from ${dates.short(String(b.usable_from))}${mailed ? '; the associate was e-mailed.' : '; the associate sees it in their portal (the e-mail could not be sent).'}`);
  }
  back(res, a.id, 'bank');
}

/** D-293: "Remind associate" — the confirmation e-mail again while they have not answered. */
async function remindBank(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const bank = await associateBankRepository.find(parseInt(req.params.bankId, 10));
  if (!bank || Number(bank.associate_id) !== Number(a.id) || !(await require('../services/associateBankConfirmation').remind(Number(bank.id), req.user.id))) {
    flash.set(req, 'error', 'These bank details are no longer waiting for the associate.');
  } else {
    flash.set(req, 'success', 'Reminder e-mailed to the associate.');
  }
  back(res, a.id, 'bank');
}

// ------------------------------------------------------------ D-291: commission rule (the MD)

/** The rule page: Standard ladder / Own ladder (a copy of the standard ladder to change) / Fixed %. */
/** D-450: the Option 2 rates shown on the rule form — his current agreement's, or the defaults — and where they come from. */
async function rateCardNow(a) {
  const rc = require('../services/associateRateCard');
  const num = (v) => Number(v).toFixed(2).replace(/\.?0+$/, '');
  const max = await rc.maxPct();
  const base = { rcMax: max, rcMaxText: rc.pct(max) };
  const p = rc.isRateCard(a) ? await rc.currentPeriod(a) : null;
  if (p) {
    const dates = require('../helpers/dates');
    return { ...base, rc: { first_pct: num(p.first_pct), repeat_pct: num(p.repeat_pct), earning_months: Number(p.earning_months), agreement_months: rc.monthsBetween(p.starts_on, p.ends_on) },
      rcFrom: `Current agreement (${dates.short(p.starts_on)} – ${dates.short(p.ends_on)}). A change applies to clients registered from today.` };
  }
  const c = await rc.defaultCard(a);
  return { ...base, rc: { first_pct: num(c.first_pct), repeat_pct: num(c.repeat_pct), earning_months: c.earning_months, agreement_months: c.agreement_months },
    rcFrom: 'The default rates (brand / company — Associates › Commission settings). Change them here for this associate.' };
}

async function commissionRule(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const associateCommission = require('../services/associateCommission');
  let chosen = String(req.query.rule || a.commission_mode || 'ladder');
  if (!associateCommission.RULE_LABELS[chosen]) chosen = 'ladder';
  const own = await pricingRepository.ownLadder(Number(a.id));
  const standard = await pricingRepository.ladder();
  const rows = (own.length ? own : standard).map((s) => ({ from_order: s.from_order, to_order: s.to_order, level_id: s.level_id }));
  const blank = { from_order: '', to_order: '', level_id: '' };
  const levels = (await pricingRepository.levels()).map((l) => ({ ...l, label: pricingService.levelLabel(l) }));
  res.renderView('associates/commission_rule', {
    a, chosen, rows: [...rows, blank, { ...blank }], levels, ruleLabels: associateCommission.RULE_LABELS,
    currentRule: associateCommission.RULE_LABELS[a.commission_mode] || 'Standard ladder', standardSummary: associateCommission.ladderSummary(standard),
    // D-442: the associate's own number of new clients a year, and the highest % allowed.
    // D-450: Option 2 — his current rates, or the brand / company defaults for an associate not on Option 2 yet.
    ...(await rateCardNow(a)),
    targetInfo: await (async () => { const tr = require('../services/associateTopRate'); const [t, from] = await tr.targetFor(a);
      return { own: a.new_client_target ?? '', placeholder: `empty = ${from === 'associate' ? 'company' : from} (${from === 'associate' ? await tr.companyTarget() : t})`,
        maxPct: String((await tr.maxPct()).toFixed(2)).replace(/\.?0+$/, '') }; })(),
  }, 'layout/base');
}

/** D-410 (8): sends a payment advice as PDF or Word. */
async function sendAdvice(res, advice, format) {
  const advices = require('../services/associatePaymentAdvice');
  const docx = format === 'docx';
  const bytes = docx ? await advices.docx(advice) : await advices.pdf(advice);
  res.setHeader('Content-Type', docx ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/pdf');
  res.setHeader('Content-Disposition', `attachment; filename="${advices.fileName(advice, docx ? 'docx' : 'pdf')}"`);
  res.send(Buffer.from(bytes));
}

/** D-410 (8): staff download of one of this associate's payment advices. */
async function paymentAdvice(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const advice = await require('../services/associatePaymentAdvice').find(parseInt(req.params.adviceId, 10));
  if (!advice || Number(advice.associate_id) !== Number(a.id)) {
    res.status(404).send('Payment advice not found.');
    return;
  }
  await sendAdvice(res, advice, String(req.params.format || 'pdf'));
}

/** D-410 (8): the MD corrects a payment advice — a new "Rev n" with a reason; the old one is kept, marked superseded. */
async function revisePaymentAdvice(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const advices = require('../services/associatePaymentAdvice');
  const advice = await advices.find(parseInt(req.params.adviceId, 10));
  const error = !advice || Number(advice.associate_id) !== Number(a.id) ? 'That payment advice no longer exists.'
    : await advices.revise(Number(advice.id), String((req.body || {}).reason ?? ''), req.user.id);
  flash.set(req, error === null ? 'success' : 'error', error ?? 'Corrected advice made. The associate sees the new one; the earlier one is kept and marked superseded.');
  res.redirect(`/associates/${Number(a.id)}#payment-advices`);
}

/** D-410: the associate's own choice of what the client's price includes (empty = the company setting). MD, with a reason. */
async function savePriceRule(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const rules = require('../services/associateRules');
  const body = req.body || {};
  const back = `/associates/${Number(a.id)}#commission-rule`;
  const fail = (msg) => {
    flash.set(req, 'error', msg);
    res.redirect(back);
  };
  const rule = String(body.price_rule || '');
  const reason = String(body.price_rule_reason || '').trim();
  if (rule !== 'company' && !rules.PRICE_RULES[rule]) return fail("Choose what this associate's client prices include.");
  let pct = null;
  if (rule === 'fixed') {
    const v = String(body.price_rule_fixed_pct ?? '').trim();
    if (!/^\d{1,2}(\.\d{1,2})?$/.test(v) || Number(v) > 50) return fail('Enter the fixed % from 0 to 50, with at most 2 decimals.');
    pct = Number(v).toFixed(2);
  }
  if (len(reason) < 10) return fail('Give the reason for the change (at least 10 characters) — it is kept in the Audit Log.');
  const before = !a.price_rule_override ? 'company setting' : `${a.price_rule_override}${a.price_rule_fixed_pct !== null && a.price_rule_fixed_pct !== undefined ? ` ${Number(a.price_rule_fixed_pct).toFixed(2)}%` : ''}`;
  const after = rule === 'company' ? 'company setting' : `${rule}${pct !== null ? ` ${pct}%` : ''}`;
  await db.execute('UPDATE associates SET price_rule_override = :r, price_rule_fixed_pct = :p WHERE id = :id',
    { r: rule === 'company' ? null : rule, p: pct, id: Number(a.id) });
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_PRICE_RULE_CHANGED', 'associates', Number(a.id), 'price_rule_override', before, `${after} — reason: ${reason}`);
  flash.set(req, 'success', "Saved. New prices for this associate's clients follow it; orders with fixed prices keep theirs.");
  res.redirect(back);
}

async function saveCommissionRule(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const associateCommission = require('../services/associateCommission');
  const body = req.body || {};
  const mode = String(body.rule || '');
  const reason = String(body.reason || '').trim();
  const fail = (msg) => {
    flash.set(req, 'error', msg);
    res.redirect(`/associates/${Number(a.id)}/commission-rule?rule=${encodeURIComponent(mode)}`);
  };
  if (!associateCommission.RULE_LABELS[mode]) return fail('Choose the rule: Option 2 (per-client rate card), Standard ladder, Own ladder or Fixed %.');
  if (len(reason) < 10 || len(reason) > 300) return fail('Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
  const levelsById = {};
  for (const l of await pricingRepository.levels()) levelsById[Number(l.id)] = l;
  let levelId = null;
  let steps = [];
  if (mode === 'fixed') {
    const l = levelsById[parseInt(body.commission_level_id, 10) || 0];
    if (!l || (Number(l.is_active) !== 1 && Number(a.commission_level_id || 0) !== Number(l.id))) return fail('Choose an active commission level for the fixed %.');
    levelId = Number(l.id);
  } else if (mode === 'own_ladder') {
    const [parsed, errors] = pricingService.readLadderForm(body, levelsById);
    if (errors.length) return fail(`Own ladder: ${errors.join(' ')}`);
    steps = parsed;
  }
  // D-442 (a): no level above the highest commission % allowed.
  const topRate = require('../services/associateTopRate');
  const cap = await topRate.maxPct();
  const used = mode === 'fixed' ? [levelId] : (mode === 'own_ladder' ? steps.map((st) => Number(st.level_id)) : []);
  for (const lid of used) {
    const l = levelsById[Number(lid)];
    if (l && (l.kind || 'pct') === 'pct' && Number(l.value) > cap + 0.00001) {
      return fail(`Level "${l.name}" is above the highest commission % allowed (${String(cap.toFixed(2)).replace(/\.?0+$/, '')}%, D-442).`);
    }
  }
  // D-442: the associate's own number of new clients a year to keep his top rate (empty = brand / company).
  const oldTarget = a.new_client_target !== undefined && a.new_client_target !== null ? Number(a.new_client_target) : null;
  // Shown only for the ladder rules: when the box is hidden (not sent), the stored number stays.
  const rawTarget = Object.prototype.hasOwnProperty.call(body, 'new_client_target') ? String(body.new_client_target ?? '').trim() : (oldTarget === null ? '' : String(oldTarget));
  const target = rawTarget === '' ? null : (/^\d+$/.test(rawTarget) ? parseInt(rawTarget, 10) : NaN);
  if (Number.isNaN(target) || (target !== null && (target < 1 || target > 50))) return fail('New clients a year: 1 to 50, or empty to follow the brand / company number.');
  // D-450: Option 2 — his rates, checked as typed.
  const rateCard = require('../services/associateRateCard');
  let card = null;
  if (mode === 'rate_card') {
    card = { first: String(body.rc_first_pct ?? '').trim(), repeat: String(body.rc_repeat_pct ?? '').trim(), earning: String(body.rc_earning_months ?? '').trim(), months: String(body.rc_agreement_months ?? '').trim() };
    const err = await rateCard.validateCard(card.first, card.repeat, card.earning, card.months);
    if (err) return fail(err);
  }
  const describe = ruleDescriber(levelsById);
  const oldMode = String(a.commission_mode || 'ladder');
  let oldCard = null;
  if (oldMode === 'rate_card') {
    const p = await rateCard.currentPeriod(a);
    if (p) oldCard = { first: String(Number(p.first_pct)), repeat: String(Number(p.repeat_pct)), earning: String(Number(p.earning_months)), months: String(rateCard.monthsBetween(p.starts_on, p.ends_on)) };
  }
  const before = describe(oldMode, a.commission_level_id, oldMode === 'own_ladder' ? await pricingRepository.ownLadder(Number(a.id)) : [], oldCard);
  const after = describe(mode, levelId, steps, card);
  const targetText = (t) => (t === null ? 'follows the brand / company number' : String(t));
  // Owner 4 Dec 2026: a double confirmation — Save first shows now → after; nothing is saved until it is confirmed.
  if (String(body.confirmed || '') !== '1' || String(body.checked || '') !== '1') {
    const changes = [];
    if (before !== after) changes.push(['Commission rule', before, after]);
    if (target !== oldTarget) changes.push(['New clients a year to keep the top rate', targetText(oldTarget), targetText(target)]);
    if (!changes.length) {
      flash.set(req, 'success', 'Nothing changed.');
      res.redirect(`/associates/${Number(a.id)}#commission-rule`);
      return undefined;
    }
    const hidden = [];
    for (const [k, v] of Object.entries(body)) {
      if (['_csrf', 'confirmed', 'checked'].includes(k)) continue;
      if (v !== null && typeof v === 'object') {
        for (const [i, vv] of Object.entries(v)) hidden.push({ name: `${k}[${i}]`, value: String(vv ?? '') });
      } else hidden.push({ name: k, value: String(v ?? '') });
    }
    res.renderView('associates/commission_rule_confirm', { a, changes, hidden, reason, mode }, 'layout/base');
    return undefined;
  }
  if (target !== oldTarget) {
    await associateRepository.setFields(Number(a.id), { new_client_target: target });
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_NEW_CLIENT_TARGET_CHANGED', 'associates', Number(a.id), 'new_client_target',
      oldTarget === null ? 'company' : String(oldTarget), target === null ? 'company' : String(target), reason);
    a.new_client_target = target;
  }
  if (before === after) {
    flash.set(req, 'success', target !== oldTarget ? `New clients a year saved: ${targetText(target)}.` : 'Nothing changed.');
    res.redirect(`/associates/${Number(a.id)}#commission-rule`);
    return undefined;
  }
  const rateBefore = associateCommission.rateLabel((await associateCommission.levelForAssociate(a, null))[0]);
  if (oldMode !== mode || mode !== 'rate_card') await pricingRepository.setAssociateRule(Number(a.id), mode, levelId, steps, reason, req.user.id);
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_COMMISSION_RULE_CHANGED', 'associates', Number(a.id), 'commission_rule', before, after, reason);
  const fresh = (await associateRepository.find(Number(a.id))) || a;
  if (card) {
    // D-450: the rates apply to the current agreement, for clients registered from today (earlier clients keep theirs).
    const cur = await rateCard.currentPeriod(fresh);
    const same = cur && Math.abs(Number(cur.first_pct) - Number(card.first)) < 0.0001 && Math.abs(Number(cur.repeat_pct) - Number(card.repeat)) < 0.0001
      && Number(cur.earning_months) === Number(card.earning) && rateCard.monthsBetween(cur.starts_on, cur.ends_on) === Number(card.months);
    if (cur && !same) {
      const err = await rateCard.setNextPeriod(fresh, cur.starts_on, parseInt(card.months, 10), Number(card.first), Number(card.repeat), parseInt(card.earning, 10), reason, req.user.id);
      if (err) {
        flash.set(req, 'error', err);
        res.redirect(`/associates/${Number(a.id)}#commission-rule`);
        return undefined;
      }
    }
    await associateEventRepository.add(Number(a.id), 'rates_changed', `Your commission for clients you register from today: ${rateCard.pct(Number(card.first))} on the first order, ${rateCard.pct(Number(card.repeat))} on repeat orders, for ${parseInt(card.earning, 10)} months. Clients you registered before keep their rates.`,
      null, null, null, req.user.id, true);
  } else {
    const rateAfter = associateCommission.rateLabel((await associateCommission.levelForAssociate(fresh, null))[0]);
    if (rateAfter !== rateBefore) {
      // D-292: the associate sees only their current % — never the rule, levels or ladder.
      await associateEventRepository.add(Number(a.id), 'rates_changed', `Your commission for new orders is now ${rateAfter} of the FOB value of each order from the clients you introduced. Orders whose Proforma Invoice was already sent keep their %.`, null, null, null, req.user.id, true);
    }
  }
  flash.set(req, 'success', `Commission rule saved: ${after}. It applies to new orders only.`);
  res.redirect(`/associates/${Number(a.id)}#commission-rule`);
  return undefined;
}

/** D-291 / D-450: one line for a rule (Audit Log, the confirmation page and the flash). */
function ruleDescriber(levelsById) {
  const rateCard = require('../services/associateRateCard');
  return (m, lid, rows, card = null) => {
    if (m === 'fixed') {
      const l = levelsById[Number(lid)];
      return `Fixed %: ${l ? `${l.name} — ${pricingService.levelLabel(l)}` : '?'}`;
    }
    if (m === 'rate_card') {
      return `Option 2 — per-client rate card${card ? `: ${rateCard.pct(Number(card.first))} first order, ${rateCard.pct(Number(card.repeat))} repeat orders, ${parseInt(card.earning, 10)} months; ${parseInt(card.months, 10)}-month agreement` : ''}`;
    }
    if (m === 'own_ladder') {
      return `Own ladder: ${rows.map((s) => `${s.from ?? s.from_order}–${(s.to ?? s.to_order ?? null) === null ? 'onward' : (s.to ?? s.to_order)}: ${(levelsById[Number(s.level_id)] || {}).name || '?'}`).join('; ')}`;
    }
    return 'Standard ladder';
  };
}

async function rejectBank(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const bank = await associateBankRepository.find(parseInt(req.params.bankId, 10));
  const reason = String((req.body || {}).reason || '').trim();
  if (!bank || Number(bank.associate_id) !== Number(a.id)) {
    flash.set(req, 'error', 'Bank request not found.');
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Give the reason (10 to 300 characters) — the associate is shown it.');
  } else if (!(await associateBankRepository.reject(Number(bank.id), reason))) {
    flash.set(req, 'error', 'This request is no longer pending.');
  } else {
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_BANK_REJECTED', 'associate_bank_accounts', Number(bank.id), 'status', 'pending', 'rejected');
    // QA Round 8 (R8-N01): one full stop after the reason; the verified account named only when there is one.
    await associateService.notify(a, 'bank_rejected', `Your new bank details (${associateBankRepository.masked(bank)}) were not accepted: ${associateService.cleanReason(reason)}. ${await associateService.bankPaymentsSentence(Number(a.id))}`, null, null, null, req.user.id);
    flash.set(req, 'success', 'Bank request rejected; the associate was told.');
  }
  back(res, a.id, 'bank');
}

/** The full account number — Finance / MD only (manage_associate_bank), every view audit-logged. */
async function bankNumber(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const bank = await associateBankRepository.find(parseInt(req.params.bankId, 10));
  if (!bank || Number(bank.associate_id) !== Number(a.id)) {
    res.status(404).send('Bank account not found.');
    return;
  }
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_BANK_NUMBER_VIEWED', 'associate_bank_accounts', Number(bank.id));
  res.renderView('associates/bank_number', { a, b: bank, number: await associateBankRepository.fullNumber(Number(bank.id)) }, 'layout/base');
}

// ------------------------------------------------------------ documents, messages

async function uploadDocument(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const kind = String((req.body || {}).kind || '');
  const reference = String((req.body || {}).reference || '').trim();
  const KINDS = associateDocumentRepository.KINDS;
  if (!Object.prototype.hasOwnProperty.call(KINDS, kind)) {
    flash.set(req, 'error', 'Choose what the document is.');
    back(res, a.id, 'documents');
    return;
  }
  // Owner decision D-251 (A4): checked per kind; an Aadhaar card keeps only its last 4 digits.
  // D-290: an ID document carries its type and number; ID and address proofs get app-set file names.
  const [refValue, idType, refError] = associateKyc.checkUpload(kind, reference, (req.body || {}).id_doc_type);
  if (refError) {
    flash.set(req, 'error', refError);
    back(res, a.id, 'documents');
    return;
  }
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'document_file', 'associate_document', 'associates/documents', null, null, req.user.id,
      associateKyc.appFileName(kind, a.name, req.file ? req.file.originalname : ''), a.name, KINDS[kind]);
  } catch (e) {
    flash.setErrorFromException(req, e);
    back(res, a.id, 'documents');
    return;
  }
  await associateDocumentRepository.add(Number(a.id), kind, fileId, null, refValue, false, req.user.id, idType);
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', Number(a.id), 'kind', null, kind);
  if (['form_16a', 'form_15ca', 'form_15cb'].includes(kind)) {
    await associateService.notify(a, 'document_added', `${KINDS[kind]}${refValue ? ` (${refValue})` : ''} is in your portal.`, null, null, null, req.user.id);
  }
  flash.set(req, 'success', `${KINDS[kind]} saved.`);
  back(res, a.id, 'documents');
}

/** Owner decision D-252 (A3): accept or reject one KYC document (reason required to reject). */
async function reviewDocument(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = req.body || {};
  const error = await associateKyc.review(a, parseInt(req.params.docId, 10) || 0, String(body.decision || ''), String(body.reason || ''), req.user.id);
  flash.set(req, error ? 'error' : 'success', error || (body.decision === 'accept' ? 'Document accepted.' : 'Document rejected — the associate is asked to upload it again.'));
  back(res, a.id, 'documents');
}

/** Owner 4 Dec 2026: staff correct a document's number / reference and ID type (not bank or payment papers). */
async function correctDocumentReference(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = req.body || {};
  const error = await associateKyc.correctReference(a, parseInt(req.params.docId, 10) || 0, body.reference, body.id_doc_type, req.user.id);
  flash.set(req, error ? 'error' : 'success', error || 'Document number saved.');
  back(res, a.id, 'documents');
}

/** Owner decision D-417: record the live video KYC (date seen + what was seen). */
async function recordVideoKyc(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = req.body || {};
  const seenOn = String(body.seen_on || '');
  const note = String(body.note || '');
  const inputError = associateKyc.videoInputError(seenOn, note);
  if (inputError) {
    flash.set(req, 'error', inputError);
    back(res, a.id, 'documents');
    return;
  }
  // D-417 (owner 25 Nov 2026): an optional recording or screenshots of the call, kept with the KYC documents (staff only).
  let fileId = null;
  if (req.file) {
    try {
      fileId = await fileUploadService.handleUpload(req, 'video_file', 'associate_video_kyc', 'associates/documents', null, null, req.user.id,
        associateKyc.appFileName('video_kyc', a.name, req.file.originalname), a.name, associateDocumentRepository.KINDS.video_kyc);
    } catch (e) {
      flash.setErrorFromException(req, e);
      back(res, a.id, 'documents');
      return;
    }
  }
  const error = await associateKyc.recordVideo(a, seenOn, note, req.user.id);
  if (!error && fileId) {
    const docId = await associateDocumentRepository.add(Number(a.id), 'video_kyc', fileId, null, null, false, req.user.id);
    await require('../config/db').execute("UPDATE associate_documents SET status = 'accepted', reviewed_by = :u, reviewed_at = NOW() WHERE id = :id", { u: req.user.id, id: docId });
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', Number(a.id), 'kind', null, 'video_kyc');
  }
  flash.set(req, error ? 'error' : 'success', error || (fileId ? 'Live video KYC recorded, with the file.' : 'Live video KYC recorded.'));
  back(res, a.id, 'documents');
}

async function downloadDocument(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const doc = await associateDocumentRepository.find(parseInt(req.params.docId, 10));
  if (!doc || Number(doc.associate_id) !== Number(a.id)) {
    res.status(404).send('Document not found.');
    return;
  }
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_DOCUMENT_DOWNLOADED', 'associate_documents', Number(doc.id));
  sendFile(res, doc.server_path, doc.original_filename, doc.mime_type || 'application/octet-stream');
}

async function reply(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const body = String((req.body || {}).body || '').trim();
  if (body === '' || len(body) > 4000) {
    flash.set(req, 'error', 'Write the message (up to 4,000 characters).');
  } else {
    await associateEventRepository.addMessage(Number(a.id), false, req.user.id, body);
    await associateService.notify(a, 'message', `New message from ${req.user.name} (NexaCrest): ${[...body].slice(0, 300).join('')}`, null, null, null, req.user.id);
    flash.set(req, 'success', 'Message sent.');
  }
  back(res, a.id, 'messages');
}

// ------------------------------------------------------------ payouts: hold, release, claw-back (AS-3, AS-9)

async function associatePayout(req, res) {
  const p = await incentiveRepository.findPayout(parseInt(req.params.payoutId, 10));
  if (!p || p.payee_kind !== 'associate') {
    res.status(404).send('Payout not found.');
    return null;
  }
  return p;
}

async function holdPayout(req, res) {
  const p = await associatePayout(req, res);
  if (!p) return;
  const reason = String((req.body || {}).reason || '').trim();
  if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Give the reason for the hold (10 to 300 characters) — the associate is shown it.');
  } else if (!(await incentiveRepository.holdPayout(Number(p.id), reason))) {
    flash.set(req, 'error', 'Only a payout waiting to be paid can be put on hold.');
  } else {
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_PAYOUT_HELD', 'incentive_payouts', Number(p.id), 'status', 'due', 'held');
    const a = await associateRepository.find(Number(p.associate_id));
    await associateService.notify(a, 'payout_held', `A commission payment was put on hold: ${reason}`, null, Number(p.order_id), null, req.user.id);
    flash.set(req, 'success', 'Payout on hold.');
  }
  back(res, p.associate_id, 'commission');
}

async function releasePayout(req, res) {
  const p = await associatePayout(req, res);
  if (!p) return;
  if (!(await incentiveRepository.releasePayout(Number(p.id)))) {
    flash.set(req, 'error', 'This payout is not on hold.');
  } else {
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_PAYOUT_RELEASED', 'incentive_payouts', Number(p.id), 'status', 'held', 'due');
    const a = await associateRepository.find(Number(p.associate_id));
    await associateService.notify(a, 'payout_released', 'A commission payment on hold was released and will be paid.', null, Number(p.order_id), null, req.user.id);
    flash.set(req, 'success', 'Payout released — it is due again.');
  }
  back(res, p.associate_id, 'commission');
}

/**
 * Owner decision D-245 P3: a paid commission is taken back only for the associate's
 * fraud or breach of the agreement — never for a later buyer claim or refund — with
 * a written reason. The amount is deducted from the associate's next payout.
 */
async function clawback(req, res) {
  const p = await associatePayout(req, res);
  if (!p) return;
  const body = req.body || {};
  const amount = isNum(body.amount_inr) ? Number(body.amount_inr) : null;
  const reason = String(body.reason || '').trim();
  const kind = String(body.takeback_kind || '');
  if (!['fraud', 'breach'].includes(kind)) {
    flash.set(req, 'error', 'A paid commission is taken back only for the associate\'s fraud or breach of the agreement — choose which, and say what happened. A later buyer claim or refund does not take it back.');
    back(res, p.associate_id, 'commission');
    return;
  }
  const already = Number((await db.queryOne('SELECT COALESCE(-SUM(amount_inr), 0) AS s FROM incentive_payouts WHERE clawback_of_payout_id = :id', { id: p.id })).s);
  if (p.status !== 'paid' || Number(p.amount_inr) <= 0) {
    flash.set(req, 'error', 'Only a paid commission can be clawed back.');
  } else if (amount === null || amount <= 0 || amount > Number(p.paid_inr) - already + 0.005) {
    flash.set(req, 'error', `Enter the amount to claw back, above 0 and at most what is left of the paid commission (₹${require('../helpers/moneyFormat').regroup(fmt2(Number(p.paid_inr) - already))}).`);
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', `Say what the ${kind} was (10 to 300 characters) — the associate is shown it.`);
  } else {
    const month = await incentiveService.incentiveMonth(associateService.todayIst());
    const order = await orderRepository.find(Number(p.order_id));
    // QA Round 8, R8-N12: re-checked with the paid payout locked, so simultaneous claw-backs cannot exceed what was paid.
    const saved = await incentiveRepository.addClawbackWithinPaid(Number(p.id), amount, month, `Taken back for ${kind}: commission paid on order ${order ? order.order_reference : p.order_id} (payout no. ${p.id}, ref ${p.paid_reference || '—'}): ${reason}`);
    if (saved.id === null) {
      flash.set(req, 'error', `Enter the amount to claw back, above 0 and at most what is left of the paid commission (₹${require('../helpers/moneyFormat').regroup(fmt2(Math.max(0, saved.left)))}).`);
    } else {
      const id = saved.id;
      await db.execute('UPDATE incentive_payouts SET takeback_kind = :k WHERE id = :id', { k: kind, id });
      await auditLogRepository.log(req.user.id, 'ASSOCIATE_CLAWBACK', 'incentive_payouts', id, 'takeback_kind', null, String(amount), `${kind}: ${reason}`);
      const a = await associateRepository.find(Number(p.associate_id));
      await associateService.notify(a, 'clawback', `We are taking back INR ${fmt2(amount)} of the commission we paid you on order ${order ? order.order_reference : ''}, because of ${kind === 'fraud' ? 'fraud' : 'a breach of the agreement'}. We will take it off your ${incentiveService.monthLabel(month)} payment. Reason: ${reason}`, null, Number(p.order_id), null, req.user.id);
      flash.set(req, 'success', `Take-back recorded (${kind}); it is deducted from the associate's next payout.`);
    }
  }
  back(res, p.associate_id, 'commission');
}

// ------------------------------------------------------------ commission settings (D-245 P3)

/**
 * Owner decision D-245 P3: when an associate's commission is paid, the counting-order
 * threshold, buyer registration, GST — "Manage associate rules" (D-411: MD, ED, others given it); TDS and
 * the bank waiting days as before. Commission levels and the ladder: Admin → Pricing.
 */
async function ladder(req, res) {
  const associateCommission = require('../services/associateCommission');
  const commission = await associateCommission.settings();
  res.renderView('associates/ladder', {
    tdsValue: (await associateService.tdsPct()).toFixed(2),
    // D-293: two waits (first account / change of account) and one or two people check.
    waitFirst: await require('../services/bankDetailsCheck').waitDays(true),
    waitChange: await require('../services/bankDetailsCheck').waitDays(false),
    bankPeople: await require('../services/bankDetailsCheck').people(),
    upgradeAfter: await require('../services/associateAccess').upgradeAfter(),
    weekdays: associateCommission.WEEKDAYS,
    monthDays: Array.from({ length: 28 }, (_, i) => ({ value: i + 1, label: `${associateCommission.ordinal(i + 1)} of the month` })),
    commission,
    thresholdValue: commission.threshold_inr.toFixed(0),
    gstValue: commission.gst_pct.toFixed(2),
    // D-410: orders of one client within N days are one ladder step (7–45).
    groupDays: await require('../services/associateRules').companyGroupDays(),
    groupDaysMin: require('../services/associateRules').GROUP_DAYS_MIN,
    groupDaysMax: require('../services/associateRules').GROUP_DAYS_MAX,
    canPricing: can(req, 'manage_associate_rules'), // D-411
    canMd: can(req, 'manage_pricing'), // D-442 (a): the highest commission % allowed is the MD's
    newClientTarget: await require('../services/associateTopRate').companyTarget(), // D-442
    newClientReminder: await require('../services/associateTopRate').reminderMonths(),
    maxCommissionPct: (await require('../services/associateTopRate').maxPct()).toFixed(2),
    // D-450: Option 2 company defaults (internal, D-452).
    rc: { ...require('../services/associateRateCard').DEFAULTS, ...(await incentiveRepository.settings()) },
    rcModes: require('../services/associateRateCard').MODES,
    rcMax: Number((await require('../services/associateRateCard').maxPct())),
    rcMaxText: require('../services/associateRateCard').pct(await require('../services/associateRateCard').maxPct()),
    // D-421: the "How it works with these settings" table and the holidays its live preview needs.
    payExamples: await associateCommission.payExamples(commission),
    payHolidays: await (async () => {
      const { todayIst, ymd } = require('../helpers/dbDateTime');
      const first = `${todayIst().slice(0, 8)}01`;
      const d = new Date(`${first}T00:00:00Z`); d.setUTCMonth(d.getUTCMonth() + 4);
      return (await require('../repositories/companyHolidayRepository').datesBetween(first, d.toISOString().slice(0, 10))).map((h) => String(h instanceof Date ? ymd(h) : h).slice(0, 10));
    })(),
  }, 'layout/base');
}

// Whole-app redesign (5 Dec 2026): the tab whose Save button was pressed, so the save comes back to it. PHP: ladderTab().
function ladderTab(req) {
  const tab = String((req.body || {}).return_tab || '');
  return ['ladder-top-rate', 'payout-run', 'tax-zoho', 'portal-bank'].includes(tab) ? `#${tab}` : '';
}

async function saveLadder(req, res) {
  const associateCommission = require('../services/associateCommission');
  const body = req.body || {};
  // D-411: someone with "Manage associate rules" but not "Manage associates" changes only the rules; TDS and the
  // bank-details checks keep what is stored.
  if (!can(req, 'manage_associates')) {
    const bankDetailsCheck = require('../services/bankDetailsCheck');
    body.associate_tds_pct = String(await associateService.tdsPct());
    body.associate_bank_wait_first_days = String(await bankDetailsCheck.waitDays(true));
    body.associate_bank_wait_change_days = String(await bankDetailsCheck.waitDays(false));
    body.bank_details_check_people = await bankDetailsCheck.people();
  }
  const values = {};
  const int = (v) => (/^-?\d+$/.test(String(v ?? '').trim()) ? parseInt(v, 10) : null);
  const tds = isNum(body.associate_tds_pct) ? Number(body.associate_tds_pct) : null;
  // D-293: two waits (0–90) and one or two people; left as they are when not on the form.
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  const waitFirst = int(body.associate_bank_wait_first_days ?? await bankDetailsCheck.waitDays(true));
  const waitChange = int(body.associate_bank_wait_change_days ?? await bankDetailsCheck.waitDays(false));
  const people = String(body.bank_details_check_people ?? await bankDetailsCheck.people());
  if (tds === null || tds < 0 || tds > 30 || waitFirst === null || waitFirst < 0 || waitFirst > 90 || waitChange === null || waitChange < 0 || waitChange > 90) {
    flash.set(req, 'error', 'Enter TDS as 0–30 % and each bank waiting time as 0–90 days.');
    res.redirect('/associates/ladder' + ladderTab(req));
    return;
  }
  if (!['one', 'two'].includes(people)) {
    flash.set(req, 'error', 'Choose who checks new bank details: one person or two people.');
    res.redirect('/associates/ladder' + ladderTab(req));
    return;
  }
  values.associate_tds_pct = tds.toFixed(2);
  values.associate_bank_wait_first_days = String(waitFirst);
  values.associate_bank_wait_change_days = String(waitChange);
  values.bank_details_check_people = people;
  // The commission rules: the MD only (fields posted by others are ignored).
  if (can(req, 'manage_associate_rules')) {
    const days = int(body.associate_commission_due_days);
    const run = String(body.associate_payout_run || '');
    // D-292: monthly 1–28 or 'last'; weekly 1–7 (the weekday field, or the old single field).
    const rawDay = String((run === 'weekly' ? (body.associate_payout_weekday ?? body.associate_payout_day) : body.associate_payout_day) ?? '').trim();
    const day = run === 'monthly' && rawDay === 'last' ? 'last' : int(rawDay);
    const holidayRule = String(body.associate_payout_holiday_rule ?? (await associateCommission.settings()).holiday_rule);
    const upgradeAfter = int(body.associate_upgrade_after_orders ?? await require('../services/associateAccess').upgradeAfter());
    const threshold = isNum(body.associate_counting_threshold_inr) ? Number(body.associate_counting_threshold_inr) : null;
    const months = int(body.associate_protection_months);
    const gst = isNum(body.associate_gst_pct) ? Number(body.associate_gst_pct) : null;
    const portalMonths = int(body.associate_portal_commission_months);
    // D-264: left as they are when not on the form.
    const current = await associateCommission.settings();
    const abroadCharges = 'OUR'; // D-470: SHA removed
    const abroadMinRaw = body.associate_abroad_min_payout_usd ?? current.abroad_min_usd;
    const abroadMin = isNum(abroadMinRaw) ? Number(abroadMinRaw) : null;
    // D-421: the monthly run's cut-off day (1–28), before the payment day; left as it is when not on the form.
    const cutoff = run === 'monthly' ? int(body.associate_payout_cutoff_day ?? current.cutoff_day) : Number(current.cutoff_day);
    let error = null;
    if (days === null || days < 0 || days > 365) error = "Enter the waiting days after the client's last payment is cleared as 0 to 365.";
    else if (!['monthly', 'weekly'].includes(run)) error = 'Choose a monthly or a weekly payout run.';
    else if (day === null || (day !== 'last' && ((run === 'monthly' && (day < 1 || day > 28)) || (run === 'weekly' && (day < 1 || day > 7))))) error = 'Choose the payout day: the 1st to the 28th or the last day of the month for a monthly run, a weekday for a weekly run.';
    else if (!['before', 'after'].includes(holidayRule)) error = 'Choose what happens when the payment day is a Sunday or holiday: the working day before or after.';
    else if (run === 'monthly' && (cutoff === null || cutoff < 1 || cutoff > 28)) error = 'Choose the cut-off day: the 1st to the 28th of the month.';
    else if (run === 'monthly' && day !== 'last' && cutoff >= Number(day)) error = `The cut-off day must be before the payment day (the ${associateCommission.ordinal(Number(day))}).`;
    else if (upgradeAfter === null || upgradeAfter < 1 || upgradeAfter > 50) error = 'Enter after how many paid orders "Quoting" is suggested, 1 to 50.';
    else if (threshold === null || threshold < 0 || threshold > 1000000000) error = 'Enter the counting-order threshold in rupees (0 or more).';
    else if (months === null || months < 1 || months > 60) error = 'Enter the buyer registration period as 1 to 60 months.';
    else if (gst === null || gst < 0 || gst > 28) error = 'Enter the GST on commission as 0 to 28 %.';
    else if (!associateCommission.PORTAL_MONTH_CHOICES.includes(portalMonths)) error = 'Choose the commission period shown to associates: 3, 6, 9, 12, 15, 18 or 24 months.';
    else if (!['OUR', 'SHA'].includes(abroadCharges)) error = 'Choose who pays the bank charges of a transfer abroad (OUR or SHA).';
    else if (abroadMin === null || abroadMin < 0 || abroadMin > 100000) error = 'Enter the minimum payout abroad in US dollars (0 to 100,000).';
    if (error) {
      flash.set(req, 'error', error);
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    values.associate_commission_due_days = String(days);
    values.associate_payout_cutoff_day = String(Number(cutoff) || 0); // D-421
    values.associate_claim_hold = body.associate_claim_hold ? '1' : '0';
    values.associate_payout_run = run;
    values.associate_payout_day = String(day);
    values.associate_payout_holiday_rule = holidayRule;
    values.associate_upgrade_after_orders = String(upgradeAfter);
    // D-292: a change of the payment run (run, day, Sunday/holiday rule) needs a reason, kept in the Audit Log.
    const now = await incentiveRepository.settings();
    const runChanged = String(now.associate_payout_run ?? 'monthly') !== run || String(now.associate_payout_day ?? 'last') !== String(day)
      || String(now.associate_payout_holiday_rule ?? 'before') !== holidayRule
      || String(parseInt(now.associate_payout_cutoff_day ?? '0', 10) || 0) !== String(Number(cutoff) || 0) // D-421
      || String(parseInt(now.associate_commission_due_days ?? '30', 10)) !== String(days);
    const payoutReason = String(body.payout_reason || '').trim();
    if (runChanged && (len(payoutReason) < 10 || len(payoutReason) > 300)) {
      flash.set(req, 'error', 'Give the reason for changing the payment run (10 to 300 characters) — it is kept in the Audit Log.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    // D-410: the group days (7–45); a change of the minimum or the days needs a reason (Audit Log).
    const rules = require('../services/associateRules');
    const groupDays = int(body.associate_group_days ?? await rules.groupDays());
    if (groupDays === null || groupDays < rules.GROUP_DAYS_MIN || groupDays > rules.GROUP_DAYS_MAX) {
      flash.set(req, 'error', 'Enter the days for one ladder step as 7 to 45.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    const topRate = require('../services/associateTopRate');
    const ladderChanged = Math.abs(Number(now.associate_counting_threshold_inr ?? 1300000) - threshold) > 0.004
      || parseInt(now.associate_group_days ?? '15', 10) !== groupDays
      || (body.associate_new_client_target !== undefined && parseInt(body.associate_new_client_target, 10) !== await topRate.companyTarget())
      || (body.associate_max_commission_pct !== undefined && can(req, 'manage_pricing') && Math.abs(Number(body.associate_max_commission_pct) - await topRate.maxPct()) > 0.004);
    const ladderReason = String(body.ladder_reason || '').trim();
    if (ladderChanged && (len(ladderReason) < 10 || len(ladderReason) > 300)) {
      flash.set(req, 'error', 'Give the reason for changing the minimum order value, the days, the new clients a year or the highest % (10 to 300 characters) — it is kept in the Audit Log.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    values.associate_group_days = String(groupDays);
    values.associate_counting_threshold_inr = threshold.toFixed(2);
    // D-442: new clients a year to keep the top rate, and the reminder before the year ends (left as they are when not on the form).
    const target = int(body.associate_new_client_target ?? await topRate.companyTarget());
    const remind = int(body.associate_new_client_reminder_months ?? await topRate.reminderMonths());
    if (target === null || target < 1 || target > 50 || remind === null || remind < 0 || remind > 11) {
      flash.set(req, 'error', 'New clients a year to keep the top rate: 1 to 50; the reminder: 0 to 11 months before the year ends.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    values.associate_new_client_target = String(target);
    values.associate_new_client_reminder_months = String(remind);
    // D-442 (a): the highest commission % allowed — the MD only ("Manage pricing"); posted by others it is ignored.
    if (can(req, 'manage_pricing') && body.associate_max_commission_pct !== undefined) {
      const capRaw = String(body.associate_max_commission_pct).trim();
      const cap = /^\d+(\.\d+)?$/.test(capRaw) ? Number(capRaw) : NaN;
      if (Number.isNaN(cap) || cap <= 0 || cap > 50) {
        flash.set(req, 'error', 'Enter the highest commission % allowed as more than 0 and up to 50.');
        res.redirect('/associates/ladder' + ladderTab(req));
        return;
      }
      values.associate_max_commission_pct = cap.toFixed(2);
    }
    values.associate_protection_months = String(months);
    values.associate_gst_pct = gst.toFixed(2);
    values.associate_portal_commission_months = String(portalMonths);
    values.associate_abroad_charges = abroadCharges;
    values.associate_abroad_min_payout_usd = abroadMin.toFixed(2);
    // D-256: the Zoho Books GST tax booked on an associate's commission bill when GST is paid on top.
    const gstTax = String(body.zoho_gst_commission_tax_id ?? '').trim();
    if (gstTax !== '' && !/^[0-9A-Za-z_-]{1,40}$/.test(gstTax)) {
      flash.set(req, 'error', 'Zoho GST tax for commission: enter the tax id from Zoho Books (letters, digits, - and _ only), or leave it empty.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    values.zoho_gst_commission_tax_id = gstTax;
    // D-264: the Zoho Books account of the associate payout costs (the exchange difference and transfer charges).
    const costsAccount = String(body.zoho_payout_costs_account_id ?? '').trim();
    if (costsAccount !== '' && !/^[0-9A-Za-z_-]{1,40}$/.test(costsAccount)) {
      flash.set(req, 'error', 'Zoho account for associate payout costs: enter the account id from Zoho Books (letters, digits, - and _ only), or leave it empty.');
      res.redirect('/associates/ladder' + ladderTab(req));
      return;
    }
    values.zoho_payout_costs_account_id = costsAccount;
  }
  const before = await incentiveRepository.settings();
  for (const [k, v] of Object.entries(values)) {
    if (String(before[k] ?? '') !== v) {
      await incentiveRepository.setSetting(k, v, req.user.id);
      await auditLogRepository.log(req.user.id, 'ASSOCIATE_SETTING_CHANGED', 'incentive_settings', null, k, before[k] ?? null, v,
        ['associate_payout_run', 'associate_payout_day', 'associate_payout_holiday_rule'].includes(k) ? (String(body.payout_reason || '').trim() || null)
          : (['associate_counting_threshold_inr', 'associate_group_days', 'associate_new_client_target', 'associate_max_commission_pct'].includes(k) ? (String(body.ladder_reason || '').trim() || null) : null));
    }
  }
  flash.set(req, 'success', 'Saved. The commission rules apply to orders whose buyer pays in full from now on; payouts already worked out keep their dates.');
  res.redirect('/associates/ladder' + ladderTab(req));
}

// ------------------------------------------------------------ report (phase D)

/** Performance per associate, ageing of commission waiting, and the TDS register; CSV of each. */
async function report(req, res) {
  let year = String(req.query.fy || '');
  if (!/^\d{4}$/.test(year)) {
    const today = associateService.todayIst();
    const y = parseInt(today.slice(0, 4), 10);
    year = String(parseInt(today.slice(5, 7), 10) >= 4 ? y : y - 1);
  }
  const from = `${year}-04-01`;
  const to = `${parseInt(year, 10) + 1}-03-31`;
  // D-431: the Brand filter ('' = all, 'none' = NexaCrest / no brand, or a brand id).
  const brands = await require('../repositories/associateBrandRepository').all();
  const brand = brandFilter(req, brands);
  const brandSql = (brand === '' ? '' : (brand === 'none' ? ' AND a.brand_id IS NULL' : ` AND a.brand_id = ${parseInt(brand, 10) || 0}`))
    + require('../services/associateBrands').scopeSql('a.brand_id'); // D-432: a brand manager sees only their brand
  const perf = [];
  for (const a of await associateRepository.all()) {
    if (!brandMatches(a.brand_id, brand)) continue;
    const orders = await associatePortalRepository.orders(Number(a.id));
    const inYear = orders.filter((o) => String(o.created_at).slice(0, 10) >= from && String(o.created_at).slice(0, 10) <= to);
    const m = await db.queryOne(
      `SELECT COALESCE(SUM(CASE WHEN status='paid' THEN paid_inr END),0) AS paid, COALESCE(SUM(CASE WHEN status='paid' THEN tds_inr END),0) AS tds,
              COALESCE(SUM(CASE WHEN status IN ('due','held') THEN amount_inr END),0) AS waiting
         FROM incentive_payouts WHERE payee_kind='associate' AND associate_id=:a AND (status <> 'paid' OR paid_on BETWEEN :f AND :t)`,
      { a: a.id, f: from, t: to }
    );
    perf.push({
      id: Number(a.id), name: a.name, status: a.status, clients: Number(a.client_count), orders: inYear.length,
      fob: round2(inYear.reduce((s, o) => s + Number(o.fob_value), 0)),
      paid: Number(m.paid), tds: Number(m.tds), waiting: Number(m.waiting),
    });
  }
  const ageing = await db.query(
    `SELECT p.id, p.incentive_month, p.amount_inr, p.status, p.hold_reason, a.name, a.id AS associate_id, o.order_reference,
            DATEDIFF(CURDATE(), STR_TO_DATE(CONCAT(p.incentive_month, '-01'), '%Y-%m-%d')) AS age_days
       FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id JOIN orders o ON o.id = p.order_id
      WHERE p.payee_kind = 'associate' AND p.status IN ('due','held')${brandSql} ORDER BY p.incentive_month, a.name`
  );
  const tdsRows = await db.query(
    `SELECT p.id, p.paid_on, p.paid_inr, p.tds_inr, p.paid_reference, a.name, a.pan, a.based_in, a.country, o.order_reference
       FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id JOIN orders o ON o.id = p.order_id
      WHERE p.payee_kind = 'associate' AND p.status = 'paid' AND p.amount_inr > 0 AND p.paid_on BETWEEN :f AND :t${brandSql} ORDER BY p.paid_on, a.name`,
    { f: from, t: to }
  );
  const format = String(req.query.format || '');
  if (format === 'performance') {
    csv.stream(res, `associate-performance-FY${year}.csv`, ['Associate', 'Status', 'Clients', 'Orders in year', 'FOB value of orders', 'Commission paid INR', 'TDS INR', 'Waiting INR'],
      perf.map((r) => [r.name, r.status, r.clients, r.orders, r.fob, r.paid, r.tds, r.waiting]));
    return;
  }
  if (format === 'ageing') {
    csv.stream(res, 'associate-commission-ageing.csv', ['Associate', 'Order', 'Incentive month', 'Amount INR', 'Status', 'Days since month start', 'Hold reason'],
      ageing.map((r) => [r.name, r.order_reference, r.incentive_month, r.amount_inr, r.status, r.age_days, r.hold_reason]));
    return;
  }
  if (format === 'tds') {
    csv.stream(res, `associate-tds-register-FY${year}.csv`, ['Paid on', 'Associate', 'PAN', 'Based in', 'Order', 'Paid INR', 'TDS INR', 'Bank reference'],
      tdsRows.map((r) => [r.paid_on, r.name, r.pan, r.based_in === 'india' ? 'India' : `Abroad ${r.country || ''}`, r.order_reference, r.paid_inr, r.tds_inr, r.paid_reference]));
    return;
  }
  res.renderView('associates/report', { year, yearEndShort: String(parseInt(year, 10) + 1).slice(2), perf, ageing, tds: tdsRows, tdsTotal: tdsRows.reduce((s, r) => s + Number(r.tds_inr || 0), 0), brands, brand, statuses: associateRepository.STATUSES }, 'layout/base');
}

/**
 * D-450 (3 Dec 2026): Option 2 company defaults — the option new associates get and the default rate card. The highest %
 * is the MD's (manage_pricing) and, like the minimum order, internal only (D-452). Twin of PHP saveRateCardSettings.
 */
async function saveRateCardSettings(req, res) {
  const rateCard = require('../services/associateRateCard');
  const body = req.body || {};
  const back = (type, msg) => {
    flash.set(req, type, msg);
    res.redirect('/associates/ladder#rate-card');
  };
  const s = { ...rateCard.DEFAULTS, ...(await incentiveRepository.settings()) };
  const mode = String(body.associate_default_mode || '');
  if (!rateCard.MODES[mode]) return back('error', 'Choose the commission option for new associates.');
  let max = String(body.rc_max_pct ?? s.rc_max_pct);
  if (!can(req, 'manage_pricing')) max = String(s.rc_max_pct); // only the MD changes the highest %
  const dec = /^\d+(\.\d{1,2})?$/;
  if (!dec.test(max.trim()) || Number(max) <= 0 || Number(max) > 50) return back('error', 'Highest commission % allowed: enter more than 0 and up to 50, with at most 2 decimals.');
  const first = String(body.rc_first_pct ?? '').trim();
  const repeat = String(body.rc_repeat_pct ?? '').trim();
  const earning = String(body.rc_earning_months ?? '').trim();
  const agreement = String(body.rc_agreement_months ?? '').trim();
  for (const [v, label] of [[first, "Commission on a client's first order"], [repeat, "Commission on a client's repeat orders"]]) {
    if (!dec.test(v) || Number(v) > Number(max) + 1e-9) return back('error', `${label}: enter 0 to ${rateCard.pct(Number(max))} with at most 2 decimals.`);
  }
  if (!/^\d+$/.test(earning) || Number(earning) < 1 || Number(earning) > 120) return back('error', 'How long a client earns commission: enter 1 to 120 months.');
  if (!/^\d+$/.test(agreement) || Number(agreement) < 1 || Number(agreement) > 60) return back('error', 'Length of one agreement: enter 1 to 60 months.');
  let minRaw = String(body.rc_min_order_inr ?? '0').replace(/,/g, '').trim();
  if (minRaw === '') minRaw = '0';
  if (!/^\d+$/.test(minRaw) || Number(minRaw) > 100000000) return back('error', 'Option 2 minimum order value: enter whole rupees, 0 for none.');
  const fresh = {
    associate_default_mode: mode, rc_first_pct: Number(first).toFixed(2), rc_repeat_pct: Number(repeat).toFixed(2),
    rc_earning_months: String(parseInt(earning, 10)), rc_agreement_months: String(parseInt(agreement, 10)), rc_max_pct: Number(max).toFixed(2),
    rc_min_order_inr: String(parseInt(minRaw, 10)),
  };
  const changed = Object.entries(fresh).filter(([k, v]) => String(s[k] ?? '') !== v);
  if (!changed.length) return back('success', 'Nothing changed.');
  const reason = String(body.reason || '').trim();
  if (len(reason) < 10 || len(reason) > 300) return back('error', 'Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
  for (const [k, v] of changed) {
    await incentiveRepository.setSetting(k, v, req.user.id);
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_SETTING_CHANGED', 'incentive_settings', null, k, String(s[k] ?? ''), v, reason);
  }
  return back('success', 'Saved. New associates and agreements use these defaults; clients already registered keep their rates.');
}

/** D-450 / D-454: the associate's next agreement (renewal) with its rate card — or a change of the current one. */
async function saveNextAgreement(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const rateCard = require('../services/associateRateCard');
  if (!rateCard.isRateCard(a)) {
    flash.set(req, 'error', 'This associate is not on Option 2 (per-client rate card).');
    res.redirect(`/associates/${Number(a.id)}#commission-rule`);
    return;
  }
  const body = req.body || {};
  const f = String(body.first_pct ?? '').trim();
  const r = String(body.repeat_pct ?? '').trim();
  const m = String(body.months ?? '').trim();
  const e = String(body.earning_months ?? '').trim();
  // The typed values are checked as typed (never "abc" → 0, never rounded) before anything is saved.
  const err = (await rateCard.validateCard(f, r, e, m))
    ?? (await rateCard.setNextPeriod(a, String(body.starts_on ?? '').trim(), parseInt(m, 10), Number(f), Number(r), parseInt(e, 10), String(body.reason ?? ''), req.user.id));
  flash.set(req, err === null || err === undefined ? 'success' : 'error', err ?? 'Next agreement saved. Clients registered from its start date get these rates; earlier clients keep theirs.');
  res.redirect(`/associates/${Number(a.id)}#agreements`);
}

/** D-450: change a client's rates or remove the client from the associate (reason; Audit Log; the associate is told). */
async function saveClientRates(req, res) {
  const a = await found(req, res);
  if (!a) return;
  const client = await clientRepository.find(parseInt(req.params.clientId, 10) || 0);
  if (!client || Number(client.associate_id || 0) !== Number(a.id)) {
    res.status(404).send('Not found.');
    return;
  }
  const body = req.body || {};
  const action = String(body.action || '') === 'remove' ? 'remove' : 'change';
  const err = await require('../services/associateRateCard').changeClient(Number(client.id), action, String(body.first_pct ?? '').trim(), String(body.repeat_pct ?? '').trim(),
    String(body.earns_until ?? '').trim(), String(body.reason ?? ''), req.user.id);
  flash.set(req, err === null || err === undefined ? 'success' : 'error', err ?? (action === 'remove' ? 'Client removed from the associate. The associate has been told.' : "Client's rates changed. The associate has been told."));
  res.redirect(`/associates/${Number(a.id)}#client-rates`);
}

module.exports = {
  changeLinkExpiry, endLink, correctDocumentReference,
  saveRateCardSettings, saveNextAgreement, saveClientRates, // D-450 / D-454
  generateAgreement, isMdOrEd, // D-445 / D-451
  makeAgreementAvailable, downloadAgreementDocument, uploadAgreementSignedByBoth, // D-475
  replaceAgreementSignedByBoth, downloadAgreementFinal, // D-476
  abroadCurrencyCodes,
  reviewDocument,
  recordVideoKyc,
  can, validateBank, sendFile, index, create, edit, save, show, changeStatus, invitePortal, disablePortal, viewAs, downloadAgreement,
  linkClient, unlinkClient, addBank, firstCheck, verifyBank, rejectBank, remindBank, commissionRule, saveCommissionRule, savePriceRule, sendAdvice, paymentAdvice, revisePaymentAdvice, bankNumber, uploadDocument, downloadDocument, reply,
  holdPayout, releasePayout, clawback, ladder, saveLadder, report, changeBrand, brandFilter, brandMatches,
};
