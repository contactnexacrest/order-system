'use strict';

const db = require('../config/db');
const dates = require('../helpers/dates');
const flash = require('../helpers/flash');
const associateBankRepository = require('../repositories/associateBankRepository');
const associateDocumentRepository = require('../repositories/associateDocumentRepository');
const associateEventRepository = require('../repositories/associateEventRepository');
const associateInvitationRepository = require('../repositories/associateInvitationRepository');
const associatePortalRepository = require('../repositories/associatePortalRepository');
const associateRepository = require('../repositories/associateRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const fileStoreRepository = require('../repositories/fileStoreRepository');
const incentiveRepository = require('../repositories/incentiveRepository');
const notificationRepository = require('../repositories/notificationRepository');
const permissionRepository = require('../repositories/permissionRepository');
const userRepository = require('../repositories/userRepository');
const csv = require('../helpers/csv');
const portalView = require('../services/associatePortalView'); // D-467
const associateKyc = require('../services/associateKyc');
const associatePortalService = require('../services/associatePortalService');
const twoFactorService = require('../services/twoFactorService');
const associateService = require('../services/associateService');
const fileUploadService = require('../services/fileUploadService');
const incentiveService = require('../services/incentiveService');
const { validateBank, sendFile } = require('./associateAdminController');
const associateAccess = require('../services/associateAccess');

/**
 * Port of AssociatePortalController.php. Owner decision 1 Nov 2026 ("AS all
 * as recommended"): the associate's own portal. Every page shows only the
 * signed-in associate's own clients, orders, commission and profile — the
 * queries are scoped to their id on the server, never by anything the
 * browser sends.
 */

const LAYOUT = 'layout/associate';
const len = (v) => [...String(v ?? '')].length;

async function me(req) {
  return (await associatePortalService.current(req)) || {};
}

async function layoutData(req, a) {
  const brands = require('../services/associateBrands');
  // D-431: the associate's brand (name only); before login the brand of the login address used or remembered. None = NexaCrest, as before.
  const brand = a && a.id ? await brands.forAssociate(a) : await brands.loginBrand(req);
  return {
    portalBrand: brand,
    portalBrandLegal: brands.legalLine(brand),
    buyerTip: brands.BUYER_TIP,
    me: a && a.id ? a : null,
    unread: a && a.id ? await associateEventRepository.unreadNotices(Number(a.id)) : 0,
    viewAs: associatePortalService.viewAsStaffId(req) !== null,
    access: a && a.id ? await associateAccess.features(a) : null, // D-261: what the access level shows
    // D-293: new bank details waiting for the associate's confirmation — a bar on every page.
    bankWaiting: a && a.id ? await require('../services/associateBankConfirmation').open(Number(a.id)) : null,
  };
}

/**
 * D-292 (owner 11 Nov 2026): the associate's current % only — "5%" + "of the FOB value of each order from the
 * clients you introduced" — and only with "Show commission %" (D-261). Null otherwise.
 */
async function commissionHeadline(a) {
  if (Number(a.no_commission || 0) === 1 || !(await associateAccess.allows(a, 'commission_pct'))) return null;
  const associateCommission = require('../services/associateCommission');
  const [level] = await associateCommission.levelForAssociate(a, null);
  if (!level) return null;
  return { rate: associateCommission.rateLabel(level),
    text: (level.kind || 'pct') === 'pct' ? 'of the FOB value of each order from the clients you introduced' : 'on each order from the clients you introduced' };
}

/** D-292: the data of the "My commission" box (headline + How it works). */
async function myCommissionData(a) {
  const associateCommission = require('../services/associateCommission');
  const set = await associateCommission.settings();
  // D-264: India is always paid in rupees, abroad in the payout currency — the same rule as the "How we set your commission" box.
  const payCur = require('../services/associatePayoutService').payCurrency(a);
  return {
    headline: await commissionHeadline(a),
    commissionSettings: set,
    commissionExampleHtml: await (async () => { const ex = await require('../services/associateCommissionExample').build(a, set); return { lines: ex.lines.map(require('../services/associateCommissionExample').html), note: ex.note }; })(), // D-482
    payDayText: associateCommission.payDayText(set),
    whenPaidText: associateCommission.whenPaidText(set),
    currencyName: { INR: 'Indian rupees', USD: 'US dollars', EUR: 'euros', GBP: 'pounds sterling' }[payCur] || payCur,
  };
}

/** D-261: orders with what the associate's access level does not show taken out on the server (FOB value, commission %). */
async function visibleOrders(a, orders) {
  const access = await associateAccess.features(a);
  const payoutService = require('../services/associatePayoutService');
  const india = true; // D-469 (owner 4 Dec 2026): every associate is paid in rupees (was payoutService.isIndia(a))
  return orders.map((o) => {
    const v = associateAccess.filterOrder(access, o);
    // D-264: an associate in India sees the fixed rupee amount once it is fixed; abroad, never rupees.
    const cm = v.commission;
    if (india && cm && cm.fixed_inr && cm.fixed_rate && cm.state !== 'paid') {
      cm.fixed_line = payoutService.fixedRupeeLine(cm.fixed_inr, cm.fixed_rate, cm.currency, cm.fixed_on);
    }
    if (cm && cm.detail && cm.detail.fixed && india && cm.detail.state !== 'unpaid') {
      cm.detail.fixed_line = payoutService.fixedRupeeLine(cm.detail.amount_inr, cm.detail.fixed_rate, cm.detail.currency, cm.detail.fixed_at);
    }
    return v;
  });
}

/** D-264: the portal totals as text in the order currency ("USD 1,250.00"). */
function totalsText(totals) {
  const { fcText, inrFcParts } = associatePortalRepository;
  // D-484: on screen ₹ first, the order currency in brackets (totalsText.inr); the printable statement keeps the order currency.
  const inr = {};
  for (const k of ['earned', 'waiting', 'paid', 'held']) inr[k] = inrFcParts(totals[k], totals.fc[k]);
  return { earned: fcText(totals.fc.earned), waiting: fcText(totals.fc.waiting), paid: fcText(totals.fc.paid), held: fcText(totals.fc.held), inr };
}

async function render(req, res, view, data = {}) {
  const a = await me(req);
  // D-410: the minimum order value (orders intro) and the status badge helper, on every portal page.
  res.renderView(`associate_portal/${view}`, { ...(await layoutData(req, a)), minOrderInr: await require('../services/associateRules').minOrderInr(a ? Number(a.id) : null),
    badgeOf: associatePortalRepository.badge, ...data }, LAYOUT);
}

/** Q-R8-2: refuses a change by a suspended associate; true when refused (the redirect is sent). */
function refuseWhenSuspended(req, res, a, back) {
  if (!associatePortalService.isSuspended(a)) {
    return false;
  }
  flash.set(req, 'error', associatePortalService.SUSPENDED_REFUSED);
  res.redirect(back);
  return true;
}

/** A missing record (or another associate's) inside the portal layout: 404, same wording, a way back home. */
async function notFoundPage(req, res, message) {
  res.status(404);
  await render(req, res, 'not_found', { message });
}

// ---------------------------------------------------------------- login

async function showLogin(req, res) {
  res.renderView('associate_portal/login', await layoutData(req, null), LAYOUT);
}

async function login(req, res) {
  const r = await associatePortalService.attemptLogin(req, String((req.body || {}).email || '').trim(), String((req.body || {}).password || ''));
  if (r.status === 'signed_in') { // D-463: a remembered device — no code
    const brand = await require('../services/associateBrands').forAssociate(await me(req));
    if (brand) require('../services/associateBrands').rememberLoginBrand(req, res, brand);
    res.redirect('/associate');
    return;
  }
  if (r.status !== 'code_sent') {
    flash.set(req, 'error', { locked: 'Too many wrong attempts — try again in 15 minutes.', too_many_codes: twoFactorService.TOO_MANY_CODES_MESSAGE /* HNT-L04 */, disabled: 'Your portal access is not active. Please contact your NexaCrest relationship manager.' }[r.status] || 'E-mail or password is not correct.');
    res.redirect('/associate/login');
    return;
  }
  if (associatePortalService.showCodeOnScreen()) {
    flash.set(req, 'info', `Development only — your login code is ${r.code}.`);
  }
  res.redirect('/associate/login/code');
}

async function showCode(req, res) {
  if (associatePortalService.pendingId(req) === null) {
    res.redirect('/associate/login');
    return;
  }
  res.renderView('associate_portal/code', await layoutData(req, null), LAYOUT);
}

async function verifyCode(req, res) {
  if (!(await associatePortalService.verifyCode(req, String((req.body || {}).code || ''), res))) {
    flash.set(req, 'error', 'That code is not correct or has expired. Log in again to get a new code.');
    res.redirect('/associate/login/code');
    return;
  }
  const brands = require('../services/associateBrands');
  const brand = await brands.forAssociate(await me(req)); // D-431: the login page shows this brand next time in this browser
  if (brand) brands.rememberLoginBrand(req, res, brand);
  res.redirect('/associate');
}

/** D-431: a brand's own login address (/associate/login/:code): the login page with the brand's name, remembered in this browser. */
async function showBrandLogin(req, res) {
  const brand = await require('../repositories/associateBrandRepository').findByCode(String(req.params.code || ''));
  if (brand) require('../services/associateBrands').rememberLoginBrand(req, res, brand);
  res.redirect('/associate/login');
}

async function logout(req, res) {
  // QA ACC-15: signing out changes the session, so only the posted form (with
  // its CSRF token) does it; a plain link or <img src> to the address does nothing.
  if (req.method !== 'POST') {
    res.redirect(associatePortalService.currentId(req) !== null ? '/associate' : '/associate/login');
    return;
  }
  if (associatePortalService.viewAsStaffId(req) !== null) {
    const id = await associatePortalService.endViewAs(req);
    res.redirect(`/associates/${Number(id)}`);
    return;
  }
  await associatePortalService.logout(req);
  res.redirect('/associate/login');
}

/** D-282: "Forgot password?" for associates. */
async function showForgotPassword(req, res) {
  res.renderView('associate_portal/forgot_password', { ...(await layoutData(req, null)) }, LAYOUT);
}

async function forgotPassword(req, res) {
  const email = String((req.body || {}).email || '').trim().toLowerCase();
  if (email === '' || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
    flash.set(req, 'error', email === '' ? 'Enter your e-mail address.' : 'Enter a valid e-mail address.');
    res.redirect('/associate/forgot-password');
    return;
  }
  const link = await associatePortalService.sendResetLink(req, email);
  flash.set(req, 'success', `If ${email} belongs to an associate account, we have sent a link to set a new password. The link is valid for 72 hours and works once.`);
  if (link && associatePortalService.showCodeOnScreen()) {
    flash.set(req, 'info', `Development only — link: ${link}`);
  }
  res.redirect('/associate/login');
}

async function showSetPassword(req, res) {
  const a = await associatePortalService.associateForSetPassword(String(req.params.token));
  res.renderView('associate_portal/set_password', { ...(await layoutData(req, null)), valid: !!a, token: String(req.params.token), email: a ? a.email : '' }, LAYOUT);
}

async function setPassword(req, res) {
  const token = String(req.params.token);
  const p = String((req.body || {}).new_password || '');
  const c = String((req.body || {}).confirm_password || '');
  let error = null;
  if (len(p) < 10 || !/[A-Za-z]/.test(p) || !/\d/.test(p)) error = 'Use at least 10 characters, with letters and digits.';
  else if (p !== c) error = 'The two passwords do not match.';
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/associate/set-password/${token}`);
    return;
  }
  if (!(await associatePortalService.setPassword(token, p))) {
    flash.set(req, 'error', 'This link has expired or was already used. Use "Forgot password?" on the login page to get a new one.');
    res.redirect(`/associate/set-password/${token}`);
    return;
  }
  flash.set(req, 'success', 'Password set. Log in with your e-mail and the new password.');
  res.redirect('/associate/login');
}

// ---------------------------------------------------------------- pages

async function home(req, res) {
  const a = await me(req);
  // D-504 (owner 5 Dec 2026): until he has sent his details, ID proof and address proof, his first stop is the
  // registration page ("Look around first" lets him skip it for this session).
  if (a && a.status === 'invited' && !(req.session && req.session.associate_registration_later) && (await associateKyc.needsRegistration(a))) {
    res.redirect('/associate/registration');
    return;
  }
  const id = Number(a.id);
  const invitations = await associateInvitationRepository.forAssociate(id);
  await render(req, res, 'home', {
    statuses: associateRepository.STATUSES,
    ...(await (async () => { const totals = await associatePortalRepository.totals(id); return { totals, totalsText: totalsText(totals) }; })()),
    clients: await associatePortalRepository.clients(id),
    orders: (await visibleOrders(await me(req), (await associatePortalRepository.orders(id)).slice(0, 5)))
      .map((o) => ({ ...o, stage_bar: portalView.stageBar(o.current_stage_number, String(o.status || '')) })), // D-467
    events: await associateEventRepository.forAssociate(id, null, 150), // D-467: notices are filtered and limited below
    ...(await (async () => { // D-467: Home — status chip, To do, notices without the staff-only lines
      const all = await associateEventRepository.forAssociate(id, null, 150);
      const showAll = String(req.query.notices || '') === 'all';
      const acc = await associateAccess.features(a);
      return {
        chip: portalView.statusChip(a.status),
        todo: await portalView.todo(a, acc, invitations),
        notices: portalView.notices(all, showAll ? 100 : 5),
        moreNotices: !showAll && portalView.notices(all, 6).length > 5,
      };
    })()),
    invitations,
    openInvitations: invitations.filter((i) => ['created', 'opened', 'registered'].includes(i.status)).length,
    topRate: await require('../services/associateTopRate').viewModel(a), // D-442
    // D-450 (mockup 4): Option 2 — his rates for new clients now (shown with the commission access, in the view).
    rcPeriod: await (async () => {
      const rc = require('../services/associateRateCard');
      if (!rc.isRateCard(a)) return null;
      const p = await rc.currentPeriod(a);
      return p ? { ...p, firstText: rc.pct(p.first_pct), repeatText: rc.pct(p.repeat_pct) } : null;
    })(),
    // D-252 / D-253: after the first login the associate completes the profile and the KYC documents.
    kycMissing: await associateKyc.missing(a),
    addressGrace: await associateKyc.addressGraceNote(a), // D-290
    videoGrace: associateKyc.videoGraceNote(a), // D-417
  });
  await associateEventRepository.markNoticesRead(id);
}

async function clients(req, res) {
  const a = await me(req);
  const id = Number(a.id);
  const invitations = await associateInvitationRepository.forAssociate(id);
  for (const i of invitations) {
    i.usable = associateInvitationRepository.isUsable(i);
    i.help = await require('../services/associateClientHelp').state(i); // D-463
    i.url = i.token ? `${associateService.appUrl().replace(/\/+$/, '')}/invite/${i.token}` : null; // D-486
  }
  const waiting = invitations.filter((i) => i.help.actions.includes('resend')); // D-467: "Waiting for the buyer"
  const newLink = req.session._associate_new_link || null;
  const newLinks = req.session._associate_new_links || []; // D-480
  const inviteRows = req.session._associate_invite_rows || []; // D-480: rows sent back with an error
  delete req.session._associate_new_link;
  delete req.session._associate_new_links;
  delete req.session._associate_invite_rows;
  const rc = require('../services/associateRateCard');
  const isRc = rc.isRateCard(a);
  const list = await associatePortalRepository.clients(id);
  for (const c of list) {
    // D-450: Option 2 — he earns until the date set by his first order; his rates per client.
    const r = isRc ? await rc.clientRates(Number(c.id), a) : null;
    c.rc = r ? { removed: String(r.status) === 'removed', hasFirst: !!(await rc.firstOrder(r)), earning_months: Number(r.earning_months), earns_until: r.earns_until,
      firstText: rc.pct(r.first_pct), repeatText: rc.pct(r.repeat_pct) } : null;
  }
  const in30 = new Date(Date.now() + (5.5 * 3600 + 30 * 86400) * 1000).toISOString().slice(0, 10);
  await render(req, res, 'clients', {
    isRateCard: isRc,
    clients: list,
    waiting, // D-467
    endsSoon: list.filter((c) => !c.first_order_on && c.associate_locked_until && String(c.associate_locked_until).slice(0, 10) <= in30).length,
    invitations,
    invitationStatuses: associateInvitationRepository.STATUSES,
    askReasons: require('../services/associateClientHelp').ASK_REASONS, // D-463
    newLink,
    newLinks,
    newLinksAll: newLinks.map((l) => `${l.company} — ${l.url}`).join('\n'),
    inviteRows,
    maxLinks: MAX_LINKS_AT_ONCE,
    inviteExamples: INVITE_EXAMPLES,
    inviteExamplesJson: JSON.stringify(INVITE_EXAMPLES),
    protectionMonths: await associateService.protectionMonths(),
  });
}

/** D-480 (owner 4 Dec 2026): at most this many buyers at once on "Invite a client". */
const MAX_LINKS_AT_ONCE = 10;
/** D-480: a different example on each row (made-up companies). */
const INVITE_EXAMPLES = [
  ['Rotterdam Stone Trading BV', 'Netherlands', 'buyer@rotterdamstone.example'],
  ['Granit Import GmbH', 'Germany', 'einkauf@granitimport.example'],
  ['Marbres du Sud SARL', 'France', 'achats@marbresdusud.example'],
  ['Emirates Stone Supply LLC', 'United Arab Emirates', 'purchase@emiratesstone.example'],
  ['Thames Stone Ltd', 'United Kingdom', 'buying@thamesstone.example'],
  ['Lakeside Granite LLC', 'United States', 'orders@lakesidegranite.example'],
  ['Maple Stone Inc.', 'Canada', 'purchasing@maplestone.example'],
  ['Pacific Granite Pty Ltd', 'Australia', 'buyer@pacificgranite.example'],
  ['Piedras del Norte SA', 'Spain', 'compras@piedrasdelnorte.example'],
  ['Nordic Sten AB', 'Sweden', 'inkop@nordicsten.example'],
];

/**
 * One link per buyer (D-479). D-480 (owner 4 Dec 2026, mockups approved): up to 10 buyers at once — rows typed or
 * filled from a CSV in the browser. Nothing is created unless every row is right; no e-mail is sent to the buyers
 * (owner choice A). Port of AssociatePortalController::createInvitation.
 */
async function createInvitation(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/clients')) {
    return;
  }
  const body = req.body || {};
  const asList = (v) => (Array.isArray(v) ? Array.from(v, (x) => (x === undefined ? '' : x)) : [v === undefined ? '' : v]);
  const companies = asList(body.company_name);
  const countries = asList(body.country);
  const emails = asList(body.buyer_email); // D-485: optional, for NexaCrest only
  const rows = [];
  const typed = [];
  companies.forEach((c, n) => {
    const company = (typeof c === 'string' ? c : '').trim();
    const country = (typeof countries[n] === 'string' ? countries[n] : '').trim();
    const email = (typeof emails[n] === 'string' ? emails[n] : '').trim();
    typed.push({ company: [...company].slice(0, 255).join(''), country: [...country].slice(0, 100).join(''), email: [...email].slice(0, 255).join('') });
    if (company !== '' || country !== '' || email !== '') rows.push({ n: n + 1, company, country, email });
  });
  const errors = [];
  const seen = {};
  if (a.status !== 'active') {
    errors.push('You can invite clients once your account is active.');
  } else if (rows.length === 0) {
    errors.push('Enter the company name and its country.');
  } else if (rows.length > MAX_LINKS_AT_ONCE) {
    errors.push(`At most ${MAX_LINKS_AT_ONCE} buyers at once.`);
  } else {
    const one = rows.length === 1;
    for (const r of rows) {
      const at = one ? '' : `Row ${r.n}: `;
      const key = r.company.toLowerCase();
      if (len(r.company) < 2 || len(r.company) > 255 || r.country === '' || len(r.country) > 100) {
        errors.push(`${at}enter the company name and its country.`);
      } else if (r.email !== '' && (len(r.email) > 255 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(r.email))) {
        errors.push(`${at}the buyer's e-mail is not a valid address (or leave it empty).`);
      } else if (seen[key] !== undefined) {
        errors.push(`${at}${r.company} is already in row ${seen[key]}.`);
      } else if (await associateInvitationRepository.openLinkFor(Number(a.id), r.company)) {
        errors.push(`${at}you already have a link for ${r.company} — see Links and requests.`);
      }
      if (seen[key] === undefined) seen[key] = r.n;
    }
  }
  if (errors.length) {
    if (errors.length === 1 && !errors[0].startsWith('Row ')) errors[0] = errors[0].charAt(0).toUpperCase() + errors[0].slice(1);
    req.session._associate_invite_rows = typed.slice(0, MAX_LINKS_AT_ONCE); // shown again to correct
    flash.set(req, 'error', errors.join(' ') + (rows.length > 1 ? ' No link was made.' : ''));
    res.redirect('/associate/clients#invite');
    return;
  }
  const made = [];
  for (const r of rows) {
    const inv = await associateInvitationRepository.createLink(Number(a.id), r.company, r.country, r.email !== '' ? r.email : null);
    await associateEventRepository.add(Number(a.id), 'link_created', `Buyer registration link created for ${r.company} (${r.country}).`, null, null, inv.id, null, false);
    made.push({ company: r.company, country: r.country, url: `${associateService.appUrl()}/invite/${inv.token}` });
  }
  if (made.length === 1) {
    req.session._associate_new_link = made[0].url;
    flash.set(req, 'success', `Buyer registration link for ${made[0].company} is ready — copy it below and send it to your buyer.`);
    res.redirect('/associate/clients');
    return;
  }
  req.session._associate_new_links = made;
  flash.set(req, 'success', `${made.length} links made — one for each buyer. Each works once, for 30 days. Send each buyer their own link.`);
  res.redirect('/associate/clients#invite');
}

/**
 * D-463 (owner 4 Dec 2026): what an associate can do when his client is stuck — resend the confirmation e-mail, correct
 * the buyer's e-mail, send a new link, ask NexaCrest. Port of AssociatePortalController::clientHelp.
 */
async function clientHelp(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/clients')) {
    return;
  }
  const help = require('../services/associateClientHelp');
  const id = parseInt(req.params.id, 10) || 0;
  const body = req.body || {};
  let r;
  switch (String(req.params.action || '')) {
    case 'resend-confirmation': r = await help.resendConfirmation(a, id); break;
    case 'buyer-email': r = await help.correctBuyerEmail(a, id, body.email); break;
    case 'new-link': r = await help.newLink(a, id); break;
    case 'ask': r = await help.ask(a, id, String(body.reason || ''), String(body.note || '')); break;
    default: r = [false, 'Unknown action.'];
  }
  if (r[2]) req.session._associate_new_link = r[2];
  flash.set(req, r[0] ? 'success' : 'error', r[1]);
  res.redirect('/associate/clients#links');
}

async function cancelInvitation(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/clients')) {
    return;
  }
  const inv = await associateInvitationRepository.find(parseInt(req.params.id, 10));
  if (!inv || Number(inv.associate_id) !== Number(a.id)) {
    await notFoundPage(req, res, 'Invitation not found.');
    return;
  }
  if (!associateInvitationRepository.isUsable(inv)) {
    flash.set(req, 'error', 'This invitation can no longer be cancelled.');
  } else {
    await associateInvitationRepository.setStatus(Number(inv.id), 'cancelled');
    await associateEventRepository.add(Number(a.id), 'link_cancelled', `Buyer registration link for ${inv.company_name} cancelled.`, null, null, Number(inv.id), null, false);
    flash.set(req, 'success', 'Invitation cancelled.');
  }
  res.redirect('/associate/clients');
}

/** The associate may choose the readable part of their code once (part 4.4-A2). */
async function orders(req, res) {
  const a = await me(req);
  await render(req, res, 'orders', { orders: await visibleOrders(a, await associatePortalRepository.orders(Number(a.id))) });
}

async function order(req, res) {
  const a = await me(req);
  const id = Number(a.id);
  const rows = await associatePortalRepository.orders(id, parseInt(req.params.id, 10));
  if (!rows.length) {
    await notFoundPage(req, res, 'Order not found.');
    return;
  }
  const events = (await associateEventRepository.forAssociate(id)).filter((e) => Number(e.order_id) === Number(rows[0].id));
  const o = (await visibleOrders(await me(req), [rows[0]]))[0];
  // D-441 point 4 (2 Dec 2026): what a lower agreed price cost the associate — his own commission only.
  const priceRows = o && o.commission && o.commission.detail ? await require('../services/orderLinePricing').associatePriceRows(Number(o.id), o.commission.detail) : [];
  await render(req, res, 'order', { o, events, priceRows });
}

async function commission(req, res) {
  const a = await me(req);
  const id = Number(a.id);
  // D-263: the portal shows only the last N months of commission (plus anything still unpaid).
  const months = require('../services/associateCommission').portalMonths(await require('../repositories/incentiveRepository').settings());
  const payouts = await associatePortalRepository.portalPayouts(id, months);
  const payoutService = require('../services/associatePayoutService');
  const india = true; // D-469 (owner 4 Dec 2026): every associate is paid in rupees (was payoutService.isIndia(a))
  if (req.query.format === 'csv') {
    // D-264: the order currency for every associate; rupees (fixed amount, TDS, paid) only for an associate in India.
    if (india) {
      // D-484 (owner 4 Dec 2026, confirmed twice): the rupee amount first, then the order currency.
      csv.stream(res, 'commission-statement.csv', ['Incentive month', 'Order', 'Client', 'You are paid (INR, fixed)', 'Commission (order currency)', 'Currency', 'Fixed at (INR per unit)', 'Fixed on', 'Status', 'Paid on', 'Paid INR', 'TDS INR', 'Reference', 'Note'],
        payouts.map((p) => [p.incentive_month, p.order_reference, p.company_legal_name, p.amount_inr, p.amount_fc, p.currency_code, p.fixed_rate, p.fixed_on, p.status, p.paid_on, p.paid_inr, p.tds_inr, p.paid_reference || '', p.note || p.hold_reason || '']));
      return;
    }
    csv.stream(res, 'commission-statement.csv', ['Incentive month', 'Order', 'Client', 'Commission', 'Currency', 'Status', 'Paid on', 'Reference', 'Note'],
      payouts.map((p) => [p.incentive_month, p.order_reference, p.company_legal_name, p.amount_fc, p.currency_code, p.status, p.paid_on, p.paid_reference || '', p.note || p.hold_reason || '']));
    return;
  }
  const invoiceByPayout = {};
  for (const p of payouts) {
    p.month_label = incentiveService.monthLabel(String(p.incentive_month));
    // Owner decision 2 Nov 2026 (D-235): gross / TDS (section, rate) / net.
    p.gross_inr = Number(p.paid_inr || 0) + Number(p.tds_inr || 0);
    p.tdsRateLabel = Number(p.tds_rate || 0) > 0 ? require('../services/associateTds').pct(Number(p.tds_rate)) : '';
    p.status_label = Number(p.amount_inr) < 0 && p.status === 'due' ? 'We will take this off your next payment' : associatePortalRepository.payoutLabel(p, false, String(p.incentive_month));
    p.rate_text = associatePortalRepository.orderRateText(p); // D-292: the % fixed on the order
    if (india && p.fixed_rate !== null && p.fixed_rate !== undefined && p.status !== 'paid' && Number(p.amount_inr) > 0) {
      p.fixed_line = payoutService.fixedRupeeLine(p.amount_inr, p.fixed_rate, p.currency_code, p.fixed_on);
    }
    const inv = await associateDocumentRepository.invoiceForPayout(Number(p.id));
    if (inv) invoiceByPayout[p.id] = { id: Number(inv.id), reference: inv.reference };
  }
  await render(req, res, 'commission', {
    payouts,
    ...(await (async () => { const totals = await associatePortalRepository.totals(id, months); return { totals, totalsText: totalsText(totals) }; })()),
    isIndia: india,
    howFixed: await payoutService.howFixedBox(a),
    print: req.query.print === '1',
    invoiceByPayout,
    documents: await portalDocuments(id),
    advices: await require('../services/associatePaymentAdvice').forAssociate(id), // D-410 (8): "Payments to you"
    docKinds: associateDocumentRepository.KINDS,
    // D-292: the current % and "How it works" at the top; the % fixed on each order in the list.
    ...(await myCommissionData(a)),
  });
}

async function uploadInvoice(req, res) {
  const a = await me(req);
  const payout = await incentiveRepository.findPayout(parseInt(req.params.id, 10));
  if (!payout || payout.payee_kind !== 'associate' || Number(payout.associate_id) !== Number(a.id)) {
    await notFoundPage(req, res, 'Payout not found.');
    return;
  }
  const no = String((req.body || {}).invoice_no || '').trim();
  if (no === '' || len(no) > 100) {
    flash.set(req, 'error', 'Enter your invoice number.');
    res.redirect('/associate/commission');
    return;
  }
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'invoice_file', 'associate_document', 'associates/documents', null, null, null, null, a.name, 'Associate commission invoice');
  } catch (e) {
    flash.setErrorFromException(req, e);
    res.redirect('/associate/commission');
    return;
  }
  await associateDocumentRepository.add(Number(a.id), 'invoice', fileId, Number(payout.id), no, true, null);
  await associateEventRepository.add(Number(a.id), 'invoice_uploaded', `Invoice ${no} uploaded for the commission on order ${payout.order_id}.`, null, Number(payout.order_id), null, null, false);
  await auditLogRepository.log(null, 'ASSOCIATE_INVOICE_UPLOADED', 'incentive_payouts', Number(payout.id), null, null, no);
  flash.set(req, 'success', `Invoice ${no} received.`);
  res.redirect('/associate/commission');
}

async function profile(req, res) {
  const a = await me(req);
  const id = Number(a.id);
  const associateCommission = require('../services/associateCommission');
  const [level] = await associateCommission.levelForAssociate(a, null);
  const commissionSettings = await associateCommission.settings();
  // D-263: the rate only (no level name, no ladder wording), and only with "Show commission %".
  const commissionNow = (await associateAccess.allows(a, 'commission_pct'))
    ? `${(a.commission_mode || 'ladder') === 'fixed' ? 'Your commission: ' : 'Your commission on your next order: '}${associateCommission.rateLabel(level)}`
    : 'Your commission is as set out in your agreement.';
  const today = associateService.todayIst();
  const banks = await associateBankRepository.forAssociate(id);
  for (const b of banks) {
    b.masked = associateBankRepository.masked(b);
    b.usable_later = !!b.usable_from && String(b.usable_from).slice(0, 10) > today;
    b.status_text = require('../services/associateBankConfirmation').associateStatus(b, today); // D-293
  }
  const usable = await associateBankRepository.usable(id);
  const docs = await portalDocuments(id);
  await render(req, res, 'profile', {
    commissionNow,
    commissionSettings,
    runLabel: associateCommission.runLabel(commissionSettings),
    banks,
    usableBankMasked: usable ? associateBankRepository.masked(usable) : null,
    documents: docs,
    docKinds: associateDocumentRepository.KINDS,
    associateKinds: associateDocumentRepository.uploadKinds(String(a.based_in || '')), // owner 4 Dec 2026: no Indian papers for an associate abroad
    kyc: await (async () => { // D-467: each row with what it is, how to give it, and its upload button
      const list = await associateKyc.checklist(a, docs);
      const kinds = associateDocumentRepository.uploadKinds(String(a.based_in || ''));
      return list.map((i) => { const kind = portalView.KYC_UPLOAD_KIND[i.key] || null; return { ...i, help: portalView.kycHelp(i.key, (a.based_in || 'india') === 'india'), uploadKind: kind && kinds.includes(kind) ? kind : null }; });
    })(),
    steps: await portalView.steps(a, docs), // D-467
    kycOpen: (await associateKyc.checklist(a, docs)).filter((i) => ['missing', 'rejected'].includes(i.status)).length,
    chip: portalView.statusChip(a.status),
    agreementState: await associateKyc.agreementStatus(a, docs), agreementLabels: associateKyc.AGREEMENT_STATUS_LABELS, // D-459
    agreementToDo: (await associateKyc.agreementStatus(a, docs)).status === 'accepted' ? [] : await require('../services/associateAgreementFill').associateToDo(a), // owner 4 Dec 2026
    ...(await (async () => { const [c, u] = await associateKyc.videoCode(a); return { videoCode: c, videoUntil: u, videoSteps: associateKyc.videoSteps(c) }; })()), // D-456: his one-time code
    kycLabels: associateKyc.STATUS_LABELS,
    docRules: associateKyc.REFERENCE_RULES, docOtherRule: associateKyc.OTHER_RULE, idDocTypes: associateKyc.ID_DOC_TYPES,
    bankWaitDays: await associateService.bankWaitDays(),
    // D-293: confirm within 7 days; waits for a first / changed account.
    bankConfirmDays: require('../services/bankDetailsCheck').CONFIRM_DAYS,
    bankWaitFirst: await require('../services/bankDetailsCheck').waitDays(true),
    addressGrace: await associateKyc.addressGraceNote(a), // D-290
    videoGrace: associateKyc.videoGraceNote(a), // D-417
    ...(await myCommissionData(a)),
  });
}

async function saveProfile(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/profile')) {
    return;
  }
  const body = req.body || {};
  const phone = String(body.phone || '').trim();
  const address = String(body.address || '').trim();
  const pan = String(body.pan || '').trim().toUpperCase();
  const gstin = String(body.gstin || '').trim().toUpperCase();
  let error = null;
  if (phone === '' || len(address) < 10) error = 'Enter your phone number and your full address — both are needed for your agreement.'; // D-461
  else if (len(phone) > 40 || len(address) > 1000) error = 'Phone or address is too long.';
  else if (pan !== '' && a.based_in === 'india' && !/^[A-Z]{5}\d{4}[A-Z]$/.test(pan)) error = 'Enter the PAN as on the card (e.g. ABCDE1234F).';
  else if (gstin !== '' && !/^\d{2}[A-Z0-9]{13}$/.test(gstin)) error = 'Enter the 15-character GSTIN, or leave it empty.';
  if (error) {
    flash.set(req, 'error', error);
  } else {
    await associateRepository.setFields(Number(a.id), { phone: phone || null, address: address || null, pan: pan || null, gstin: gstin || null });
    await auditLogRepository.log(null, 'ASSOCIATE_PROFILE_UPDATED', 'associates', Number(a.id));
    flash.set(req, 'success', 'Profile saved.');
  }
  res.redirect('/associate/profile');
}

/** D-504 (owner 5 Dec 2026): "Finish your registration" — his details, ID proof and address proof on one page. */
async function registration(req, res) {
  const a = await me(req);
  if (String((req.query || {}).later || '') === '1') {
    req.session.associate_registration_later = 1;
    res.redirect('/associate');
    return;
  }
  const docs = await associateDocumentRepository.forAssociate(Number(a.id));
  const idKinds = (a.based_in || 'india') === 'india' ? ['aadhaar', 'identity'] : ['identity'];
  const onFile = (kinds) => docs.find((d) => kinds.includes(d.kind) && !['rejected', 'removed'].includes(d.status)) || null;
  await render(req, res, 'registration', { idDoc: onFile(idKinds), addressDoc: onFile(['address']), panDoc: onFile(['pan']),
    needed: await associateKyc.needsRegistration(a), idDocTypes: associateKyc.ID_DOC_TYPES });
}

/** D-504: saves the registration; "Send for checking" needs everything, "Save and finish later" keeps what is typed. */
async function saveRegistration(req, res) {
  const a0 = await me(req);
  if (refuseWhenSuspended(req, res, a0, '/associate')) return;
  const body = req.body || {};
  const india = (a0.based_in || 'india') === 'india';
  const later = body.later !== undefined;
  const phone = String(body.phone || '').trim();
  const address = String(body.address || '').trim();
  const pan = String(body.pan || '').trim().toUpperCase();
  const gstin = String(body.gstin || '').trim().toUpperCase();
  const taxId = String(body.tax_id || '').trim();
  const back = (msg) => { flash.set(req, 'error', msg); res.redirect('/associate/registration'); };
  const docs = await associateDocumentRepository.forAssociate(Number(a0.id));
  const onFile = (kinds) => docs.some((d) => kinds.includes(d.kind) && !['rejected', 'removed'].includes(d.status));
  const idKinds = india ? ['aadhaar', 'identity'] : ['identity'];
  const files = req.files || {};
  const idFile = (files.id_file || [])[0] || null;
  const addressFile = (files.address_file || [])[0] || null;
  const sameAsId = !!body.id_shows_address;
  let error = null;
  if (len(phone) > 40 || len(address) > 1000 || len(taxId) > 50) error = 'Phone, address or tax ID is too long.';
  else if (pan !== '' && india && !/^[A-Z]{5}\d{4}[A-Z]$/.test(pan)) error = 'Enter the PAN as on the card (e.g. ABCDE1234F).';
  else if (gstin !== '' && !/^\d{2}[A-Z0-9]{13}$/.test(gstin)) error = 'Enter the 15-character GSTIN, or leave it empty.';
  else if (!later) {
    if (phone === '' || len(address) < 10) error = 'Enter your phone number and your full address.';
    else if (india && pan === '' && String(a0.pan || '').trim() === '' && !onFile(['pan'])) error = 'Enter your PAN.';
    else if (!idFile && !onFile(idKinds)) error = 'Upload your ID proof.';
    else if (!addressFile && !sameAsId && !onFile(['address'])) error = 'Upload your address proof, or tick "My ID proof also shows my address".';
  }
  if (error) { back(error); return; }
  const fields = Object.fromEntries(Object.entries({ phone, address, pan: india ? pan : '', gstin: india ? gstin : '', tax_id: india ? '' : taxId }).filter(([, v]) => v !== ''));
  if (Object.keys(fields).length) {
    await associateRepository.setFields(Number(a0.id), fields);
    await auditLogRepository.log(null, 'ASSOCIATE_PROFILE_UPDATED', 'associates', Number(a0.id), null, null, null, 'Registration (D-504)');
  }
  const a = (await associateRepository.find(Number(a0.id))) || a0;
  const KINDS = associateDocumentRepository.KINDS;
  const sent = [];
  const store = async (file, field, kind) => {
    req.file = file;
    return fileUploadService.handleUpload(req, field, 'associate_document', 'associates/documents', null, null, null,
      associateKyc.appFileName(kind, a.name, file.originalname || ''), a.name, KINDS[kind]);
  };
  if (idFile) {
    const kind = india && body.id_kind === 'aadhaar' ? 'aadhaar' : 'identity';
    const [reference, idType, refError] = associateKyc.checkUpload(kind, body.id_reference, body.id_doc_type);
    if (refError) { back(refError); return; }
    let idFileId;
    try { idFileId = await store(idFile, 'id_file', kind); } catch (e) { flash.setErrorFromException(req, e); res.redirect('/associate/registration'); return; }
    await associateDocumentRepository.add(Number(a.id), kind, idFileId, null, reference, true, null, idType);
    sent.push(kind);
    if (sameAsId && !addressFile && !onFile(['address'])) {
      await associateDocumentRepository.add(Number(a.id), 'address', idFileId, null, null, true, null);
      sent.push('address');
    }
  }
  if (addressFile) {
    let addrFileId;
    try { addrFileId = await store(addressFile, 'address_file', 'address'); } catch (e) { flash.setErrorFromException(req, e); res.redirect('/associate/registration'); return; }
    await associateDocumentRepository.add(Number(a.id), 'address', addrFileId, null, null, true, null);
    sent.push('address');
  }
  req.file = undefined;
  for (const kind of sent) {
    await auditLogRepository.log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', Number(a.id), 'kind', null, kind);
    await associateKyc.notifyStaffOfUpload(a, kind);
  }
  if (later) {
    req.session.associate_registration_later = 1;
    flash.set(req, 'success', 'Saved — you can finish your registration any time from Home.');
    res.redirect('/associate');
    return;
  }
  await auditLogRepository.log(null, 'ASSOCIATE_REGISTRATION_SENT', 'associates', Number(a.id));
  delete req.session.associate_registration_later;
  flash.set(req, 'success', 'Thank you — NexaCrest will check your ID proof and address proof and then send you your agreement to sign.');
  res.redirect('/associate');
}

async function uploadDocument(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/profile')) {
    return;
  }
  const kind = String((req.body || {}).kind || '');
  const KINDS = associateDocumentRepository.KINDS;
  if (!associateDocumentRepository.uploadKinds(String(a.based_in || '')).includes(kind)) {
    flash.set(req, 'error', 'Choose what the document is.');
    res.redirect('/associate/profile');
    return;
  }
  if (kind === 'video_kyc') { // D-456: the video he recorded, with the one-time code his portal showed him
    await uploadOwnVideo(req, res, a);
    return;
  }
  // Owner decision D-251 (A4): the document's number / reference, checked per kind (Aadhaar: last 4 digits only).
  // D-290: an ID document carries its type and number; ID and address proofs get app-set file names.
  const [reference, idType, refError] = associateKyc.checkUpload(kind, (req.body || {}).reference, (req.body || {}).id_doc_type);
  if (refError) {
    flash.set(req, 'error', refError);
    res.redirect('/associate/profile');
    return;
  }
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'document_file', 'associate_document', 'associates/documents', null, null, null,
      associateKyc.appFileName(kind, a.name, req.file ? req.file.originalname : ''), a.name, KINDS[kind]);
  } catch (e) {
    flash.setErrorFromException(req, e);
    res.redirect('/associate/profile');
    return;
  }
  await associateDocumentRepository.add(Number(a.id), kind, fileId, null, reference, true, null, idType);
  await auditLogRepository.log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', Number(a.id), 'kind', null, kind);
  await associateKyc.notifyStaffOfUpload(a, kind);
  flash.set(req, 'success', `${KINDS[kind]} received — NexaCrest will check it.`);
  res.redirect('/associate/profile');
}

/**
 * D-456 (owner 4 Dec 2026): the video KYC the associate recorded himself — MP4 / MOV / WebM up to 50 MB, with the one-time
 * code he was shown (it must still be valid); a new code is made after the upload. Staff accept or reject it like any
 * other document. Port of AssociatePortalController::uploadOwnVideo.
 */
async function uploadOwnVideo(req, res, a) {
  const code = String(a.video_kyc_code || '');
  const untilDay = a.video_kyc_code_until ? dayString(a.video_kyc_code_until) : '';
  if (code === '' || untilDay === '' || untilDay < require('../helpers/dbDateTime').todayIst()) {
    flash.set(req, 'error', 'Your video code has run out. Please record the video again with the new code shown under "Video KYC".');
    res.redirect('/associate/profile#kyc');
    return;
  }
  const KINDS = associateDocumentRepository.KINDS;
  let fileId;
  try {
    fileId = await fileUploadService.handleUpload(req, 'document_file', 'associate_video_self', 'associates/documents', null, null, null,
      associateKyc.appFileName('video_kyc', a.name, req.file ? req.file.originalname : ''), a.name, KINDS.video_kyc);
  } catch (e) {
    flash.setErrorFromException(req, e);
    res.redirect('/associate/profile#kyc');
    return;
  }
  await associateDocumentRepository.add(Number(a.id), 'video_kyc', fileId, null, `Code ${code}`, true, null);
  await db.execute('UPDATE associates SET video_kyc_code = NULL, video_kyc_code_until = NULL WHERE id = :id', { id: Number(a.id) });
  await auditLogRepository.log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', Number(a.id), 'kind', null, 'video_kyc');
  await associateKyc.notifyStaffOfUpload(a, 'video_kyc');
  flash.set(req, 'success', 'Your video KYC was received — NexaCrest will check it.');
  res.redirect('/associate/profile#kyc');
}

/** A DATE column value (Date or string) as Y-m-d. */
function dayString(v) {
  return (v instanceof Date ? require('../helpers/dbDateTime').ymd(v) : String(v || '')).slice(0, 10);
}

/** Bank details: a request; the verified account keeps being used until Accounts verify the new one (AS-7). */
async function requestBank(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/profile')) {
    return;
  }
  const result = validateBank(a, req.body || {});
  if (typeof result === 'string') {
    flash.set(req, 'error', result);
    res.redirect('/associate/profile');
    return;
  }
  try {
    result.proof_file_id = await fileUploadService.handleUpload(req, 'proof_file', 'associate_document', 'associates/bank', null, null, null, null, a.name, 'Bank proof');
  } catch (e) {
    flash.set(req, 'error', 'Attach a cancelled cheque or a bank letter (PDF or image).');
    res.redirect('/associate/profile');
    return;
  }
  const id = await associateBankRepository.request(Number(a.id), result, true, null);
  // D-293: the associate confirms it first (code to their registered e-mail), then NexaCrest verifies it.
  await require('../services/associateBankConfirmation').start(id, a, true, null);
  // D-281: the relationship manager and Accounts & Finance's verifiers.
  await notificationRepository.notifyRouted(await permissionRepository.usersWithPermission('manage_associate_bank'), await require('../services/staffRouting').forAssociate(a, true),
    'associate_bank_change', null, `Associate ${a.name} asked to change their bank details — they confirm them first, then one person verifies them.`);
  flash.set(req, 'success', `New bank details received. Please confirm them now with the code we e-mail you. ${await associateService.bankPaymentsSentence(Number(a.id))}`);
  res.redirect('/associate/bank/confirm');
}

// ---------------------------------------------------------------- D-293: the associate confirms new bank details

/** The confirm page: current vs new, last 4 digits, the e-mailed code, "These are my bank details". */
async function showBankConfirm(req, res) {
  const a = await me(req);
  const confirmation = require('../services/associateBankConfirmation');
  const b = await confirmation.open(Number(a.id));
  if (!b) {
    flash.set(req, 'info', 'No new bank details are waiting for your confirmation.');
    res.redirect('/associate/profile');
    return;
  }
  const devCode = req.session ? req.session.associateBankCodeDev : null;
  if (req.session) delete req.session.associateBankCodeDev;
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  await render(req, res, 'bank_confirm', {
    b, current: await associateBankRepository.usable(Number(a.id)),
    byName: Number(b.requested_by_associate) === 1 ? 'you' : 'NexaCrest (from your signed form)', maskedEmail: bankDetailsCheck.maskEmail(a.email || ''),
    codeMinutes: bankDetailsCheck.CODE_MINUTES, devCode: associatePortalService.showCodeOnScreen() ? devCode : null,
  });
}

async function sendBankCode(req, res) {
  const a = await me(req);
  const confirmation = require('../services/associateBankConfirmation');
  const bankDetailsCheck = require('../services/bankDetailsCheck');
  const b = await confirmation.open(Number(a.id));
  if (!b) {
    flash.set(req, 'error', 'No new bank details are waiting for your confirmation.');
    res.redirect('/associate/profile');
    return;
  }
  if (await confirmation.sendCode(a, b, req)) {
    flash.set(req, 'success', `We e-mailed a 6-digit code to ${bankDetailsCheck.maskEmail(a.email)}. It is valid for ${bankDetailsCheck.CODE_MINUTES} minutes.`);
  } else {
    flash.set(req, 'error', 'There is no e-mail address on your account — contact NexaCrest.');
  }
  res.redirect('/associate/bank/confirm');
}

async function confirmBank(req, res) {
  const a = await me(req);
  const confirmation = require('../services/associateBankConfirmation');
  const b = await confirmation.open(Number(a.id));
  const body = req.body || {};
  const error = !b ? 'No new bank details are waiting for your confirmation.' : await confirmation.confirm(a, Number(b.id), body.last4, body.code, !!body.mine);
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(b ? '/associate/bank/confirm' : '/associate/profile');
    return;
  }
  flash.set(req, 'success', `Thank you — confirmed. NexaCrest will now check the new details. ${await confirmation.usableSentence(Number(a.id))}`);
  res.redirect('/associate/profile');
}

async function bankNotMe(req, res) {
  const a = await me(req);
  const confirmation = require('../services/associateBankConfirmation');
  const b = await confirmation.open(Number(a.id));
  if (!b || !(await confirmation.notMe(a, Number(b.id)))) {
    flash.set(req, 'error', 'No new bank details are waiting for your confirmation.');
    res.redirect('/associate/profile');
    return;
  }
  flash.set(req, 'error', confirmation.NOT_ME_MESSAGE);
  res.redirect('/associate/profile');
}

/** D-410 (8): the associate downloads their own payment advice (PDF or Word). */
async function paymentAdvice(req, res) {
  const a = await me(req);
  const advice = await require('../services/associatePaymentAdvice').find(parseInt(req.params.id, 10));
  if (!advice || Number(advice.associate_id) !== Number(a.id)) {
    await notFoundPage(req, res, 'Payment advice not found.');
    return;
  }
  await require('./associateAdminController').sendAdvice(res, advice, String(req.params.format || 'pdf'));
}

/** D-417: the associate's documents without the staff-only kinds (the video KYC recording). */
async function portalDocuments(id) {
  return (await associateDocumentRepository.forAssociate(id)).filter((d) => associateDocumentRepository.visibleToAssociate(d));
}

/** D-458 (owner 4 Dec 2026): he removes his own upload while it is still Pending; the file is kept and the Audit Log says so. */
async function removeDocument(req, res) {
  const a = await me(req);
  if (refuseWhenSuspended(req, res, a, '/associate/profile')) {
    return;
  }
  const doc = await associateDocumentRepository.find(Number(req.params.id));
  if (!doc || Number(doc.associate_id) !== Number(a.id) || !associateDocumentRepository.removableByAssociate(doc)
    || !(await associateDocumentRepository.removeByAssociate(Number(doc.id), Number(a.id)))) {
    flash.set(req, 'error', 'Only a document you uploaded that NexaCrest has not checked yet can be removed.');
  } else {
    const label = associateDocumentRepository.KINDS[doc.kind] || doc.kind;
    await auditLogRepository.log(null, 'ASSOCIATE_DOCUMENT_REMOVED', 'associate_documents', Number(doc.id), 'status', 'received', 'removed', `Removed by the associate while pending: ${label}`);
    flash.set(req, 'success', `${associateDocumentRepository.KINDS[doc.kind] || 'Document'} removed.`);
  }
  res.redirect('/associate/profile#kyc');
}

async function downloadDocument(req, res) {
  const a = await me(req);
  const doc = await associateDocumentRepository.find(parseInt(req.params.id, 10));
  if (!doc || Number(doc.associate_id) !== Number(a.id) || !associateDocumentRepository.visibleToAssociate(doc)) {
    await notFoundPage(req, res, 'Document not found.');
    return;
  }
  // D-261: TDS paperwork (Form 16A / 15CA / 15CB) only with "TDS certificates".
  if (associateAccess.TDS_KINDS.includes(String(doc.kind)) && !(await associateAccess.allows(a, 'tds_certificates'))) {
    await require('../middleware/associateAuth').notAvailable(req, res, a);
    return;
  }
  sendFile(res, doc.server_path, doc.original_filename, doc.mime_type || 'application/octet-stream');
}

async function downloadAgreement(req, res) {
  const a = await me(req);
  const file = a.agreement_file_id ? await fileStoreRepository.find(Number(a.agreement_file_id)) : null;
  if (!file) {
    await notFoundPage(req, res, 'No signed agreement is on file yet.');
    return;
  }
  await auditLogRepository.log(null, 'ASSOCIATE_AGREEMENT_DOWNLOADED_BY_ASSOCIATE', 'associates', Number(a.id));
  sendFile(res, file.server_path, file.original_filename, file.mime_type || 'application/pdf'); // D-477: PDF, photo or Word
}

/** D-459 (owner 4 Dec 2026): the agreement NexaCrest sent to his portal — he downloads it, signs it and uploads the signed copy. */
async function downloadAgreementToSign(req, res) {
  const a = await me(req);
  let sent = await associateKyc.agreementSent(Number(a.id));
  // D-475: once he has uploaded his signed copy, the unsigned copy is no longer shown to him (again only if it is sent back).
  if (sent && !['to_sign', 'rejected'].includes((await associateKyc.agreementStatus(a)).status)) sent = null;
  const file = sent ? await fileStoreRepository.find(Number(sent.file_id)) : null;
  if (!file) {
    await notFoundPage(req, res, 'No agreement has been sent to you yet.');
    return;
  }
  await auditLogRepository.log(null, 'ASSOCIATE_AGREEMENT_DOWNLOADED_BY_ASSOCIATE', 'associates', Number(a.id), null, null, `${sent.agreement_no} — to sign`);
  sendFile(res, file.server_path, file.original_filename, file.mime_type || 'application/pdf');
}

async function messages(req, res) {
  const a = await me(req);
  const rm = a.relationship_manager_id ? await userRepository.findById(Number(a.relationship_manager_id)) : null;
  await render(req, res, 'messages', { messages: await associateEventRepository.messages(Number(a.id)), rm });
}

async function sendMessage(req, res) {
  const a = await me(req);
  const body = String((req.body || {}).body || '').trim();
  if (body === '' || len(body) > 4000) {
    flash.set(req, 'error', 'Write your message (up to 4,000 characters).');
  } else {
    await associateEventRepository.addMessage(Number(a.id), true, null, body);
    // D-281: the relationship manager (without one: the associate team, else the MD).
    const to = await require('../services/staffRouting').forAssociate(a);
    for (const uid of to) {
      await notificationRepository.create(uid, null, 'associate_message', null, `Message from associate ${a.name}.`);
    }
    flash.set(req, 'success', 'Message sent.');
  }
  res.redirect('/associate/messages');
}

function prices(req, res) {
  res.redirect('/associate/catalogue');
}

/**
 * Owner decision D-255 (5 Nov 2026): the catalogue — products the associate may
 * price, with no prices, supplier names or quarry locations; "Get price" on each.
 */
async function catalogue(req, res) {
  const a = await me(req);
  const priceRequestService = require('../services/priceRequestService');
  await render(req, res, 'catalogue', {
    products: await priceRequestService.catalogue(a),
    left: await priceRequestService.leftToday(a),
    limit: await priceRequestService.dailyLimit(a),
    requests: (await priceRequestService.forAssociate(Number(a.id), 20)).map(({ figures, ...r }) => ({ ...r, display_status: priceRequestService.displayStatus(r) })), // never the full figures (cost) — D-255
  });
}

async function getPriceForm(req, res) {
  const a = await me(req);
  const priceRequestService = require('../services/priceRequestService');
  const product = await require('../repositories/productRepository').find(parseInt(req.params.id, 10) || 0);
  if (!product || !(await priceRequestService.mayPrice(a, product))) {
    flash.set(req, 'error', 'That product is not in your catalogue.');
    res.redirect('/associate/catalogue');
    return;
  }
  await render(req, res, 'get_price', {
    product,
    specs: await require('../services/productSpecs').offered(product),
    left: await priceRequestService.leftToday(a),
    old: flash.pullOld(req),
  });
}

async function requestPrice(req, res) {
  const a = await me(req);
  const productId = parseInt(req.params.id, 10) || 0;
  if (refuseWhenSuspended(req, res, a, `/associate/catalogue/${productId}`)) return;
  const product = await require('../repositories/productRepository').find(productId);
  if (!product || !(await require('../services/priceRequestService').inAssociateBrand(a, product))) { // D-435
    flash.set(req, 'error', 'That product is not in your catalogue.');
    res.redirect('/associate/catalogue');
    return;
  }
  const body = req.body || {};
  const selection = {};
  const raw = body.spec && typeof body.spec === 'object' ? body.spec : {};
  for (const [specId, optionId] of Object.entries(raw)) {
    if (/^\d+$/.test(String(specId)) && /^\d+$/.test(String(optionId))) selection[Number(specId)] = Number(optionId);
  }
  const [id, error] = await require('../services/priceRequestService').create(a, product, selection, !!body.other, body.note !== undefined ? String(body.note) : null);
  if (error !== null) {
    flash.set(req, 'error', error);
    flash.setOld(req, body);
    res.redirect(`/associate/catalogue/${productId}`);
    return;
  }
  res.redirect(`/associate/price-requests/${id}`);
}

async function priceRequest(req, res) {
  const a = await me(req);
  const priceRequestService = require('../services/priceRequestService');
  const r = await priceRequestService.find(parseInt(req.params.id, 10) || 0);
  if (!r || Number(r.associate_id) !== Number(a.id)) {
    flash.set(req, 'error', 'That price request was not found.');
    res.status(404);
    res.redirect('/associate/catalogue');
    return;
  }
  let breakdown = {};
  if (r.breakdown) { try { breakdown = JSON.parse(r.breakdown) || {}; } catch (e) { breakdown = {}; } }
  const { figures, ...shown } = r; // never the full figures (cost) — D-255
  const product = await require('../repositories/productRepository').find(Number(r.product_id));
  // Owner decision D-339: the associate's own two prices (their level only) per CBM / SQM / SQFT
  // at the requested thickness — the same prices, nothing new is priced.
  const unitPrices = require('../services/unitPrices');
  const mm = product ? await unitPrices.selectionThicknessMm(product, String(r.selection ?? '')) : null;
  const otherUnits = r.quote !== null && r.quote !== undefined ? {
    quote: unitPrices.convert(Number(r.quote), String(r.unit ?? ''), mm),
    lowest: unitPrices.convert(Number(r.lowest), String(r.unit ?? ''), mm),
    mm,
  } : null;
  await render(req, res, 'price_request', {
    r: shown,
    otherUnits,
    product,
    status: priceRequestService.displayStatus(r),
    breakdown,
    left: await priceRequestService.leftToday(a),
  });
}

module.exports = { registration, saveRegistration, clientHelp, downloadAgreementToSign, removeDocument,
  showLogin, showBrandLogin, login, showCode, verifyCode, logout, showForgotPassword, forgotPassword, showSetPassword, setPassword, home, clients, createInvitation, cancelInvitation,
  orders, order, commission, uploadInvoice, profile, saveProfile, uploadDocument, requestBank, downloadDocument, downloadAgreement, paymentAdvice,
  showBankConfirm, sendBankCode, confirmBank, bankNotMe, commissionHeadline,
  messages, sendMessage, prices, catalogue, getPriceForm, requestPrice, priceRequest,
};
