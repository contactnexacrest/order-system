'use strict';

const flash = require('../helpers/flash');
const userRepository = require('../repositories/userRepository');
const uiTemplateRepository = require('../repositories/uiTemplateRepository');
const passwordHash = require('../helpers/passwordHash');
const passwordPolicyService = require('../services/passwordPolicyService');
const authService = require('../services/authService');
const auditLogRepository = require('../repositories/auditLogRepository');
const backupCodeService = require('../services/backupCodeService');

/** docs/schema.sql Section AI — self-service staff account page (email signature, self-service password change — a natural home for other self-service settings later). */

async function edit(req, res) {
  const user = await userRepository.findById(req.user.id);
  res.renderView('account/edit', {
    user,
    activeUiTemplates: await uiTemplateRepository.active(),
    // D-265: emergency backup codes, only for Super Admin / company-settings holders.
    backupEligible: await backupCodeService.eligible(req.user.id),
    backupRemaining: await backupCodeService.remaining(req.user.id),
    backupCount: backupCodeService.COUNT,
    // D-283: "Forget all remembered computers"
    rememberDays: await require('../services/rememberBrowserService').days(),
    rememberedCount: await require('../services/rememberBrowserService').countFor(req.user.id),
  }, 'layout/base');
}

/** D-283: forget every computer remembered for my login code. */
async function forgetComputers(req, res) {
  const n = await require('../services/rememberBrowserService').forgetAll(req.user.id);
  await require('../repositories/auditLogRepository').log(req.user.id, 'LOGIN_BROWSERS_FORGOTTEN', 'users', req.user.id, null, String(n), '0', 'By the user (My Account)');
  require('../helpers/flash').set(req, 'success', n === 1 ? '1 remembered computer forgotten.' : `${n} remembered computers forgotten.`);
  res.redirect('/account#remembered-computers');
}

/** D-265: a new set of 10 backup codes (the old set stops working), shown once. Needs the current password. */
async function generateBackupCodes(req, res) {
  const userId = req.user.id;
  if (!(await backupCodeService.eligible(userId))) {
    res.status(403).send('Backup codes are only for the accounts that run the company.');
    return;
  }
  const user = await userRepository.findById(userId);
  if (!user || !(await passwordHash.verify(String(req.body.current_password || ''), user.password_hash))) {
    flash.set(req, 'error', 'Current password is incorrect.');
    res.redirect('/account#backup-codes');
    return;
  }
  const codes = await backupCodeService.generate(userId);
  res.set('Cache-Control', 'no-store');
  res.renderView('account/backup_codes', { codes }, 'layout/base');
}

async function updateSignature(req, res) {
  const signature = String(req.body.email_signature || '').trim();
  await userRepository.updateSignature(req.user.id, signature !== '' ? signature : null);
  // External QA report N-08: this action never reached the audit log, so
  // it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ACCOUNT_SIGNATURE_UPDATED', 'users', req.user.id, 'email_signature', null, null);
  flash.set(req, 'success', 'Signature saved — it will be used on every email you send through the system from now on.');
  res.redirect('/account#account-signature');
}

/** User-reported batch item 20 — the per-user opt-in/out for action-notification emails. */
async function updateNotificationPreference(req, res) {
  const enabled = !!req.body.email_action_notifications_enabled;
  await userRepository.updateNotificationPreference(req.user.id, enabled);
  // External QA report N-08: this action never reached the audit log, so
  // it never notified anyone either.
  await auditLogRepository.log(req.user.id, 'ACCOUNT_NOTIFICATION_PREFERENCE_UPDATED', 'users', req.user.id, 'email_action_notifications_enabled', null, String(Number(enabled)));
  flash.set(req, 'success', 'Notification preference saved.');
  res.redirect('/account#account-notifications');
}

/** docs/schema.sql Section BQ — self-service pick of which UI template to see; empty value clears the preference back to "follow the company default." */
async function updateUiTemplate(req, res) {
  const userId = req.user.id;
  const raw = String(req.body.ui_template_preference_id || '').trim();
  if (raw === '') {
    await userRepository.updateUiTemplatePreference(userId, null);
    // External QA report N-08: this action never reached the audit log,
    // so it never notified anyone either.
    await auditLogRepository.log(userId, 'ACCOUNT_UI_TEMPLATE_PREFERENCE_UPDATED', 'users', userId, 'ui_template_preference_id', null, null);
    flash.set(req, 'success', 'UI template preference cleared — you will now follow the company default.');
    res.redirect('/account#account-look');
    return;
  }
  const templateId = parseInt(raw, 10);
  const template = await uiTemplateRepository.findById(templateId);
  if (!template || Number(template.is_active) !== 1) {
    flash.set(req, 'error', 'That template is not available. Nothing was saved.');
    res.redirect('/account#account-look');
    return;
  }
  await userRepository.updateUiTemplatePreference(userId, templateId);
  await auditLogRepository.log(userId, 'ACCOUNT_UI_TEMPLATE_PREFERENCE_UPDATED', 'users', userId, 'ui_template_preference_id', null, String(templateId));
  flash.set(req, 'success', 'UI template preference saved.');
  res.redirect('/account#account-look');
}

/**
 * 90-item backlog #26: a voluntary, logged-in self-service password
 * change — previously the only ways a staff user's password could
 * change were the forced-at-first-login flow and the logged-out
 * forgot-password email flow, with no option for an already-logged-in
 * user who simply wants to change it. Mirrors
 * clientPortalController.changePassword()'s exact pattern (current
 * password re-verified, then passwordPolicyService, then match check).
 */
async function updatePassword(req, res) {
  const userId = req.user.id;
  const current = String(req.body.current_password || '');
  const newPassword = String(req.body.new_password || '');
  const confirm = String(req.body.confirm_password || '');

  const user = await userRepository.findById(userId);
  if (!user || !(await passwordHash.verify(current, user.password_hash))) {
    flash.set(req, 'error', 'Current password is incorrect.');
    res.redirect('/account#change-password');
    return;
  }
  const policyError = await passwordPolicyService.validate(newPassword);
  if (policyError !== null) {
    flash.set(req, 'error', policyError);
    res.redirect('/account#change-password');
    return;
  }
  if (newPassword !== confirm) {
    flash.set(req, 'error', 'New passwords do not match.');
    res.redirect('/account#change-password');
    return;
  }

  await authService.changePassword(req, userId, newPassword);
  flash.set(req, 'success', 'Password updated.');
  res.redirect('/account#change-password');
}

module.exports = { edit, updateSignature, updateNotificationPreference, updateUiTemplate, updatePassword, generateBackupCodes, forgetComputers };
