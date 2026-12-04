<?php use App\Helpers\Csrf; use App\Helpers\Dates; ?>
<?php
// D-471 (owner 4 Dec 2026, mockup buyer-3 approved): company details (read-only — we keep them up to date),
// how to reach us, and a "Password and login" tab with the remembered computers (D-463).
$__c = static fn ($v): string => trim((string) $v) !== '' ? htmlspecialchars((string) $v) : '<span class="portal-help">—</span>';
?>
<div class="page-wide">
  <div class="portal-hello"><div><h1>My account</h1>
    <div class="portal-help">We keep your company details up to date for you. If something is wrong, write to us<?= !empty($company['email']) ? ' at <a href="mailto:' . htmlspecialchars((string) $company['email']) . '">' . htmlspecialchars((string) $company['email']) . '</a>' : '' ?> and we will correct it.</div></div></div>

  <div class="portal-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="company" aria-selected="true">Company details</button>
      <button type="button" class="tab-btn" data-tab-target="login" aria-selected="false">Password and login</button>
    </div>
    <div class="portal-tabs-body">
    <div class="tab-panel" id="company" data-page-tab-panel>
      <div class="portal-grid2">
        <div class="portal-box" data-buyer-company><h2>Your company</h2>
          <table class="kv">
            <tr><th>Company</th><td><?= $__c($client['company_legal_name'] ?? '') ?></td></tr>
            <tr><th>Login e-mail</th><td><?= $__c($client['email'] ?? '') ?></td></tr>
            <tr><th>Contact person</th><td><?= $__c($client['contact_person'] ?? '') ?></td></tr>
            <tr><th>Phone</th><td><?= $__c($client['phone'] ?? '') ?></td></tr>
            <tr><th>Billing address</th><td><?= nl2br($__c($client['billing_address'] ?? '')) ?></td></tr>
            <tr><th>Consignee</th><td><?= $__c(trim((string) ($client['consignee_name'] ?? '') . ((string) ($client['consignee_address'] ?? '') !== '' ? ', ' . $client['consignee_address'] : ''), ', ')) ?></td></tr>
            <tr><th>VAT / EORI / tax no.</th><td><?= $__c($client['vat_eori_tax_no'] ?? '') ?></td></tr>
            <tr><th>Country of destination</th><td><?= $__c($client['country_of_destination'] ?? '') ?></td></tr>
          </table></div>
        <div class="portal-box" data-buyer-contact><h2>Contact NexaCrest</h2>
          <table class="kv">
            <tr><th>E-mail</th><td><?= !empty($company['email']) ? '<a href="mailto:' . htmlspecialchars((string) $company['email']) . '">' . htmlspecialchars((string) $company['email']) . '</a>' : '—' ?></td></tr>
            <tr><th>Phone</th><td><?= $__c($company['phone'] ?? '') ?></td></tr>
          </table>
          <p class="portal-help">About an order? Send us a message on that order — the team working on it reads it.</p></div>
      </div>
    </div>
    <div class="tab-panel" id="login" data-page-tab-panel>
      <div class="portal-grid2">
        <div class="portal-box"><h2>Change password</h2>
          <form method="post" action="/client/account/password">
            <?= Csrf::field() ?>
            <label>Current password *<input type="password" name="current_password" required placeholder="Your current password"></label>
            <label>New password *<input type="password" name="new_password" required minlength="10" placeholder="At least 10 characters"></label>
            <label>Re-enter the new password *<input type="password" name="confirm_password" required placeholder="Type the new password again"></label>
            <button type="submit">Update Password</button>
          </form></div>
        <div class="portal-box" data-buyer-devices><h2>Login code</h2>
          <p class="portal-help">At each login we e-mail you a 6-digit code.<?= $rememberDays > 0 ? ' On a computer you tick as your own, we do not ask for it again for ' . (int) $rememberDays . ' days.' : '' ?></p>
          <?php if ((int) $devices['n'] > 0): ?>
            <p>Remembered computers: <b><?= (int) $devices['n'] ?></b><?= !empty($devices['last_used']) ? ' · last used ' . htmlspecialchars(Dates::short(substr((string) $devices['last_used'], 0, 10))) : '' ?></p>
            <form method="post" action="/client/account/forget-devices"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Forget all remembered computers</button></form>
          <?php else: ?>
            <p class="portal-help">No computer is remembered: we ask for the code at every login.</p>
          <?php endif; ?></div>
      </div>
    </div>
    </div>
  </div>
</div>
