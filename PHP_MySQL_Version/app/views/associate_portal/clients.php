<?php
// D-467 (owner 4 Dec 2026, mockup 2 approved): My clients — a clear status per client, the right button on a stuck row,
// and Invite a client / Links and requests / My code on their own tabs, with Copy buttons.
use App\Helpers\Csrf;

$__d = static fn ($v): string => $v ? \App\Helpers\Dates::short(substr((string) $v, 0, 10)) : '—';
$__links = !empty($access['registration_links']);
$__states = [];
foreach ($invitations as $__i) {
    $__states[(int) $__i['id']] = \App\Services\AssociateClientHelp::state($__i); // D-463
}
$__waiting = array_values(array_filter($invitations, static fn (array $i): bool => in_array('resend', $__states[(int) $i['id']]['actions'], true)));
$__soon = array_filter($clients, static fn (array $c): bool => empty($c['first_order_on']) && !empty($c['associate_locked_until']) && (string) $c['associate_locked_until'] <= date('Y-m-d', strtotime('+30 days')));
?>
<div class="page-wide">
  <div class="portal-hello">
    <div><h1>My clients</h1><div class="portal-help">Buyers you introduced to NexaCrest, and where each one stands.</div></div>
    <?php if ($__links && $me['status'] === 'active'): ?><div class="btn-row"><a class="btn btn-sm" href="#invite">Invite a client</a></div><?php endif; ?>
  </div>
  <p class="alert alert-info small" data-buyer-tip><?= htmlspecialchars(\App\Services\AssociateBrands::BUYER_TIP) ?></p> <?php // D-431 ?>

  <?php if (!empty($newLink)): ?>
    <div class="alert alert-success">Your new buyer registration link — copy it and send it to your buyer (valid 30 days, for one registration):
      <div class="copy-row"><code style="user-select:all"><?= htmlspecialchars($newLink) ?></code><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars($newLink) ?>">Copy</button></div></div>
  <?php endif; ?>

  <div class="portal-grid3" data-client-tiles>
    <div class="portal-box portal-tile"><span class="k">Your clients</span><span class="v"><?= count($clients) ?></span><span class="s">once they order, they stay yours while your agreement runs</span></div>
    <?php if ($__links): ?><div class="portal-box portal-tile"><span class="k">Waiting for the buyer</span><span class="v"><?= count($__waiting) ?></span><span class="s">has not confirmed their e-mail yet</span></div><?php endif; ?>
    <div class="portal-box portal-tile"><span class="k">Registration ends soon</span><span class="v"><?= count($__soon) ?></span><span class="s">no order within <?= (int) \App\Services\AssociateService::protectionMonths() ?> months — then you can invite them again</span></div>
  </div>

  <p class="portal-help">Your buyer registers with NexaCrest using your link or your personal code, and confirms that you introduced them.</p>
  <details class="small"><summary>How it works</summary>
    <p class="muted">Your buyer registers with NexaCrest using your buyer registration link or your quotation link (which has your personal code). They fill in their own details and confirm that you introduced them. When we accept the registration, the company is your client, however they contact us later. Once they have placed an order, they stay your client while your agreement runs; if they place no order within <?= (int) \App\Services\AssociateService::protectionMonths() ?> months, the registration ends and you can invite them again. If two people register the same company, the first one finished counts.</p>
  </details>

  <div class="portal-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="clients" aria-selected="true">My clients (<?= count($clients) ?>)<?= $__waiting !== [] ? ' <span class="portal-count">' . count($__waiting) . '</span>' : '' ?></button>
      <?php if ($__links): ?>
      <button type="button" class="tab-btn" data-tab-target="invite" aria-selected="false">Invite a client</button>
      <button type="button" class="tab-btn" data-tab-target="links" aria-selected="false">Links and requests (<?= count($invitations) ?>)</button>
      <button type="button" class="tab-btn" data-tab-target="code" aria-selected="false">My code</button>
      <?php endif; ?>
    </div>
    <div class="portal-tabs-body">

    <div class="tab-panel" id="clients" data-page-tab-panel>
      <?php if ($__waiting !== []): ?>
        <h3 style="margin-top:0">Waiting for the buyer</h3>
        <p class="portal-help">If something is stuck, use the button on its row — you can always ask NexaCrest for help.</p>
        <table class="list portal-stack" data-waiting-buyers>
          <tr><th>Company</th><th>Status</th><th>What you can do</th></tr>
          <?php foreach ($__waiting as $i): $__st = $__states[(int) $i['id']]; ?>
            <tr><td><b><?= htmlspecialchars((string) $i['company_name']) ?></b><div class="portal-help" style="margin:0"><?= htmlspecialchars(trim((string) ($i['country'] ?? ''))) ?><?= !empty($i['country']) ? ' · ' : '' ?><?= $__d($i['created_at']) ?></div></td>
              <td><span class="chip chip-wait">Waiting for the buyer</span><?= $__st['detail'] !== null && $__st['detail'] !== '' ? '<div class="portal-help" style="margin:0">' . htmlspecialchars($__st['detail']) . '</div>' : '' ?></td>
              <td><?php require __DIR__ . '/_client_help_actions.php'; ?></td></tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
      <h3<?= $__waiting === [] ? ' style="margin-top:0"' : '' ?>>Registered clients (<?= count($clients) ?>)</h3>
      <table class="list portal-stack">
        <tr><th>Client</th><th>Country</th><th>How they came to us</th><th>Registered</th><th>Your client</th><?php $__rc = \App\Services\AssociateRateCard::isRateCard($me) && !empty($access['commission']); if ($__rc): // D-450: his rates per client ?><th class="num">First order</th><th class="num">Repeat orders</th><?php endif; ?><?php if (!empty($access['orders'])): // D-263 ?><th>Orders</th><?php endif; ?></tr>
        <?php foreach ($clients as $c): ?>
          <tr><td><b><?= htmlspecialchars((string) $c['company_legal_name']) ?></b></td><td><?= htmlspecialchars((string) ($c['country_of_destination'] ?? '')) ?></td>
            <td><?= htmlspecialchars((string) ($c['came_via'] ?? '')) ?></td><td><?= $__d($c['associate_registered_on']) ?></td><td data-client-status><?php $__cr = \App\Services\AssociateRateCard::isRateCard($me) ? \App\Services\AssociateRateCard::clientRates((int) $c['id'], $me) : null;
              if ($__cr !== null): // D-450: Option 2 — he earns until the date set by his first order
                if ((string) $__cr['status'] === 'removed'): ?><span class="chip chip-grey">No longer your client</span><?php
                elseif (\App\Services\AssociateRateCard::firstOrder($__cr) === null): ?><span class="chip chip-ok">Your client</span><div class="portal-help" style="margin:0">Earns for <?= (int) $__cr['earning_months'] ?> months from the first order</div><?php
                else: ?><span class="chip chip-ok">Your client</span><div class="portal-help" style="margin:0">Earns until <b><?= $__d($__cr['earns_until']) ?></b></div><?php endif;
              elseif (!empty($c['first_order_on'])): // owner 25 Nov 2026: a client with an order stays yours (D-410) ?><span class="chip chip-ok">Your client</span><div class="portal-help" style="margin:0"><b>Yours while your agreement runs</b></div><?php elseif (!empty($c['associate_locked_until'])): ?><span class="chip chip-info">Signed up</span><div class="portal-help" style="margin:0">Ends on <b><?= $__d($c['associate_locked_until']) ?></b> if no order by then</div><?php else: ?>—<?php endif; ?></td>
            <?php if ($__rc): ?><td class="num"><?= $__cr !== null ? htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__cr['first_pct'])) : '—' ?></td><td class="num"><?= $__cr !== null ? htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__cr['repeat_pct'])) : '—' ?></td><?php endif; ?>
            <?php if (!empty($access['orders'])): ?><td><?php if ($c['order_refs'] === []): ?><span class="muted">none yet</span><?php else: foreach ($c['order_refs'] as $__k => $__ref): $__oid = $c['order_ids'][$__k] ?? null; ?><?= $__k > 0 ? '<br>' : '' ?><?= $__oid !== null ? '<a href="/associate/orders/' . (int) $__oid . '">' . htmlspecialchars((string) $__ref) . '</a>' : htmlspecialchars((string) $__ref) ?><?php endforeach; endif; ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        <?php if ($clients === []): ?><tr><td colspan="6" class="muted">No clients yet.<?= $__links && $me['status'] === 'active' ? ' Share your link to get started — see "Invite a client".' : '' ?></td></tr><?php endif; ?>
      </table>
    </div>

    <?php if ($__links): // D-261 ?>
    <div class="tab-panel" id="invite" data-page-tab-panel>
      <?php if ($me['status'] !== 'active'): ?><p class="muted" data-code-not-active>You can invite clients once your account is active<?= $me['status'] === 'invited' ? ' — after we accept your documents and signed agreement. Your personal code and links appear here then.' : '.' ?></p><?php else: ?>
      <div class="portal-grid2" style="grid-template-columns:1fr 1fr;margin-bottom:0">
        <div>
          <h3 style="margin-top:0">For any buyer: share your link</h3>
          <?php if (!empty($me['personal_code'])): ?>
            <p class="portal-help">Send this link by e-mail or WhatsApp. The buyer fills in their company and what they need; they become your client when NexaCrest accepts it.</p>
            <div class="copy-row"><code style="user-select:all"><?= htmlspecialchars((string) $codeLink) ?></code><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $codeLink) ?>">Copy</button></div>
            <div class="copy-row"><code style="user-select:all"><?= htmlspecialchars((string) $me['personal_code']) ?></code><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $me['personal_code']) ?>">Copy code</button></div>
            <p class="portal-help">Give the code or the quotation link to a buyer. When they register with it and confirm your name, they become your client. The code is always yours. Its last letter is a check letter that helps us spot typing mistakes.</p>
          <?php else: ?><p class="portal-help">Choose your personal code first — see "My code".</p><?php endif; ?>
        </div>
        <div>
          <h3 style="margin-top:0">For one buyer: a buyer registration link</h3>
          <p class="portal-help">Type the company and country; we make a link only that buyer can use (valid 30 days, for one registration).</p>
          <form method="post" action="/associate/invitations">
            <?= Csrf::field() ?>
            <label>Company name *<input type="text" name="company_name" required minlength="2" maxlength="255" placeholder="e.g. Rotterdam Stone Trading BV"></label>
            <label>Country *<input type="text" name="country" required maxlength="100" placeholder="e.g. Netherlands"></label>
            <button type="submit" class="btn-sm">Create buyer registration link</button>
          </form>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <div class="tab-panel" id="links" data-page-tab-panel>
      <p class="portal-help">Each entry shows what is happening with your client. If something is stuck, use the buttons — you can always ask NexaCrest for help.</p>
      <table class="list portal-stack">
        <tr><th>Created</th><th>Company</th><th>Type</th><th>Status</th><th>Expires</th><th>What you can do</th></tr>
        <?php foreach ($invitations as $i): $__st = $__states[(int) $i['id']]; ?>
          <tr><td><?= $__d($i['created_at']) ?></td><td><?= htmlspecialchars(trim($i['company_name'] . ($i['country'] ? ' (' . $i['country'] . ')' : ''))) ?></td>
            <td><?= $i['kind'] === 'personal_code' ? 'Personal code' . (!empty($i['code_used']) ? ' ' . htmlspecialchars((string) $i['code_used']) : '') : 'Buyer registration link' ?></td>
            <td data-client-state><b><?= htmlspecialchars($__st['label']) ?></b><?= $__st['detail'] !== null && $__st['detail'] !== '' ? '<br><small class="muted">' . htmlspecialchars($__st['detail']) . '</small>' : '' ?></td><td><?= $__d($i['expires_at']) ?></td>
            <td data-client-help><?php require __DIR__ . '/_client_help_actions.php'; ?></td></tr>
        <?php endforeach; ?>
        <?php if ($invitations === []): ?><tr><td colspan="6" class="muted">None yet.</td></tr><?php endif; ?>
      </table>
    </div>

    <div class="tab-panel" id="code" data-page-tab-panel>
      <?php if ($me['status'] !== 'active'): ?><p class="muted">Your personal code appears here once your account is active.</p><?php else: ?>
      <?php if (!empty($me['personal_code'])): ?>
        <p>Your code: <b style="font-size:1.2em;font-family:monospace"><?= htmlspecialchars((string) $me['personal_code']) ?></b> <button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $me['personal_code']) ?>">Copy</button></p>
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
      <?php endif; ?>
    </div>
    <?php endif; ?>

    </div>
  </div>
</div>
