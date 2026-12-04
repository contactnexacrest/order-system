<?php
// D-467 (owner 4 Dec 2026, mockup 1 approved): Home — To do first, money at a glance, code and link with Copy,
// the clients' orders with a progress bar, and notices meant for him (no lines written for NexaCrest staff).
use App\Services\AssociatePortalView;

[$__chipClass, $__chipText] = AssociatePortalView::statusChip((string) $me['status']);
$__todo = AssociatePortalView::todo($me, $access, $invitations);
$__notices = AssociatePortalView::notices($events, ($_GET['notices'] ?? '') === 'all' ? 100 : 5);
$__moreNotices = ($_GET['notices'] ?? '') !== 'all' && count(AssociatePortalView::notices($events, 6)) > 5;
?>
<div class="page-wide">
  <div class="portal-hello">
    <div><h1>Welcome, <?= htmlspecialchars((string) $me['name']) ?> <span class="chip <?= $__chipClass ?>" data-status-chip><?= htmlspecialchars($__chipText) ?></span></h1>
      <div class="portal-help">Associate no. A<?= sprintf('%04d', (int) $me['id']) ?><?php if (!empty($access['messages'])): ?> · Questions? <a href="/associate/messages">Send NexaCrest a message</a><?php endif; ?></div></div>
    <div class="btn-row">
      <?php if (!empty($access['registration_links']) && $me['status'] === 'active'): ?><a class="btn btn-sm" href="/associate/clients#invite" data-invite-client>Invite a client</a><?php endif; ?>
      <?php if (!empty($access['catalogue'])): ?><a class="btn-sm btn-secondary" href="/associate/catalogue">Check a price</a><?php endif; ?>
    </div>
  </div>
  <p class="alert alert-info small" data-buyer-tip><?= htmlspecialchars(\App\Services\AssociateBrands::BUYER_TIP) ?></p> <?php // D-431 ?>
  <?php if ($me['status'] !== 'active'): ?><div class="alert alert-warning"><?= $me['status'] === 'invited' ? 'Your account becomes active once NexaCrest has accepted your documents and your signed agreement (we send it to you once your documents are accepted). Your personal code and links work from then on; your bank details are needed only before your first payment.' : 'Your account is ' . htmlspecialchars(strtolower(\App\Repositories\AssociateRepository::STATUSES[$me['status']] ?? $me['status'])) . '. Contact your relationship manager.' ?></div><?php endif; ?>

  <?php if (!empty($access['commission'])): // D-261 ?>
  <?php // D-264: the order currency (USD) is the figure an associate sees; rupees only on a fixed line, for an associate in India. ?>
  <?php $__fc = static fn (string $k): string => htmlspecialchars(\App\Repositories\AssociatePortalRepository::fcText($totals['fc'][$k] ?? [])); ?>
  <div class="portal-grid3" data-money-tiles>
    <div class="portal-box portal-tile"><span class="k">Earned in the last <?= (int) $totals['months'] ?> months</span><span class="v"><?= $__fc('earned') ?></span><span class="s">commission on orders the buyer has paid in full</span></div>
    <div class="portal-box portal-tile"><span class="k">Waiting to be paid</span><span class="v"><?= $__fc('waiting') ?></span><span class="s">paid in our monthly payment — <a href="/associate/commission">see when</a></span></div>
    <div class="portal-box portal-tile"><span class="k">Paid in the last <?= (int) $totals['months'] ?> months</span><span class="v"><?= $__fc('paid') ?></span><span class="s">into your bank account<?= $totals['held'] > 0 ? ' · on hold: ' . $__fc('held') : '' ?></span></div>
  </div>
  <?php endif; ?>

  <div class="portal-grid2">
    <div class="portal-box" data-todo>
      <h2>To do<?= $__todo['todo'] !== [] ? ' <span class="portal-count">' . count($__todo['todo']) . '</span>' : '' ?></h2>
      <ul class="todo-list">
        <?php foreach ($__todo['todo'] as $__n => $__t): ?>
          <li><span class="n"><?= $__n + 1 ?></span><span class="t"><b><?= htmlspecialchars($__t['title']) ?></b><span><?= htmlspecialchars($__t['detail']) ?></span></span><a class="btn btn-sm" href="<?= htmlspecialchars($__t['url']) ?>"><?= htmlspecialchars($__t['button']) ?></a></li>
        <?php endforeach; ?>
        <?php foreach ($__todo['done'] as $__t): ?>
          <li><span class="n done">&#10003;</span><span class="t"><b><?= htmlspecialchars($__t['title']) ?></b><span><?= htmlspecialchars($__t['detail']) ?></span></span></li>
        <?php endforeach; ?>
        <?php if ($__todo['todo'] === [] && $__todo['done'] === []): ?><li><span class="t"><span>Nothing to do right now.</span></span></li><?php endif; ?>
      </ul>
      <?php if (($__grace = \App\Services\AssociateKyc::addressGraceNote($me)) !== null): // D-290 ?><p class="small" data-address-grace><?= htmlspecialchars($__grace) ?></p><?php endif; ?>
    </div>
    <?php if (!empty($access['registration_links'])): ?>
    <div class="portal-box" data-invite-box>
      <h2>Invite a client</h2>
      <?php if ($me['status'] !== 'active' || empty($me['personal_code'])): ?>
        <p class="portal-help">You can invite clients once your account is active. Your personal code and quotation link appear here then.</p>
      <?php else: $__link = \App\Controllers\AssociatePortalController::codeLink($me); ?>
        <p class="portal-help">Give a buyer your personal code or your quotation link. When they fill in their details with it, they become your client.</p>
        <b class="small">Your personal code</b>
        <div class="copy-row"><code><?= htmlspecialchars((string) $me['personal_code']) ?></code><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $me['personal_code']) ?>">Copy</button></div>
        <b class="small">Your quotation link</b>
        <div class="copy-row"><code><?= htmlspecialchars((string) $__link) ?></code><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars((string) $__link) ?>">Copy</button></div>
        <div class="btn-row"><a class="btn-sm btn-secondary" href="/associate/clients#invite">Create a link for one buyer</a></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <?php // D-442 (owner 2 Dec 2026): once at the top rate of his ladder, the associate always sees where he stands.
    $__tr = \App\Services\AssociateTopRate::status($me);
    if ($__tr !== null && $__tr['reached']): $__r = static fn (int $i): string => \App\Services\AssociateTopRate::rate($__tr['steps'][$i]['level']); ?>
    <div class="portal-box" data-new-clients>
      <h2>Your rate and new clients</h2>
      <?php if ($__tr['ended_on'] !== null): ?>
        <p>No new client in a year at the lowest step: your agreement ends on <b><?= htmlspecialchars(\App\Helpers\Dates::short($__tr['ended_on'])) ?></b>.</p>
      <?php else: ?>
        <p><?php if (!empty($access['commission'])): ?>Your rate now: <b><?= htmlspecialchars($__r($__tr['band_index'])) ?></b> · <?php endif; ?>New clients this year: <b><?= (int) $__tr['count'] ?> of <?= (int) $__tr['target'] ?></b> — by <b><?= htmlspecialchars(\App\Helpers\Dates::short($__tr['year_end'])) ?></b></p>
        <p class="small muted"><?php if ($__tr['count'] < $__tr['target']): ?>Bring <?= (int) ($__tr['target'] - $__tr['count']) ?> more new client<?= $__tr['target'] - $__tr['count'] === 1 ? '' : 's' ?> by then. <?php endif; ?>A year with fewer new clients moves your rate down one step; a year with none takes it to the lowest step. Reach <?= (int) $__tr['target'] ?> again and it goes back up one step straight away.</p>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php // D-450 (owner 3 Dec 2026, mockup 4): Option 2 — his rates for new clients now; earlier clients keep theirs.
    if (\App\Services\AssociateRateCard::isRateCard($me) && !empty($access['commission']) && ($__p = \App\Services\AssociateRateCard::currentPeriod($me)) !== null): ?>
    <div class="portal-box" data-your-commission>
      <h2>Your commission</h2>
      <p>Your current agreement (<?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['starts_on'])) ?> – <?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['ends_on'])) ?>): <b><?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__p['first_pct'])) ?></b> on a new client's first order, <b><?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__p['repeat_pct'])) ?></b> on his repeat orders, for <b><?= (int) $__p['earning_months'] ?> months</b> from his first order.</p>
      <p class="small muted">Clients you registered under an earlier agreement keep the rates of that agreement until their months end.</p>
    </div>
  <?php endif; ?>

  <?php if (!empty($access['orders'])): // D-261 ?>
  <div class="portal-box">
    <h2>Latest orders of my clients</h2>
    <table class="list portal-stack"><tr><th>Order</th><th>Client</th><th>Where it is now</th><?php if (!empty($access['commission'])): ?><th>Your commission</th><?php endif; ?></tr>
      <?php foreach ($orders as $o): ?><tr><td><a href="/associate/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars((string) $o['order_reference']) ?></a><div class="portal-help" style="margin:0"><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $o['created_at'], 0, 10))) ?></div></td><td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td>
        <td><?= htmlspecialchars((string) $o['stage']) ?><span class="stage-bar" aria-hidden="true"><?php foreach (AssociatePortalView::stageBar(isset($o['current_stage_number']) ? (int) $o['current_stage_number'] : null, (string) $o['status']) as $__s): ?><i class="<?= $__s ?>"></i><?php endforeach; ?></span></td>
        <?php if (!empty($access['commission'])): ?><td><?php require __DIR__ . '/_commission_cell.php'; ?></td><?php endif; ?></tr><?php endforeach; ?>
      <?php if ($orders === []): ?><tr><td colspan="4" class="muted">No orders yet.</td></tr><?php endif; ?>
    </table>
    <div class="btn-row"><a class="btn-sm btn-secondary" href="/associate/orders">All orders</a></div>
  </div>
  <?php endif; ?>

  <div class="portal-box" id="notices">
    <h2>Notices</h2>
    <table class="list portal-stack">
      <?php foreach ($__notices as $e): ?><tr><td class="nowrap portal-help"><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $e['created_at'], 0, 10))) ?></td><td><?= empty($e['read_at']) && (int) $e['is_notice'] === 1 ? '<b>' . htmlspecialchars((string) $e['message']) . '</b>' : htmlspecialchars((string) $e['message']) ?></td></tr><?php endforeach; ?>
      <?php if ($__notices === []): ?><tr><td class="muted">Nothing yet.</td></tr><?php endif; ?>
    </table>
    <?php if ($__moreNotices): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/associate?notices=all#notices">All notices</a></div><?php endif; ?>
  </div>
</div>
