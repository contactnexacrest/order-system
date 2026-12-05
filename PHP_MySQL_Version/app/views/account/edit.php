<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): full page width, D-472 tabs (Signature · Notifications ·
   Screen look · Security), navy Save buttons; every save comes back to its tab. Node twin: views/account/edit.njk. */ ?>
<div class="card page-wide" data-page-tabs data-account-tabs>
  <h1>My account</h1>
  <p class="muted"><?= htmlspecialchars($user['name']) ?> &middot; <?= htmlspecialchars($user['email']) ?></p>

  <div class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="account-signature" aria-selected="true">Signature</button>
    <button type="button" class="tab-btn" data-tab-target="account-notifications" aria-selected="false">Notifications</button>
    <button type="button" class="tab-btn" data-tab-target="account-look" aria-selected="false">Screen look</button>
    <button type="button" class="tab-btn" data-tab-target="account-security" aria-selected="false">Security</button>
  </div>

  <div class="tab-panel" id="account-signature" data-page-tab-panel role="tabpanel">
    <h2>E-mail signature</h2>
    <p class="muted">Added to every e-mail you send through the app — document sends, order updates and the rest. Leave it blank to use your name and title.</p>
    <form method="post" action="/account/signature">
      <?= Csrf::field() ?>
      <label>Signature<textarea name="email_signature" rows="6" placeholder="Regards,&#10;Export Executive&#10;NexaCrest International&#10;+91-0000000000"><?= htmlspecialchars($user['email_signature'] ?? '') ?></textarea></label>
      <button type="submit" class="btn-sm">Save signature</button>
    </form>
  </div>

  <div class="tab-panel" id="account-notifications" data-page-tab-panel role="tabpanel">
    <h2>Notifications</h2>
    <p class="muted">Choose whether the app e-mails you your own notifications.</p>
    <details class="small how-it-works" style="margin-bottom:10px">
      <summary>How it works</summary>
      <p class="muted small">The app e-mails a notification for every action logged against orders, clients, documents, payments and more. This setting controls whether you receive a copy of your own. An admin can also set an always-on notification address (Settings › Notifications).</p>
    </details>
    <form method="post" action="/account/notifications">
      <?= Csrf::field() ?>
      <label><input type="checkbox" name="email_action_notifications_enabled" value="1" <?= !empty($user['email_action_notifications_enabled']) ? 'checked' : '' ?>> Email me my notifications — work waiting on me and what clients do on my orders</label>
      <button type="submit" class="btn-sm">Save notification setting</button>
    </form>
  </div>

  <div class="tab-panel" id="account-look" data-page-tab-panel role="tabpanel">
    <h2>Screen look</h2>
    <p class="muted">The screen template you see across the app. "Use company default" follows the company's choice (Admin › Settings), even when it changes later.</p>
    <form method="post" action="/account/ui-template">
      <?= Csrf::field() ?>
      <label>Template
        <select name="ui_template_preference_id">
          <option value="" <?= empty($user['ui_template_preference_id']) ? 'selected' : '' ?>>Use company default</option>
          <?php foreach ($activeUiTemplates as $t): ?>
            <option value="<?= (int) $t['id'] ?>" <?= (int) ($user['ui_template_preference_id'] ?? 0) === (int) $t['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit" class="btn-sm">Save screen look</button>
    </form>
  </div>

  <div class="tab-panel" id="account-security" data-page-tab-panel role="tabpanel">
  <?php // Owner decision D-283 (11 Nov 2026): "This is my own office computer" — forget them all. ?>
  <div class="section" id="remembered-computers">
    <h2>Remembered computers</h2>
    <p class="small">Computers where you ticked "This is my own office computer" skip the e-mailed login code for <?= (int) \App\Services\RememberBrowserService::days() ?> day(s). Remembered now: <b><?= (int) \App\Services\RememberBrowserService::countFor((int) $user['id']) ?></b>.</p>
    <form method="post" action="/account/forget-computers" data-confirm="Forget all remembered computers? Every computer asks for the login code again at the next login.">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary">Forget all remembered computers</button>
    </form>
  </div>

  <?php if (!empty($backupEligible)): ?>
  <div class="section" id="backup-codes">
    <h2>Emergency backup codes</h2>
    <p class="small">Every login needs a 6-digit code e-mailed to you. If e-mail ever stops working, a backup code lets you sign in instead. Each code works once; using one is recorded and the company-settings holders are told. Keep them somewhere safe and offline.</p>
    <p data-backup-remaining>Backup codes left: <b><?= (int) ($backupRemaining ?? 0) ?></b> of <?= \App\Services\BackupCodeService::COUNT ?></p>
    <form method="post" action="/account/backup-codes" data-confirm="Make a new set of backup codes? The codes you have now will stop working.">
      <?= Csrf::field() ?>
      <label>Current password *
        <input type="password" name="current_password" required placeholder="Your current password">
      </label>
      <button type="submit" class="btn-sm">Make new backup codes</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="section" id="change-password">
    <h2>Change password</h2>
    <form method="post" action="/account/password">
      <?= Csrf::field() ?>
      <label>Current password
        <input type="password" name="current_password" required placeholder="Your current password">
      </label>
      <label>New password
        <input type="password" name="new_password" required placeholder="At least 10 characters">
      </label>
      <label>Confirm new password
        <input type="password" name="confirm_password" required placeholder="Type the new password again">
      </label>
      <button type="submit" class="btn-sm">Update password</button>
    </form>
  </div>
  </div>
</div>
