'use strict';

const flash = require('../helpers/flash');
const rateLimiter = require('../helpers/rateLimiter');
const associateRegistrationRepository = require('../repositories/associateRegistrationRepository');
const associateRepository = require('../repositories/associateRepository');
const associateEventRepository = require('../repositories/associateEventRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const incentiveRepository = require('../repositories/incentiveRepository');
const notificationRepository = require('../repositories/notificationRepository');
const permissionRepository = require('../repositories/permissionRepository');
const associateService = require('../services/associateService');
const associatePortalService = require('../services/associatePortalService');
const emailService = require('../services/emailService');

/**
 * Port of AssociateRegistrationController.php. Owner decision D-253 (4 Nov 2026, A1):
 * associate self-registration. The MD (manage associates) creates a one-use link
 * valid N days (setting, default 7); the prospect fills a short form; staff accept
 * (the associate is created as Invited and gets the portal login link) or reject
 * with a reason. After the first login the associate completes the profile and the
 * KYC uploads. Expired or used links show a friendly page.
 */
const len = (s) => [...String(s ?? '')].length;

function linkUrl(raw) {
  return `${associateService.appUrl()}/associate-register/${raw}`;
}

// ------------------------------------------------------------ staff

async function index(req, res) {
  const status = String(req.query.status || 'pending');
  const newLink = req.session._associate_registration_link || null;
  delete req.session._associate_registration_link;
  res.renderView('associates/registrations', {
    status,
    registrations: await associateRegistrationRepository.all(status === 'all' ? null : status),
    links: await associateRegistrationRepository.links(),
    linkDays: await associateRegistrationRepository.linkDays(),
    brands: await require('../repositories/associateBrandRepository').usable(), // D-431
    statuses: associateRegistrationRepository.STATUSES,
    newLink,
  }, 'layout/base');
}

async function createLink(req, res) {
  const note = String((req.body || {}).note || '').trim();
  const mine = require('../services/associateBrands').userBrandId(req.user);
  // D-431: the brand the applicant joins (empty = NexaCrest); D-432: a brand manager's links are always for their brand.
  const brandRaw = mine !== null ? String(mine) : String((req.body || {}).brand_id || '').trim();
  const brand = brandRaw !== '' ? await require('../repositories/associateBrandRepository').find(parseInt(brandRaw, 10) || 0) : null;
  if (len(note) > 200) {
    flash.set(req, 'error', 'The note can be up to 200 characters.');
  } else if (brandRaw !== '' && (!brand || brand.status === 'inactive')) {
    flash.set(req, 'error', 'Choose a brand from the list.');
  } else {
    const raw = await associateRegistrationRepository.createLink(note !== '' ? note : null, req.user.id, brand ? Number(brand.id) : null);
    req.session._associate_registration_link = linkUrl(raw);
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_REGISTRATION_LINK_CREATED', 'associate_registration_links', 0, 'note', null, note);
    flash.set(req, 'success', `Associate registration link created — valid ${await associateRegistrationRepository.linkDays()} days, for one registration. Copy it below.`);
  }
  res.redirect('/associates/registrations');
}

async function cancelLink(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  await associateRegistrationRepository.cancelLink(id);
  await auditLogRepository.log(req.user.id, 'ASSOCIATE_REGISTRATION_LINK_CANCELLED', 'associate_registration_links', id);
  flash.set(req, 'success', 'Link cancelled.');
  res.redirect('/associates/registrations');
}

async function saveSettings(req, res) {
  const days = String((req.body || {}).link_days || '');
  if (!/^\d+$/.test(days) || Number(days) < 1 || Number(days) > 90) {
    flash.set(req, 'error', 'Links can be valid for 1 to 90 days.');
  } else {
    const old = await associateRegistrationRepository.linkDays();
    await incentiveRepository.setSetting('associate_registration_link_days', String(Number(days)), req.user.id);
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_REGISTRATION_SETTING_CHANGED', 'incentive_settings', 0, 'associate_registration_link_days', String(old), String(Number(days)));
    flash.set(req, 'success', `New links are valid for ${days} days.`);
  }
  res.redirect('/associates/registrations');
}

async function accept(req, res) {
  const r = await associateRegistrationRepository.find(parseInt(req.params.id, 10) || 0);
  const userId = req.user.id;
  if (!r || r.status !== 'pending') {
    flash.set(req, 'error', 'This registration was already reviewed.');
    res.redirect('/associates/registrations');
    return;
  }
  if (await associateRepository.findByEmail(String(r.email))) {
    flash.set(req, 'error', `An associate with the e-mail ${r.email} already exists — reject this registration or contact them.`);
    res.redirect('/associates/registrations');
    return;
  }
  const id = await associateRepository.create({
    name: r.name, based_in: r.based_in, country: r.country, currency_code: r.based_in === 'india' ? 'INR' : 'USD',
    email: r.email, phone: r.phone, status: 'invited', notes: 'Registered themselves through an associate registration link (D-253).',
  }, userId);
  await associateRepository.setFields(id, { city: r.city, address: r.address || null, access_level: 'starter' }); // D-461: his address, for the agreement // D-261: a new associate starts on Starter
  if (r.brand_id) { // D-431: the brand of the link the applicant joined through
    await require('../repositories/associateBrandRepository').setAssociateBrand(id, Number(r.brand_id));
  }
  // D-450 (owner 4 Dec 2026, bug fix): he starts on the company's (or his brand's) default commission option, as an
  // associate added by staff does — not on the database default (the ladder).
  await require('../repositories/pricingRepository').setAssociateCommission(id, await require('../services/associateRateCard').defaultMode(r.brand_id ? Number(r.brand_id) : null), null);
  if (!await associateRegistrationRepository.decide(Number(r.id), 'accepted', null, userId, id)) {
    flash.set(req, 'error', 'This registration was already reviewed.');
    res.redirect('/associates/registrations');
    return;
  }
  await auditLogRepository.log(userId, 'ASSOCIATE_REGISTRATION_ACCEPTED', 'associate_registrations', Number(r.id), 'associate_id', null, String(id));
  await associateEventRepository.add(id, 'registered', `Registered through an associate registration link; accepted by ${req.user.name || 'NexaCrest'}.`, null, null, null, userId, false);
  try {
    const out = {};
    const link = await associateService.invitePortal(id, userId, out);
    // D-280: "e-mailed" only when it was; the link is always shown to copy (valid 72 hours, once).
    flash.set(req, 'success', `${r.name} is now an associate (Invited). ${associateService.inviteOutcome(String(r.email), out.sent)}`, link);
  } catch (e) {
    flash.set(req, 'error', `Associate created, but the portal login link could not be sent: ${e.message}`);
  }
  res.redirect(`/associates/${id}`);
}

async function reject(req, res) {
  const r = await associateRegistrationRepository.find(parseInt(req.params.id, 10) || 0);
  const reason = String((req.body || {}).reason || '').trim();
  if (!r || r.status !== 'pending') {
    flash.set(req, 'error', 'This registration was already reviewed.');
  } else if (len(reason) < 10 || len(reason) > 300) {
    flash.set(req, 'error', 'Give the reason (10 to 300 characters) — it is e-mailed to the person.');
  } else if (await associateRegistrationRepository.decide(Number(r.id), 'rejected', reason, req.user.id, null)) {
    await auditLogRepository.log(req.user.id, 'ASSOCIATE_REGISTRATION_REJECTED', 'associate_registrations', Number(r.id), 'reason', null, reason);
    const [subject, body] = await require('../services/associateBrands').email({ brand_id: r.brand_id ?? null }, 'Your NexaCrest associate registration', // D-431
      `Hello ${r.name},\n\nThank you for registering as a NexaCrest associate. We cannot accept the registration at this time:\n${reason}\n\nNexaCrest International Private Limited`);
    const sent = await emailService.sendPlainText(String(r.email), subject, body, { kind: 'associate_registration_declined', audience: 'associate' });
    // D-280: "e-mailed" only when it was.
    flash.set(req, 'success', sent
      ? `Registration rejected — the reason was e-mailed to ${r.email}.`
      : `Registration rejected — not e-mailed: ${await require('../services/emailPolicy').notSentReason('associate_registration_declined', 'associate')}. Tell the person yourself.`);
  }
  res.redirect('/associates/registrations');
}

// ------------------------------------------------------------ public (no login)

/** D-431: the brand an applicant joins through this link (null = NexaCrest). */
async function linkBrand(link) {
  return link && link.brand_id ? require('../repositories/associateBrandRepository').find(Number(link.brand_id)) : null;
}

async function show(req, res) {
  const link = await associateRegistrationRepository.usableLink(String(req.params.token || ''));
  if (!link) {
    res.renderView('associate_register/unavailable', { wrapClass: 'intake-wrap' }, 'layout/bare');
    return;
  }
  res.renderView('associate_register/form', { wrapClass: 'intake-wrap', token: String(req.params.token), old: {}, errors: {}, brand: await linkBrand(link) }, 'layout/bare');
}

/** [data, errors by field] */
function validate(input) {
  const d = {};
  for (const f of ['name', 'email', 'phone', 'country', 'based_in', 'city', 'address']) d[f] = String((input || {})[f] ?? '').trim();
  const e = {};
  if (len(d.name) < 2 || len(d.name) > 150) e.name = 'Enter your full name (2 to 150 characters).';
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.email) || len(d.email) > 190) e.email = 'Enter a valid e-mail address — it becomes your portal login.';
  if (!/^[0-9 +()\-]{6,40}$/.test(d.phone)) e.phone = 'Enter a phone number with the country code, e.g. +[code] [number].';
  if (len(d.country) < 2 || len(d.country) > 80) e.country = 'Enter your country.';
  if (!['india', 'abroad'].includes(d.based_in)) e.based_in = 'Choose whether you are based in India or abroad.';
  if (len(d.city) < 2 || len(d.city) > 100) e.city = 'Enter your city.';
  if (len(d.address) < 10 || len(d.address) > 1000) e.address = 'Enter your full address — house / flat no., street, city, postal code, country (10 to 1000 characters).'; // D-461
  if (String((input || {}).consent || '') !== '1') e.consent = 'Tick the box to agree that NexaCrest may use these details to review your registration.';
  return [d, e];
}

async function submit(req, res) {
  const token = String(req.params.token || '');
  const link = await associateRegistrationRepository.usableLink(token);
  if (!link) {
    res.renderView('associate_register/unavailable', { wrapClass: 'intake-wrap' }, 'layout/bare');
    return;
  }
  if (await rateLimiter.tooManyRequests('associate_registration_submit', req.ip || '', 5, 15)) {
    res.status(429);
    res.renderView('associate_register/form', { wrapClass: 'intake-wrap', token, old: req.body || {}, errors: { form: 'Too many attempts from this connection — please try again in 15 minutes.' }, brand: await linkBrand(link) }, 'layout/bare');
    return;
  }
  const [d, errors] = validate(req.body);
  if (!Object.keys(errors).length && await associateRepository.findByEmail(d.email)) {
    errors.email = 'This e-mail is already registered with NexaCrest — please contact your NexaCrest contact.';
  }
  if (Object.keys(errors).length) {
    res.status(422);
    res.renderView('associate_register/form', { wrapClass: 'intake-wrap', token, old: { ...d, consent: String((req.body || {}).consent || '') }, errors, brand: await linkBrand(link) }, 'layout/bare');
    return;
  }
  if (!await associateRegistrationRepository.claimLink(Number(link.id))) {
    res.renderView('associate_register/unavailable', { wrapClass: 'intake-wrap' }, 'layout/bare');
    return;
  }
  const id = await associateRegistrationRepository.create(Number(link.id), d, req.ip || null);
  await auditLogRepository.log(null, 'ASSOCIATE_REGISTRATION_SUBMITTED', 'associate_registrations', id, 'email', null, d.email);
  // D-281: in-app for everyone who manages associates; e-mailed to the associate team (not MD / ED / Coordinator).
  await notificationRepository.notifyRouted(await permissionRepository.usersWithPermission('manage_associates'), await require('../services/staffRouting').forAssociate(null),
    'associate_registration', null, [...`New associate registration from ${d.name} (${d.city}, ${d.country}) — review it under Associates › Registrations.`].slice(0, 500).join(''));
  res.renderView('associate_register/done', { name: d.name, wrapClass: 'intake-wrap' }, 'layout/bare');
}

module.exports = { linkUrl, index, createLink, cancelLink, saveSettings, accept, reject, show, validate, submit };
