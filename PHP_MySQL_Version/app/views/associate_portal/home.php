<?php $__m = static fn ($v): string => '₹' . \App\Helpers\MoneyFormat::indian((float) $v, 2); ?>
<div class="card page-wide">
  <h1>Welcome, <?= htmlspecialchars((string) $me['name']) ?></h1>
  <p class="alert alert-info small" data-buyer-tip><?= htmlspecialchars(\App\Services\AssociateBrands::BUYER_TIP) ?></p> <?php // D-431 ?>
  <?php // D-442 (owner 2 Dec 2026): once at the top rate of his ladder, the associate always sees where he stands.
    $__tr = \App\Services\AssociateTopRate::status($me);
    if ($__tr !== null && $__tr['reached']): $__r = static fn (int $i): string => \App\Services\AssociateTopRate::rate($__tr['steps'][$i]['level']); ?>
    <div class="card" data-new-clients>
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
    <div class="card" data-your-commission>
      <h2>Your commission</h2>
      <p>Your current agreement (<?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['starts_on'])) ?> – <?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['ends_on'])) ?>): <b><?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__p['first_pct'])) ?></b> on a new client's first order, <b><?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__p['repeat_pct'])) ?></b> on his repeat orders, for <b><?= (int) $__p['earning_months'] ?> months</b> from his first order.</p>
      <p class="small muted">Clients you registered under an earlier agreement keep the rates of that agreement until their months end.</p>
    </div>
  <?php endif; ?>
  <?php if ($me['status'] !== 'active'): ?><div class="alert alert-warning">Your account is <?= htmlspecialchars(strtolower(\App\Repositories\AssociateRepository::STATUSES[$me['status']] ?? $me['status'])) ?>. <?= $me['status'] === 'invited' ? 'It becomes active once NexaCrest has accepted your documents and your signed agreement (we send it to you once your documents are accepted) — see Profile. Your personal code and links work from then on; your bank details are needed only before your first payment.' : 'Contact your relationship manager.' ?></div><?php endif; ?>
  <?php $__kycMissing = \App\Services\AssociateKyc::missing($me); if ($__kycMissing !== [] || empty($me['address'])): ?>
    <?php // Owner decision D-253 / D-252: after the first login the associate completes the profile and the KYC documents. ?>
    <div class="alert alert-warning">Please complete <a href="/associate/profile#kyc">your profile and documents</a><?= $__kycMissing !== [] ? ' — still needed or being checked: ' . htmlspecialchars(implode(', ', $__kycMissing)) : '' ?><?= empty($me['address']) ? ($__kycMissing !== [] ? '; ' : ' — ') . 'your address' : '' ?>. We pay commission once we have accepted your documents.</div>
  <?php endif; ?>
  <?php if (($__grace = \App\Services\AssociateKyc::addressGraceNote($me)) !== null): // D-290 ?><p class="small" data-address-grace><?= htmlspecialchars($__grace) ?></p><?php endif; ?>
  <?php if (!empty($access['commission'])): // D-261 ?>
  <?php // D-264: the order currency (USD) is the figure an associate sees; rupees only on a fixed line, for an associate in India. ?>
  <?php $__fc = static fn (string $k): string => htmlspecialchars(\App\Repositories\AssociatePortalRepository::fcText($totals['fc'][$k] ?? [])); ?>
  <div class="stat-row">
    <div class="stat"><div class="stat-label">Earned in the last <?= (int) $totals['months'] ?> months</div><div class="stat-value"><?= $__fc('earned') ?></div></div>
    <div class="stat"><div class="stat-label">Waiting to be paid</div><div class="stat-value"><?= $__fc('waiting') ?></div></div>
    <div class="stat"><div class="stat-label">Paid in the last <?= (int) $totals['months'] ?> months</div><div class="stat-value"><?= $__fc('paid') ?></div></div>
    <?php if ($totals['held'] > 0): ?><div class="stat"><div class="stat-label">On hold</div><div class="stat-value"><?= $__fc('held') ?></div></div><?php endif; ?>
  </div>
  <?php endif; ?>
  <p><?php if (!empty($access['clients'])): ?>Clients: <b><?= count($clients) ?></b><?php endif; ?><?php if (!empty($access['registration_links'])): ?> · Buyer registration links open: <b><?= count(array_filter($invitations, static fn (array $i): bool => in_array($i['status'], ['created', 'opened', 'registered'], true))) ?></b>
    <?php if (!empty($me['personal_code'])): ?> · Your personal code: <b><?= htmlspecialchars((string) $me['personal_code']) ?></b><?php endif; ?><?php endif; ?></p>
  <?php if (!empty($access['registration_links'])): ?><p><a class="btn-sm btn-secondary" href="/associate/clients" data-invite-client>Invite a client</a></p><?php endif; ?>

  <?php if (!empty($access['orders'])): // D-261 ?>
  <h2>Latest orders</h2>
  <table class="list"><tr><th>Order</th><th>Client</th><th>Stage</th><?php if (!empty($access['commission'])): ?><th>Your commission</th><?php endif; ?></tr>
    <?php foreach ($orders as $o): ?><tr><td><a href="/associate/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars((string) $o['order_reference']) ?></a></td><td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td><td><?= htmlspecialchars((string) $o['stage']) ?></td><?php if (!empty($access['commission'])): ?><td><?php require __DIR__ . '/_commission_cell.php'; ?></td><?php endif; ?></tr><?php endforeach; ?>
    <?php if ($orders === []): ?><tr><td colspan="4" class="muted">No orders yet.</td></tr><?php endif; ?>
  </table>
  <?php endif; ?>

  <h2>Notices</h2>
  <table class="list">
    <?php foreach ($events as $e): ?><tr><td style="white-space:nowrap"><?= htmlspecialchars(\App\Helpers\Dates::short(substr((string) $e['created_at'], 0, 10))) ?></td><td><?= empty($e['read_at']) && (int) $e['is_notice'] === 1 ? '<b>' . htmlspecialchars((string) $e['message']) . '</b>' : htmlspecialchars((string) $e['message']) ?></td></tr><?php endforeach; ?>
    <?php if ($events === []): ?><tr><td class="muted">Nothing yet.</td></tr><?php endif; ?>
  </table>
</div>
