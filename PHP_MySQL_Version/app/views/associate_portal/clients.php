<?php
use App\Helpers\Csrf;
use App\Repositories\AssociateInvitationRepository;

$__d = static fn ($v): string => $v ? \App\Helpers\Dates::short(substr((string) $v, 0, 10)) : '—';
$__codeChosen = false;
?>
<div class="card page-wide">
  <h1>My clients</h1>
  <p class="alert alert-info small" data-buyer-tip><?= htmlspecialchars(\App\Services\AssociateBrands::BUYER_TIP) ?></p> <?php // D-431 ?>
  <p class="muted">Your buyer registers with NexaCrest using your buyer registration link or your quotation link (which has your personal code). They fill in their own details and confirm that you introduced them. When we accept the registration, the company is your client, however they contact us later. Once they have placed an order, they stay your client while your agreement runs; if they place no order within <?= (int) \App\Services\AssociateService::protectionMonths() ?> months, the registration ends and you can invite them again. If two people register the same company, the first one finished counts.</p>

  <?php if (!empty($newLink)): ?>
    <div class="alert alert-success">Your new buyer registration link — copy it and send it to your buyer (valid 30 days, for one registration):<br><code style="user-select:all"><?= htmlspecialchars($newLink) ?></code></div>
  <?php endif; ?>

  <?php if (!empty($access['registration_links'])): // D-261 ?>
  <div class="section">
    <h2>Invite a client</h2>
    <?php if ($me['status'] !== 'active'): ?><p class="muted" data-code-not-active>You can invite clients once your account is active<?= $me['status'] === 'invited' ? ' — after we accept your documents and signed agreement. Your personal code and links appear here then.' : '.' ?></p><?php else: ?>
    <div class="field-grid">
      <div>
        <h3>Buyer registration link — for one buyer</h3>
        <form method="post" action="/associate/invitations">
          <?= Csrf::field() ?>
          <label>Company name *<input type="text" name="company_name" required minlength="2" maxlength="255" placeholder="e.g. Rotterdam Stone Trading BV"></label>
          <label>Country *<input type="text" name="country" required maxlength="100" placeholder="e.g. Netherlands"></label>
          <button type="submit" class="btn-sm">Create buyer registration link</button>
        </form>
      </div>
      <div id="code">
        <h3>Your personal code and quotation link — for any buyer</h3>
        <?php if (!empty($me['personal_code'])): ?>
          <p>Code: <b style="font-size:1.2em;font-family:monospace"><?= htmlspecialchars((string) $me['personal_code']) ?></b><br>
            Quotation link (with your code): <code style="user-select:all"><?= htmlspecialchars((string) $codeLink) ?></code></p>
          <p class="muted small">Give the code or the quotation link to a buyer. When they register with it and confirm your name, they become your client. The code is always yours. Its last letter is a check letter that helps us spot typing mistakes.</p>
        <?php endif; ?>
        <?php // Owner decision D-254 (A5): change the code like a captcha refresh; old codes keep bringing buyers to you. ?>
        <details<?= !empty($proposal) ? ' open' : '' ?>><summary><?= empty($me['personal_code']) ? 'Choose my code' : 'Change my code' ?></summary>
          <form method="post" action="/associate/code/propose" class="inline-form">
            <?= Csrf::field() ?>
            <label>Your word for the code (3 to 12 letters or numbers) *<input type="text" name="readable" required minlength="3" maxlength="12" pattern="[A-Za-z0-9 ]{3,12}" value="<?= htmlspecialchars((string) ($proposal['readable'] ?? '')) ?>" placeholder="e.g. DEMOEXIM"></label>
            <button type="submit" class="btn-sm btn-secondary" title="Shows a different ending for your code">&#10227; Show another ending</button>
          </form>
          <?php if (!empty($proposal)): ?>
            <p>Proposed code: <b style="font-size:1.2em;font-family:monospace"><?= htmlspecialchars((string) $proposal['code']) ?></b></p>
            <form method="post" action="/associate/code" class="inline-form" data-confirm="Use <?= htmlspecialchars((string) $proposal['code']) ?> as your personal code?">
              <?= Csrf::field() ?>
              <input type="hidden" name="code" value="<?= htmlspecialchars((string) $proposal['code']) ?>">
              <button type="submit" class="btn-sm">Use this code</button>
            </form>
          <?php endif; ?>
          <p class="muted small">You can change it up to <?= (int) $codeChangesPerYear ?> times a year (used: <?= (int) $codeChangesUsed ?>).</p>
          <div class="alert alert-success small">&#10003; Your clients and orders stay yours — they are linked to you, not to the code. Links you already shared keep working: your old codes still bring the buyer to you.</div>
        </details>
        <?php if (!empty($codes)): ?>
          <h3>My codes</h3>
          <table class="list"><tr><th>Code</th><th>From</th><th>To</th><th>Status</th></tr>
            <?php foreach ($codes as $__c): ?><tr><td style="font-family:monospace"><?= htmlspecialchars((string) $__c['code']) ?></td><td><?= $__d($__c['issued_at']) ?></td><td><?= $__d($__c['retired_at']) ?></td>
              <td><?= !empty($__c['blocked_at']) ? 'Blocked by NexaCrest' : ($__c['code'] === ($me['personal_code'] ?? '') ? 'Current' : 'Still accepted (old links)') ?></td></tr><?php endforeach; ?>
          </table>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="section">
    <h2>Registered clients (<?= count($clients) ?>)</h2>
    <table class="list">
      <tr><th>Client</th><th>Country</th><th>How they came to us</th><th>Registered</th><th>Your client</th><?php $__rc = \App\Services\AssociateRateCard::isRateCard($me) && !empty($access['commission']); if ($__rc): // D-450: his rates per client ?><th class="num">First order</th><th class="num">Repeat orders</th><?php endif; ?><?php if (!empty($access['orders'])): // D-263 ?><th>Orders</th><?php endif; ?></tr>
      <?php foreach ($clients as $c): ?>
        <tr><td><?= htmlspecialchars((string) $c['company_legal_name']) ?></td><td><?= htmlspecialchars((string) ($c['country_of_destination'] ?? '')) ?></td>
          <td><?= htmlspecialchars((string) ($c['came_via'] ?? '')) ?></td><td><?= $__d($c['associate_registered_on']) ?></td><td data-client-status><?php $__cr = \App\Services\AssociateRateCard::isRateCard($me) ? \App\Services\AssociateRateCard::clientRates((int) $c['id'], $me) : null;
            if ($__cr !== null): // D-450: Option 2 — he earns until the date set by his first order
              if ((string) $__cr['status'] === 'removed'): ?>No longer your client<?php
              elseif (\App\Services\AssociateRateCard::firstOrder($__cr) === null): ?>Earns for <?= (int) $__cr['earning_months'] ?> months from the first order<?php
              else: ?>Earns until <b><?= $__d($__cr['earns_until']) ?></b><?php endif;
            elseif (!empty($c['first_order_on'])): // owner 25 Nov 2026: a client with an order stays yours (D-410) ?><b>Yours while your agreement runs</b><?php elseif (!empty($c['associate_locked_until'])): ?>Signed up — ends on <b><?= $__d($c['associate_locked_until']) ?></b> if no order by then<?php else: ?>—<?php endif; ?></td>
          <?php if ($__rc): ?><td class="num"><?= $__cr !== null ? htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__cr['first_pct'])) : '—' ?></td><td class="num"><?= $__cr !== null ? htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__cr['repeat_pct'])) : '—' ?></td><?php endif; ?>
          <?php if (!empty($access['orders'])): ?><td><?= $c['order_refs'] !== [] ? htmlspecialchars(implode(', ', $c['order_refs'])) : '<span class="muted">none yet</span>' ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      <?php if ($clients === []): ?><tr><td colspan="6" class="muted">No clients yet.</td></tr><?php endif; ?>
    </table>
  </div>

  <?php if (!empty($access['registration_links'])): // D-261 ?>
  <div class="section">
    <h2 id="links">My buyer registration links and codes used</h2>
    <p class="muted small">Each entry shows what is happening with your client. If something is stuck, use the buttons — you can always ask NexaCrest for help.</p>
    <table class="list">
      <tr><th>Created</th><th>Company</th><th>Type</th><th>Status</th><th>Expires</th><th>What you can do</th></tr>
      <?php foreach ($invitations as $i): ?>
        <tr><td><?= $__d($i['created_at']) ?></td><td><?= htmlspecialchars(trim($i['company_name'] . ($i['country'] ? ' (' . $i['country'] . ')' : ''))) ?></td>
          <td><?= $i['kind'] === 'personal_code' ? 'Personal code' . (!empty($i['code_used']) ? ' ' . htmlspecialchars((string) $i['code_used']) : '') : 'Buyer registration link' ?></td>
          <?php $__st = \App\Services\AssociateClientHelp::state($i); /* D-463 */ ?>
          <td data-client-state><b><?= htmlspecialchars($__st['label']) ?></b><?= $__st['detail'] !== null && $__st['detail'] !== '' ? '<br><small class="muted">' . htmlspecialchars($__st['detail']) . '</small>' : '' ?></td><td><?= $__d($i['expires_at']) ?></td>
          <td data-client-help>
            <?php if (AssociateInvitationRepository::isUsable($i) && $i['kind'] === 'client_link'): ?><form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/cancel" data-confirm="Cancel this link?" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Cancel link</button></form><?php endif; ?>
            <?php if (in_array('resend', $__st['actions'], true)): ?><form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/resend-confirmation" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Resend confirmation e-mail</button></form><?php endif; ?>
            <?php if (in_array('new_link', $__st['actions'], true)): ?><form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/new-link" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Send a new link</button></form><?php endif; ?>
            <?php if (in_array('email', $__st['actions'], true)): ?><details><summary class="small">Correct the buyer's e-mail</summary>
              <form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/buyer-email" class="inline-form"><?= Csrf::field() ?>
                <input type="email" name="email" required maxlength="190" placeholder="e.g. purchase@buyer-company.com" aria-label="The buyer's correct e-mail">
                <button type="submit" class="btn-sm btn-secondary">Save and send</button></form></details><?php endif; ?>
            <details><summary class="small">Ask NexaCrest about this client</summary>
              <form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/ask"><?= Csrf::field() ?>
                <select name="reason" required aria-label="What you need"><option value="">Choose…</option><?php foreach (\App\Services\AssociateClientHelp::ASK_REASONS as $__rk => $__rl): ?><option value="<?= $__rk ?>"><?= htmlspecialchars($__rl) ?></option><?php endforeach; ?></select>
                <textarea name="note" maxlength="1000" rows="2" placeholder="Optional — e.g. the buyer says he did not get our e-mail" aria-label="Your note to NexaCrest (optional)"></textarea>
                <button type="submit" class="btn-sm">Send to NexaCrest</button></form></details>
          </td></tr>
      <?php endforeach; ?>
      <?php if ($invitations === []): ?><tr><td colspan="6" class="muted">None yet.</td></tr><?php endif; ?>
    </table>
  </div>
  <?php endif; ?>
</div>
