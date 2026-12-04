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

  <p class="portal-help">Your buyer registers with NexaCrest using the link you created for them, and confirms that you introduced them.</p>
  <details class="small"><summary>How it works</summary>
    <p class="muted">Your buyer registers with NexaCrest using the buyer registration link you created for them. They fill in their own details and confirm that you introduced them. When we accept the registration, the company is your client, however they contact us later. Once they have placed an order, they stay your client while your agreement runs; if they place no order within <?= (int) \App\Services\AssociateService::protectionMonths() ?> months, the registration ends and you can invite them again. If two people register the same company, the first one finished counts.</p>
  </details>

  <div class="portal-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="clients" aria-selected="true">My clients (<?= count($clients) ?>)<?= $__waiting !== [] ? ' <span class="portal-count">' . count($__waiting) . '</span>' : '' ?></button>
      <?php if ($__links): ?>
      <button type="button" class="tab-btn" data-tab-target="invite" aria-selected="false">Invite a client</button>
      <button type="button" class="tab-btn" data-tab-target="links" aria-selected="false">Links and requests (<?= count($invitations) ?>)</button>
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
        <?php if ($clients === []): ?><tr><td colspan="6" class="muted">No clients yet.<?= $__links && $me['status'] === 'active' ? ' Create a link for a buyer to get started — see "Invite a client".' : '' ?></td></tr><?php endif; ?>
      </table>
    </div>

    <?php if ($__links): // D-261 ?>
    <div class="tab-panel" id="invite" data-page-tab-panel>
      <?php if ($me['status'] !== 'active'): ?><p class="muted" data-code-not-active>You can invite clients once your account is active<?= $me['status'] === 'invited' ? ' — after we accept your documents and signed agreement.' : '.' ?></p><?php else: ?>
      <?php // D-479 (owner 4 Dec 2026): a link for each buyer only. D-480 (owner 4 Dec 2026, mockups approved): up to 10 buyers at once, typed or from a CSV; he sends each link himself. ?>
      <h3 style="margin-top:0">Invite clients: a link for each buyer</h3>
      <p class="portal-help">Type each buyer's company and country — up to <?= \App\Controllers\AssociatePortalController::MAX_LINKS_AT_ONCE ?> at once. We make one link per buyer (each works once, for 30 days). Then send each buyer their own link from your e-mail or WhatsApp.</p>
      <?php if ($newLinks !== []): ?>
      <div data-new-links>
        <table class="list invite-rows">
          <tr><th></th><th>Buyer</th><th>Their link</th><th></th></tr>
          <?php foreach ($newLinks as $__n => $__l): ?>
          <tr><td class="n"><?= $__n + 1 ?></td><td><b><?= htmlspecialchars((string) $__l['company']) ?></b><br><span class="portal-help" style="margin:0"><?= htmlspecialchars((string) $__l['country']) ?></span></td>
            <td><code style="user-select:all;word-break:break-all"><?= htmlspecialchars((string) $__l['url']) ?></code></td>
            <td><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $__l['url']) ?>">Copy</button></td></tr>
          <?php endforeach; ?>
        </table>
        <p><button type="button" class="btn-sm" data-copy="<?= htmlspecialchars(implode("\n", array_map(static fn (array $l): string => $l['company'] . ' — ' . $l['url'], $newLinks))) ?>">Copy all</button> <span class="portal-help" style="display:inline">copies one line per buyer: company — link</span></p>
        <p class="portal-help">Send each buyer <b>only their own link</b> — a link works for the company it was made for. They are also listed under <b>Links and requests</b>, where you can see what each buyer has done.</p>
        <h3>Invite more buyers</h3>
      </div>
      <?php endif; ?>
      <form method="post" action="/associate/invitations" data-invite-rows data-max-rows="<?= \App\Controllers\AssociatePortalController::MAX_LINKS_AT_ONCE ?>" data-examples="<?= htmlspecialchars((string) json_encode(\App\Controllers\AssociatePortalController::INVITE_EXAMPLES, JSON_UNESCAPED_UNICODE)) ?>">
        <?= Csrf::field() ?>
        <table class="list invite-rows">
          <tr><th></th><th>Company name *</th><th>Country *</th><th>Buyer e-mail <small class="muted">(optional)</small></th><th></th></tr>
          <?php $__rows = $inviteRows !== [] ? $inviteRows : [[], [], []]; foreach ($__rows as $__n => $__r): $__i = $__n + 1; $__ex = \App\Controllers\AssociatePortalController::INVITE_EXAMPLES[$__n % count(\App\Controllers\AssociatePortalController::INVITE_EXAMPLES)]; ?>
          <tr data-invite-row><td class="n"><?= $__i ?></td>
            <td><input type="text" name="company_name[]" minlength="2" maxlength="255" value="<?= htmlspecialchars((string) ($__r['company'] ?? '')) ?>" placeholder="e.g. <?= htmlspecialchars($__ex[0]) ?>" aria-label="Company name, row <?= $__i ?>"<?= $__i === 1 ? ' required' : '' ?> data-row-pair data-row-pair-message="Enter the company name too."></td>
            <td><input type="text" name="country[]" maxlength="100" value="<?= htmlspecialchars((string) ($__r['country'] ?? '')) ?>" placeholder="e.g. <?= htmlspecialchars($__ex[1]) ?>" aria-label="Country, row <?= $__i ?>"<?= $__i === 1 ? ' required' : '' ?> data-row-pair data-row-pair-message="Enter the country too."></td>
            <td><input type="email" name="buyer_email[]" maxlength="255" value="<?= htmlspecialchars((string) ($__r['email'] ?? '')) ?>" placeholder="e.g. <?= htmlspecialchars($__ex[2]) ?>" aria-label="Buyer e-mail, row <?= $__i ?>" data-row-pair-trigger></td>
            <td><button type="button" class="btn-sm btn-secondary" data-invite-remove title="Remove this row" aria-label="Remove row <?= $__i ?>">&#10005;</button></td></tr>
          <?php endforeach; ?>
        </table>
        <p class="portal-help" data-buyer-email-help>The buyer's e-mail is only for NexaCrest — so we can reach the buyer if you ask us for help. We do not e-mail the buyer, and the buyer still fills in their own details.</p>
        <p><button type="button" class="btn-sm btn-secondary" data-invite-add>+ Add a row</button> <span class="portal-help" style="display:inline" data-invite-count><?= count($__rows) ?> of <?= \App\Controllers\AssociatePortalController::MAX_LINKS_AT_ONCE ?> rows</span></p>
        <details class="small"><summary>Or upload a list (CSV)</summary>
          <p class="portal-help">A CSV file with the columns <b>company</b>, <b>country</b> and, if you have it, <b>email</b> — at most <?= \App\Controllers\AssociatePortalController::MAX_LINKS_AT_ONCE ?> rows. It fills the rows above; check them, then press Create links. <a href="/assets/files/buyer-links-example.csv" download>Download an example file</a></p>
          <label>CSV file<input type="file" accept=".csv,text/csv" data-invite-csv></label>
        </details>
        <p style="margin-top:12px"><button type="submit" class="btn-sm">Create links</button></p>
      </form>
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

    <?php endif; ?>

    </div>
  </div>
</div>
