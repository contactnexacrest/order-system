<?php
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Repositories\AssociateBankRepository;
use App\Repositories\AssociateDocumentRepository;
use App\Repositories\AssociateRepository;

$id = (int) $a['id'];
$full = $canManage || $canBank;
$__pct = static fn ($r): string => rtrim(rtrim(number_format((float) $r, 2), '0'), '.') . '%';
$__money = static fn ($v): string => number_format((float) $v, 2);
$__d = static fn ($v): string => $v ? Dates::short(substr((string) $v, 0, 10)) : '—';
$__sourceLabel = ['link' => 'buyer registration link', 'code' => 'personal code', 'staff' => 'linked by NexaCrest', 'md_change' => 'changed by the MD / ED'];
?>
<div class="card page-wide">
  <div class="page-header-row sticky-actions" data-testid="associate-actions"><?php // D-320 (point 26): name and main buttons stay at the top while scrolling ?>
    <div>
      <h1><?= htmlspecialchars((string) $a['name']) ?> <small class="muted" data-associate-no title="Associate number (D-410) — used on payment advices">A<?= sprintf('%04d', (int) $a['id']) ?></small> <?php $__st = (string) $a['status']; require __DIR__ . '/_status_badge.php'; ?></h1>
      <p class="muted" style="margin:0"><?= $a['based_in'] === 'india' ? 'India' : htmlspecialchars('Abroad' . ($a['country'] ? ' — ' . $a['country'] : '')) ?>
        · paid in <?= htmlspecialchars((string) $a['currency_code']) ?><?php if (!empty($a['personal_code'])): ?> · personal code <b><?= htmlspecialchars((string) $a['personal_code']) ?></b><?php endif; ?>
        <?php if (!empty($a['status_reason'])): ?> · <?= htmlspecialchars((string) $a['status_reason']) ?><?php endif; ?></p>
    </div>
    <div class="btn-row" style="margin-top:0">
      <a class="btn-sm btn-secondary" href="/associates">All associates</a>
      <?php if ($canManage): ?><a class="btn-sm btn-secondary" href="/associates/<?= $id ?>/edit" data-edit-associate>Edit details</a> <a class="btn-sm btn-secondary" href="/associates/<?= $id ?>/view-as">View their portal (read-only)</a><?php endif; ?><?php if ($canManage): ?> <a class="btn-sm btn-secondary" href="#change-status">Change status</a><?php endif; ?><?php /* D-255 */ $__pu = \App\Services\AuthService::currentUser(); if ($__pu !== null && \App\Services\PermissionService::can((int) $__pu['id'], $__pu['role_id'] !== null ? (int) $__pu['role_id'] : null, 'manage_pricing')): ?> <a class="btn-sm btn-secondary" href="/associates/<?= $id ?>/price-access">Price access</a><?php endif; ?>
    </div>
  </div>

  <?php // D-468 (owner 4 Dec 2026, mockups 2026-12-04-associate-page): next step, five key facts, "Waiting for you", tabs.
    $__sv = $full ? \App\Services\AssociateStaffView::summary($a, $kyc, $documents, $banks, $usableBank ?? null, $clients, $orders, $messages) : null; ?>
  <?php if ($__sv !== null && $canManage && $__sv['next'] !== []): ?>
  <div class="staff-next" data-next-step><b>Next step to make him Active:</b>
    <?php foreach ($__sv['next'] as $__n): ?><span class="staff-next-item"><?= $__n['ok'] ? '<span class="ok">&#10003;</span>' : '<span class="no">&#10007;</span>' ?> <?= htmlspecialchars($__n['label']) ?><?php if ($__n['action'] !== null): ?> — <?php if (in_array($__n['action'], \App\Services\AssociateStaffView::STAFF_ACTIONS, true)): ?><a href="#<?= htmlspecialchars($__n['tab']) ?>"><?= htmlspecialchars($__n['action']) ?></a><?php else: ?><span class="muted"><?= htmlspecialchars($__n['action']) ?></span><?php endif; ?><?php endif; ?></span><?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php if ($__sv !== null): ?>
  <div class="staff-facts" data-key-facts>
    <?php foreach ($__sv['facts'] as $__f): ?><a class="staff-fact<?= !empty($__f['alert']) ? ' is-alert' : '' ?>" href="#<?= htmlspecialchars($__f['tab']) ?>"><span class="k"><?= htmlspecialchars($__f['k']) ?></span><span class="v"><?= htmlspecialchars($__f['v']) ?></span><span class="s"><?= htmlspecialchars($__f['s']) ?></span></a><?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="portal-tabs staff-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <?php if ($canManage): ?><button type="button" class="tab-btn" data-tab-target="tab-overview" aria-selected="true">Overview</button><?php endif; ?>
      <?php if ($full): ?><button type="button" class="tab-btn" data-tab-target="tab-kyc" aria-selected="false">KYC &amp; documents<?= $__sv !== null && $__sv['counts']['kyc'] > 0 ? ' <span class="portal-count">' . (int) $__sv['counts']['kyc'] . '</span>' : '' ?></button><?php endif; ?>
      <button type="button" class="tab-btn" data-tab-target="tab-commission" aria-selected="false">Commission &amp; agreement<?= $__sv !== null && ($__sv['counts']['commission'] ?? 0) > 0 ? ' <span class="portal-count">1</span>' : '' ?></button>
      <button type="button" class="tab-btn" data-tab-target="tab-clients" aria-selected="false">Clients &amp; links</button>
      <?php if ($full && $canManage): ?><button type="button" class="tab-btn" data-tab-target="tab-orders" aria-selected="false">Orders &amp; payouts</button><?php endif; ?>
      <?php if ($full): ?><button type="button" class="tab-btn" data-tab-target="tab-bank" aria-selected="false">Bank<?= $__sv !== null && $__sv['counts']['bank'] > 0 ? ' <span class="portal-count">' . (int) $__sv['counts']['bank'] . '</span>' : '' ?></button><?php endif; ?>
      <?php if ($canManage): ?><button type="button" class="tab-btn" data-tab-target="tab-portal" aria-selected="false">Portal &amp; access</button><?php endif; ?>
      <?php if ($full && $canManage): ?><button type="button" class="tab-btn" data-tab-target="tab-history" aria-selected="false">Messages &amp; history<?= $__sv !== null && $__sv['counts']['history'] > 0 ? ' <span class="portal-count">' . (int) $__sv['counts']['history'] . '</span>' : '' ?></button><?php endif; ?>
    </div>
    <div class="portal-tabs-body">

  <?php if ($canManage): ?>
  <div class="tab-panel" id="tab-overview" data-page-tab-panel>
  <div class="staff-overview">
  <div class="section" id="profile">
    <h2>Profile and agreement</h2>
    <table class="kv">
      <?php $__brand = \App\Services\AssociateBrands::forAssociate($a); // D-431 ?>
      <tr data-associate-brand><th>Brand</th><td><?= $__brand !== null ? '<strong>' . htmlspecialchars((string) $__brand['name']) . '</strong> <span class="muted small">— ' . htmlspecialchars((string) $__brand['tagline']) . '</span>' : 'NexaCrest <span class="muted small">(no brand)</span>' ?>
        <?php if (!empty($canBrand)): $__brands = \App\Repositories\AssociateBrandRepository::usable(); if ($__brands !== [] || $__brand !== null): ?>
        <details class="inline-details"><summary class="btn-sm btn-secondary" data-change-brand>Change brand</summary>
          <form method="post" action="/associates/<?= $id ?>/brand" class="inline-form" data-brand-change>
            <?= Csrf::field() ?>
            <label>Brand <select name="brand_id"><option value="">NexaCrest (no brand)</option>
              <?php foreach ($__brands as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= $__brand !== null && (int) $__brand['id'] === (int) $__b['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $__b['name']) ?></option><?php endforeach; ?>
            </select></label>
            <label>Reason <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="At least 10 characters — say why"></label>
            <button type="submit" class="btn-sm">Change brand</button>
          </form>
        </details>
        <?php endif; endif; ?></td></tr>
      <tr><th>E-mail / phone</th><td><?= htmlspecialchars((string) ($a['email'] ?? '—')) ?> · <?= htmlspecialchars((string) ($a['phone'] ?? '—')) ?></td></tr>
      <tr><th>PAN / GSTIN / tax ID</th><td><?= htmlspecialchars(implode(' · ', array_filter([(string) $a['pan'], (string) $a['gstin'], (string) $a['tax_id']])) ?: '—') ?></td></tr>
      <tr><th>Address</th><td><?= nl2br(htmlspecialchars((string) ($a['address'] ?? '—'))) ?></td></tr>
      <tr><th>Reports to</th><td><?= htmlspecialchars((string) ($rm['name'] ?? '—')) ?></td></tr>
      <tr><th>GST on commission</th><td><?= trim((string) ($a['gstin'] ?? '')) !== '' ? 'GST-registered — GST ' . htmlspecialchars(rtrim(rtrim(number_format((float) $commissionSettings['gst_pct'], 2), '0'), '.')) . '% is added on top of each commission once their tax invoice is on file' : 'Not GST-registered — no GST on commission' ?></td></tr>
      <tr><th>Agreement</th><td><?php if (empty($a['agreement_signed_on'])): // D-465 ?>Not signed yet<?php else: ?>Signed <?= $__d($a['agreement_signed_on']) ?>, ends <?= $__d($a['agreement_ends_on']) ?><?php endif; ?><?php if (!empty($a['agreement_file_id'])): ?> · <a href="/associates/<?= $id ?>/agreement" class="small">Signed copy</a><?php endif; ?>
        <?php if (!empty($canPricing) && $canManage): // QA R11-N07: the page needs both; D-445: the Agreement / Addendum filled with this associate's details and commission terms ?>
          <br><a class="btn-sm btn-secondary" href="#generate-agreement" data-agreement-filled>Generate agreement</a>
        <?php endif; ?></td></tr>
      <tr><th>Commission</th><td>
        <?php if ((int) $a['no_commission'] === 1): ?><b>No commission</b> (introductions only)<?php else: ?>
          On the FOB value of the goods, line by line, at the level fixed on each order when its Proforma Invoice is issued; earned once the buyer has paid in full,
          due <?= (int) $commissionSettings['due_days'] ?> days later and paid in the payout run (<?= htmlspecialchars(\App\Services\AssociateCommission::runLabel($commissionSettings)) ?>).
        <?php endif; ?></td></tr>
      <?php // D-291 / D-292 (11 Nov 2026): the rule, level and progress are in the Commission section below. ?>
    </table>
    <form method="post" action="/associates/<?= $id ?>/status" class="inline-form" id="change-status">
      <?= Csrf::field() ?>
      <label>Change status <select name="status" required><option value="">Choose…</option>
        <?php foreach (AssociateRepository::STATUSES as $k => $l): if ($k === 'inactive' || $k === $a['status']) { continue; } ?><option value="<?= $k ?>"><?= htmlspecialchars($l) ?></option><?php endforeach; ?>
      </select></label>
      <label>Reason <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="At least 10 characters — say why"></label>
      <button type="submit" class="btn-sm">Change status</button>
    </form>
  </div>
    <div class="portal-box" data-waiting-for-you>
      <h2>Waiting for you</h2>
      <?php if ($__sv !== null && $__sv['waiting'] !== []): ?>
        <table class="list"><?php foreach ($__sv['waiting'] as $__w): ?><tr><td><?= htmlspecialchars($__w['text']) ?></td><td class="num"><a class="btn-sm btn-secondary" href="#<?= htmlspecialchars($__w['tab']) ?>"><?= htmlspecialchars($__w['button']) ?></a></td></tr><?php endforeach; ?></table>
      <?php else: ?><p class="muted small">Nothing is waiting for you on this associate.</p><?php endif; ?>
    </div>
  </div>
  </div>
  <?php endif; ?>
  <?php if ($full): ?>
  <div class="tab-panel" id="tab-kyc" data-page-tab-panel>
  <div class="section" id="documents">
    <h2>KYC and documents</h2>
    <?php // Owner decision D-252 (A3): the KYC checklist; commission cannot be marked paid until every item is accepted. ?>
    <div class="table-scroll"><table class="list"><tr><th>KYC item</th><th>Status</th><th>Document</th></tr>
      <?php foreach ($kyc as $__i): ?>
        <tr><td><?= htmlspecialchars($__i['label']) ?></td>
          <td><span class="badge <?= ['accepted' => 'badge-success', 'rejected' => 'badge-danger', 'pending' => 'badge-warning'][$__i['status']] ?? '' ?>"><?= htmlspecialchars($__i['status_label'] ?? \App\Services\AssociateKyc::STATUS_LABELS[$__i['status']]) ?></span></td>
          <td><?= $__i['key'] === 'video' ? ($__i['video'] !== null ? 'Seen on ' . $__d($__i['video']['on']) . ($__i['video']['by'] !== null ? ' by ' . htmlspecialchars((string) (\App\Repositories\UserRepository::findById($__i['video']['by'])['name'] ?? '')) : '') . ($__i['video']['note'] !== '' ? ' — ' . htmlspecialchars($__i['video']['note']) : '') : ($__i['doc'] !== null ? 'Recorded video uploaded on ' . $__d($__i['doc']['created_at']) . (!empty($__i['doc']['reference']) ? ' · ' . htmlspecialchars((string) $__i['doc']['reference']) : '') . ($__i['status'] === 'pending' ? ' — check it in the list below: ' . htmlspecialchars(implode('; ', \App\Services\AssociateKyc::VIDEO_STAFF_CHECKS)) . '.' : '') : '—')) : ($__i['doc'] !== null ? htmlspecialchars(AssociateDocumentRepository::KINDS[$__i['doc']['kind']] ?? $__i['doc']['kind']) . (!empty($__i['doc']['id_doc_type']) ? ' — ' . htmlspecialchars(\App\Services\AssociateKyc::ID_DOC_TYPES[$__i['doc']['id_doc_type']] ?? (string) $__i['doc']['id_doc_type']) : '') . (!empty($__i['doc']['reference']) ? ' · ' . htmlspecialchars((string) $__i['doc']['reference']) : '') : ($__i['by_nexacrest'] ? 'Agreement on the associate record' : '—')) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php $__missing = array_filter($kyc, static fn (array $i): bool => $i['status'] !== 'accepted'); ?>
    <p class="<?= $__missing === [] ? 'muted' : 'review-banner bad' ?> small"><?= $__missing === [] ? 'KYC complete — set his commission, generate the agreement and press "Make available to him" (Commission & agreement).' : 'KYC not complete — the agreement can be sent to his portal, and commission paid, only once every item is accepted.' ?></p>
    <?php $__ag = \App\Services\AssociateKyc::agreementStatus($a, $documents); // D-459: the signed agreement comes after KYC ?>
    <p class="small" data-agreement-status><b>Signed agreement:</b> <?= htmlspecialchars(['accepted' => 'Signed by both parties', 'pending' => 'Signed by him — sign it for NexaCrest and upload the copy signed by both (Commission & agreement)', 'rejected' => 'Signed copy rejected — waiting for a new one', 'to_sign' => 'Sent to his portal' . ($__ag['sent'] !== null ? ' (' . $__ag['sent']['agreement_no'] . ', ' . \App\Helpers\Dates::short(substr((string) $__ag['sent']['sent_to_portal_at'], 0, 10)) . ')' : '') . ' — waiting for his signed copy', 'not_sent' => 'Not sent yet'][$__ag['status']]) ?>.
      <?php if ($a['status'] === 'invited'): $__wait = \App\Services\AssociateKyc::missingForActive($a); ?><br><?= $__wait === [] ? 'Everything is in — he becomes Active.' : 'He becomes Active by himself once these are done: ' . htmlspecialchars(implode(', ', $__wait)) . '.' ?><?php endif; ?></p>
    <?php if (($__grace = \App\Services\AssociateKyc::addressGraceNote($a)) !== null): // D-290: 60 days for an associate accepted before 11 Nov 2026 ?><p class="small" data-address-grace><?= htmlspecialchars($__grace) ?></p><?php endif; ?>
    <?php if (($__vgrace = \App\Services\AssociateKyc::videoGraceNote($a)) !== null): // D-417 ?><p class="small" data-video-grace><?= htmlspecialchars($__vgrace) ?></p><?php endif; ?>
    <?php if ($canManage): // D-417: staff record the live video KYC ?>
    <form method="post" action="/associates/<?= $id ?>/video-kyc" class="inline-form" enctype="multipart/form-data" data-video-kyc-form>
      <?= Csrf::field() ?>
      <label class="small">Live video KYC seen on <input type="date" name="seen_on" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
      <input type="text" name="note" required minlength="10" maxlength="300" placeholder="e.g. Passport and electricity bill shown clearly; name and address match" aria-label="What was seen on the call" style="width:28em;max-width:100%">
      <label class="small">Recording or screenshots (optional)<input type="file" name="video_file" accept=".mp4,.mov,.webm,.3gp,.jpg,.jpeg,.png,.pdf"></label>
      <button type="submit" class="btn-sm btn-secondary"><?= !empty($a['video_kyc_at']) ? 'Record again' : 'Record video KYC' ?></button>
    </form>
    <p class="muted small">The associate normally records the video himself and uploads it in his portal (it appears below as "Video KYC (recorded video)", from Associate — accept or reject it there; accepting completes this item). Or, instead: a short live video call in which the associate holds up the ID proof and the address proof so that both are clearly readable. Record the date and what was seen. You may add the recording or screenshots of the call (MP4, MOV, WEBM, 3GP, JPG, PNG or PDF, up to 25 MB): it is kept with the KYC documents below; only staff with Manage associates or Manage associate bank can open it, and the associate does not see it.</p>
    <?php endif; ?>
    <p class="muted small">ID proof and address proof are separate items, each checked on its own. The same document (e.g. a passport showing the address) may be uploaded under each; the app names the files "ID proof — name — date" and "Address proof — name — date".</p>
    <div class="table-scroll"><table class="list">
      <tr><th>Added</th><th>Document</th><th>Number / reference</th><th>From</th><th>Status</th><?php if ($canManage): ?><th>Check</th><?php endif; ?></tr>
      <?php foreach ($documents as $d): ?>
        <tr><td><?= $__d($d['created_at']) ?></td><td><a href="/associates/<?= $id ?>/documents/<?= (int) $d['id'] ?>"><?= htmlspecialchars(AssociateDocumentRepository::KINDS[$d['kind']] ?? $d['kind']) ?></a><?= !empty($d['id_doc_type']) ? ' <small class="muted">' . htmlspecialchars(\App\Services\AssociateKyc::ID_DOC_TYPES[$d['id_doc_type']] ?? (string) $d['id_doc_type']) . '</small>' : '' ?></td><td><?= htmlspecialchars((string) ($d['reference'] ?? '')) ?>
          <?php if ($canManage && !in_array((string) $d['kind'], \App\Services\AssociateKyc::REFERENCE_LOCKED_KINDS, true)): // owner 4 Dec 2026: staff correct the number ?>
            <details data-edit-reference><summary class="small"><?= trim((string) ($d['reference'] ?? '')) === '' ? 'Add number' : 'Edit' ?></summary>
              <form method="post" action="/associates/<?= $id ?>/documents/<?= (int) $d['id'] ?>/reference" class="inline-form">
                <?= Csrf::field() ?>
                <?php if ($d['kind'] === 'identity'): ?><select name="id_doc_type" required aria-label="Type of ID document"><option value="">Choose…</option><?php foreach (\App\Services\AssociateKyc::ID_DOC_TYPES as $__t => $__tl): ?><option value="<?= htmlspecialchars($__t) ?>"<?= (string) ($d['id_doc_type'] ?? '') === $__t ? ' selected' : '' ?>><?= htmlspecialchars($__tl) ?></option><?php endforeach; ?></select><?php endif; ?>
                <?php [$__rp, $__rph, $__rt] = \App\Services\AssociateKyc::REFERENCE_RULES[$d['kind']] ?? \App\Services\AssociateKyc::OTHER_RULE; ?>
                <input type="text" name="reference" maxlength="50" value="<?= htmlspecialchars($d['kind'] === 'aadhaar' ? substr((string) ($d['reference'] ?? ''), -4) : (string) ($d['reference'] ?? '')) ?>" pattern="<?= htmlspecialchars($__rp) ?>" title="<?= htmlspecialchars($__rt) ?>" placeholder="<?= htmlspecialchars($__rph) ?>" aria-label="Document number / reference"<?= $d['kind'] === 'identity' ? ' required' : '' ?>>
                <button type="submit" class="btn-sm btn-secondary">Save</button>
              </form></details>
          <?php endif; ?></td><td><?= (int) $d['uploaded_by_associate'] === 1 ? 'Associate' : 'NexaCrest' ?></td>
          <td><?= htmlspecialchars(['accepted' => 'Accepted', 'rejected' => 'Rejected', 'received' => 'Not checked yet'][$d['status']] ?? (string) $d['status']) ?><?php if (!empty($d['reviewed_at'])): ?><br><small class="muted"><?= htmlspecialchars((string) ($d['reviewed_by_name'] ?? '')) ?>, <?= $__d($d['reviewed_at']) ?><?= !empty($d['review_reason']) ? ' — ' . htmlspecialchars((string) $d['review_reason']) : '' ?></small><?php endif; ?></td>
          <?php if ($canManage): ?><td>
            <form method="post" action="/associates/<?= $id ?>/documents/<?= (int) $d['id'] ?>/review" class="inline-form">
              <?= Csrf::field() ?>
              <?php if ($d['kind'] === 'agreement'): // D-475: accepted only by uploading the copy signed by both ?><a class="small" href="#agreement-copies">Sign it and upload the copy signed by both</a> · <?php endif; ?>
              <select name="decision" required aria-label="Accept or reject"><option value="">Choose…</option><?php if ($d['kind'] !== 'agreement'): ?><option value="accept">Accept</option><?php endif; ?><option value="reject"><?= $d['kind'] === 'agreement' ? 'Send back to him' : 'Reject' ?></option></select>
              <input type="text" name="reason" maxlength="300" placeholder="Reason (needed to reject)" aria-label="Reason" data-required-when="decision=reject" data-required-when-message="Say why it is rejected (at least 10 characters) — the associate sees it." minlength="10">
              <button type="submit" class="btn-sm btn-secondary">Save</button>
            </form></td><?php endif; ?></tr>
      <?php endforeach; ?>
      <?php if ($documents === []): ?><tr><td colspan="6" class="muted">None yet.</td></tr><?php endif; ?>
    </table></div>
    <form method="post" action="/associates/<?= $id ?>/documents" enctype="multipart/form-data">
      <?= Csrf::field() ?>
      <div class="field-grid">
        <?php $__docKinds = AssociateDocumentRepository::uploadKinds((string) ($a['based_in'] ?? ''), true); require __DIR__ . '/_doc_upload_fields.php'; ?>
      </div>
      <button type="submit" class="btn-sm">Upload</button>
    </form>
  </div>
  </div>
  <?php endif; ?>
  <div class="tab-panel" id="tab-commission" data-page-tab-panel>
  <?php if ($canManage) { require __DIR__ . '/_agreement_copies.php'; } // D-475 ?>
  <?php require __DIR__ . '/_commission_rule.php'; // D-291 / D-292 ?>
  <?php if (!empty($canPricing) && $canManage): require __DIR__ . '/_generate_agreement.php'; endif; // D-451 ?>
  </div>
  <div class="tab-panel" id="tab-clients" data-page-tab-panel>
  <div class="section" id="clients">
    <h2>Clients introduced (<?= count($clients) ?>)</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Client</th><th>Country</th><th>Registered</th><th>Came via</th><th>Protected until</th><th>Orders</th><?php if ($canChangeLink): ?><th>Change</th><?php endif; ?></tr>
      <?php foreach ($clients as $c): ?>
        <tr>
          <td><a href="/clients/<?= (int) $c['id'] ?>"><?= htmlspecialchars((string) $c['company_legal_name']) ?></a> <small class="muted"><?= htmlspecialchars((string) $c['client_unique_number']) ?></small></td>
          <td><?= htmlspecialchars((string) ($c['country_of_destination'] ?? '')) ?></td>
          <td><?= $__d($c['associate_registered_on']) ?></td>
          <td><?= htmlspecialchars((string) ($c['came_via'] ?? ($__sourceLabel[$c['associate_source'] ?? ''] ?? 'linked earlier'))) ?></td>
          <td><?= $__d($c['associate_locked_until']) ?></td>
          <td><?= $c['order_refs'] !== [] ? htmlspecialchars(implode(', ', $c['order_refs'])) : '<span class="muted">none yet</span>' ?></td>
          <?php if ($canChangeLink): ?><td>
            <form method="post" action="/associates/<?= $id ?>/clients/<?= (int) $c['id'] ?>/unlink" class="inline-form" data-confirm="Change this client's associate? The associate is told at once.">
              <?= Csrf::field() ?>
              <select name="move_to" aria-label="Move to another associate"><option value="">Remove the link</option>
                <?php foreach (AssociateRepository::all() as $o): if ((int) $o['id'] === $id) { continue; } ?><option value="<?= (int) $o['id'] ?>">Move to <?= htmlspecialchars((string) $o['name']) ?></option><?php endforeach; ?>
              </select>
              <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="Reason (shown to the associate)" aria-label="Reason">
              <button type="submit" class="btn-sm btn-secondary">Change</button>
            </form></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if ($clients === []): ?><tr><td colspan="7" class="muted">No clients yet.</td></tr><?php endif; ?>
    </table></div>
    <?php if ($canManage): ?>
      <form method="post" action="/associates/<?= $id ?>/clients" class="inline-form">
        <?= Csrf::field() ?>
        <select name="client_id" required aria-label="Client introduced by <?= htmlspecialchars((string) $a['name']) ?>">
          <option value="">Link a client already on file…</option>
          <?php foreach ($unlinkedClients as $c): ?><option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars($c['company_legal_name'] . ' (' . $c['client_unique_number'] . ')') ?></option><?php endforeach; ?>
        </select>
        <input type="date" name="registered_on" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" aria-label="Introduced on">
        <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="How they introduced the client" aria-label="How they introduced the client">
        <button type="submit" class="btn-sm">Link</button>
      </form>
      <p class="muted small">Normally the buyer registers through the associate's buyer registration link or quotation link (personal code) and confirms the introduction themselves; this is for clients already on file. Once linked, only the MD, the ED and people with "Manage associate rules" can change it.</p>
    <?php endif; ?>
  </div>
  <?php if ($full && $canManage): ?>
  <div class="section" id="invitations">
    <h2>Buyer registration links and codes used</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Created</th><th>For</th><th>Kind</th><th>Status</th><th>Expires</th></tr>
      <?php foreach ($invitations as $i): ?>
        <tr><td><?= $__d($i['created_at']) ?></td><td><?= htmlspecialchars(trim($i['company_name'] . ' ' . ($i['country'] ? '(' . $i['country'] . ')' : ''))) ?></td>
          <td><?= $i['kind'] === 'personal_code' ? 'Personal code' . (!empty($i['code_used']) ? ' ' . htmlspecialchars((string) $i['code_used']) : '') : 'Buyer registration link (one buyer)' ?></td><td><?= htmlspecialchars(\App\Repositories\AssociateInvitationRepository::STATUSES[$i['status']] ?? $i['status']) ?></td><td><?= $__d($i['expires_at']) ?></td></tr>
      <?php endforeach; ?>
      <?php if ($invitations === []): ?><tr><td colspan="5" class="muted">None yet.</td></tr><?php endif; ?>
    </table></div>
  </div>
  <?php endif; ?>
  </div>
  <?php if ($full && $canManage): ?>
  <div class="tab-panel" id="tab-orders" data-page-tab-panel>
  <?php if (!empty($advices)): // D-410 (8): this associate's Commission Payment Advices (one per bank transfer) ?>
  <div class="section" id="payment-advices">
    <h2>Payment advices</h2>
    <div class="table-scroll"><table class="list" data-payment-advices>
      <tr><th>Advice</th><th>Paid on</th><th>Bank reference</th><th class="num">Paid</th><th>Download</th><?php if ($canPricing): ?><th>Correct</th><?php endif; ?></tr>
      <?php foreach ($advices as $__v): ?>
        <tr><td><?= htmlspecialchars((string) $__v['advice_no']) ?><?= (int) $__v['revision'] > 0 ? ' Rev ' . (int) $__v['revision'] . '<br><small class="muted">' . htmlspecialchars((string) $__v['revision_reason']) . '</small>' : '' ?><?= !empty($__v['superseded_at']) ? ' <small class="muted">(superseded)</small>' : '' ?></td>
          <td><?= $__d($__v['paid_on']) ?></td><td><?= htmlspecialchars((string) ($__v['paid_reference'] ?? '—')) ?></td>
          <td class="num"><?= htmlspecialchars(($__v['currency_code'] === 'INR' ? '₹' . \App\Helpers\MoneyFormat::indian((float) $__v['total_paid']) : $__v['currency_code'] . ' ' . number_format((float) $__v['total_paid'], 2))) ?></td>
          <td><a href="/associates/<?= $id ?>/payment-advices/<?= (int) $__v['id'] ?>/pdf">PDF</a> · <a href="/associates/<?= $id ?>/payment-advices/<?= (int) $__v['id'] ?>/docx">Word</a></td>
          <?php if ($canPricing): ?><td><?php if (empty($__v['superseded_at'])): ?>
            <form method="post" action="/associates/<?= $id ?>/payment-advices/<?= (int) $__v['id'] ?>/revise" class="inline-form"><?= \App\Helpers\Csrf::field() ?>
              <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. Bank reference typed wrong" aria-label="Reason for the correction">
              <button type="submit" class="btn-sm btn-secondary">Make Rev</button></form><?php else: ?>—<?php endif; ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
    </table></div>
    <p class="muted small">Made once when the payment is marked paid. A correction makes "Rev 1" with your reason; the earlier advice is kept and marked superseded.</p>
  </div>
  <?php endif; ?>
  <div class="section" id="commission">
    <h2>Orders and commission</h2>
    <div class="table-scroll"><table class="list">
      <tr><th>Order</th><th>Client</th><th>Stage</th><th>FOB value</th><th>Buyer paid in full</th><?php $__ladderCol = $rule !== null && $rule['mode'] !== 'rate_card'; // D-450: Option 2 has no ladder steps ?><?php if ($rule !== null): ?><th>Level</th><?php endif; ?><?php if ($__ladderCol): ?><th>Ladder step <span class="help" title="Which ladder step this order is (D-410). Orders of the same client within the group days share one step; orders below the minimum do not count.">ℹ</span></th><?php endif; ?><th>Associate commission</th></tr>
      <?php foreach ($orders as $o): $cm = $o['commission']; ?>
        <tr><td><a href="/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars((string) $o['order_reference']) ?></a></td><td><?= htmlspecialchars((string) $o['company_legal_name']) ?></td><td><?= htmlspecialchars((string) $o['stage']) ?></td>
          <td><?= htmlspecialchars((string) $o['currency_code']) ?> <?= $__money($o['fob_value']) ?></td><td><?= $o['buyer_paid_in_full'] ? 'Yes' : 'No' ?></td>
          <?php if ($rule !== null): // D-292: levels only with "See associate commission rules" ?><td><?= htmlspecialchars((string) ($cm['level'] ?? '—')) ?></td><?php endif; ?><?php if ($__ladderCol): ?><td data-ladder-step><?= htmlspecialchars((string) ($cm['detail']['ladder_text'] ?? $cm['ladder_text'] ?? '—')) ?></td><?php endif; ?>
          <td><?= $cm['amount'] !== null ? htmlspecialchars((string) $o['currency_code']) . ' ' . $__money($cm['amount']) . '<br>' : '' ?><small data-stage="<?= htmlspecialchars((string) \App\Repositories\AssociatePortalRepository::badge($cm)) ?>"><?= htmlspecialchars($cm['label']) ?></small></td></tr>
      <?php endforeach; ?>
      <?php if ($orders === []): ?><tr><td colspan="8" class="muted">No orders yet.</td></tr><?php endif; ?>
    </table></div>
    <h3>Payouts</h3>
    <div class="table-scroll"><table class="list">
      <tr><th>Due / payout run</th><th>Order</th><th>Amount INR</th><th>Status</th><th>Paid</th><th>Invoice</th><th>Action</th></tr>
      <?php foreach ($payouts as $p): $inv = AssociateDocumentRepository::invoiceForPayout((int) $p['id']); ?>
        <tr><td><?= !empty($p['due_on']) ? 'due ' . $__d($p['due_on']) . '<br><small class="muted">run ' . $__d($p['payout_run_on']) . '</small>' : htmlspecialchars((string) $p['incentive_month']) ?></td><td><?= htmlspecialchars((string) $p['order_reference']) ?><?= $p['note'] ? '<br><small class="muted">' . htmlspecialchars((string) $p['note']) . '</small>' : '' ?></td>
          <td><?= \App\Helpers\MoneyFormat::indian((float) ($p['amount_inr']), 2) ?><?= (float) ($p['gst_inr'] ?? 0) > 0 ? '<br><small class="muted">+ GST ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['gst_inr']), 2) . '</small>' : '' ?></td><td><?= htmlspecialchars(ucfirst((string) $p['status'])) ?><?= $p['status'] === 'due' && ($__blk = \App\Services\AssociateCommission::payBlockReason($p, date('Y-m-d'))) !== null ? '<br><small class="muted">' . htmlspecialchars($__blk) . '</small>' : '' ?><?= $p['hold_reason'] ? '<br><small>' . htmlspecialchars((string) $p['hold_reason']) . '</small>' : '' ?></td>
          <td><?= $p['status'] === 'paid' ? $__d($p['paid_on']) . ' · ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['paid_inr']), 2) . ((float) $p['tds_inr'] > 0 ? ' (TDS ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['tds_inr']), 2) . ')' : '') . ($p['paid_reference'] ? '<br><small>' . htmlspecialchars((string) $p['paid_reference']) . '</small>' : '') : '—' ?></td>
          <td><?= $inv ? '<a href="/associates/' . $id . '/documents/' . (int) $inv['id'] . '">' . htmlspecialchars((string) ($inv['reference'] ?? 'Invoice')) . '</a>' : '—' ?></td>
          <td>
            <?php if ($p['status'] === 'due' && (float) $p['amount_inr'] > 0): ?>
              <form method="post" action="/associates/payouts/<?= (int) $p['id'] ?>/hold" class="inline-form"><?= Csrf::field() ?><input type="text" name="reason" required minlength="10" maxlength="300" placeholder="Reason" aria-label="Reason for the hold"><button type="submit" class="btn-sm btn-secondary">Hold</button></form>
            <?php elseif ($p['status'] === 'held'): ?>
              <form method="post" action="/associates/payouts/<?= (int) $p['id'] ?>/release" style="display:inline"><?= Csrf::field() ?><button type="submit" class="btn-sm">Release</button></form>
            <?php elseif ($p['status'] === 'paid' && (float) $p['amount_inr'] > 0): ?>
              <?php // Owner decision D-245 P3: taken back only for the associate's fraud or breach, with a reason — never for a later buyer claim or refund. ?>
              <form method="post" action="/associates/payouts/<?= (int) $p['id'] ?>/clawback" class="inline-form" data-confirm="Take this amount back from the associate's next payout?"><?= Csrf::field() ?>
                <select name="takeback_kind" required aria-label="Why it is taken back"><option value="">Choose…</option><option value="fraud">Fraud</option><option value="breach">Breach of the agreement</option></select>
                <input type="number" name="amount_inr" required min="0.01" step="0.01" max="<?= htmlspecialchars((string) $p['paid_inr']) ?>" placeholder="₹" aria-label="Amount to take back">
                <input type="text" name="reason" required minlength="10" maxlength="300" placeholder="What happened" aria-label="What the fraud or breach was"><button type="submit" class="btn-sm btn-secondary">Take back</button></form>
            <?php endif; ?>
          </td></tr>
      <?php endforeach; ?>
      <?php if ($payouts === []): ?><tr><td colspan="7" class="muted">No payouts yet. Commission is earned once the buyer has paid an order in full.</td></tr><?php endif; ?>
    </table></div>
    <p class="muted small">Accounts pay due payouts on <a href="/incentives/payouts">Incentive payouts</a>, only into a verified bank account. TDS (India, section 194H): <?= $__pct($tdsPct) ?> unless the CA advises otherwise; abroad: Form 15CA/15CB.</p>
  </div>
  </div>
  <?php endif; ?>
  <?php if ($full): ?>
  <div class="tab-panel" id="tab-bank" data-page-tab-panel>
  <?php require __DIR__ . '/_bank_section.php'; // D-293 ?>
  </div>
  <?php endif; ?>
  <?php if ($canManage): ?>
  <div class="tab-panel" id="tab-portal" data-page-tab-panel>
  <div class="section" id="portal">
    <?php // Owner decision D-282 (11 Nov 2026, points 2 + 5, mockup access.png): three blocks — Portal login · Quotation link · Personal code. ?>
    <div class="portal-block" data-testid="associate-portal-login">
      <h3>Portal login</h3>
      <p>Portal: <span class="badge <?= (int) $a['portal_enabled'] === 1 ? 'badge-active' : 'badge-optional' ?>"><?= (int) $a['portal_enabled'] === 1 ? 'On' : 'Off' ?></span>
        <span class="muted small"><?= !empty($a['password_hash']) ? 'Password set' : 'Password not set yet' ?> · <?= !empty($a['last_login_at']) ? 'last login ' . htmlspecialchars(Dates::human((string) $a['last_login_at'])) : 'never logged in' ?></span></p>
      <p class="small"><b>Login page — send this to the associate any time</b></p>
      <?php $__copyLink = \App\Services\AssociateService::loginUrl($a); $__copyNote = null; require dirname(__DIR__) . '/partials/copy_link.php'; ?>
      <p class="muted small">On this page they log in, or click "Forgot password?" to get a new link by e-mail themselves.</p>
      <div class="btn-row">
        <form method="post" action="/associates/<?= $id ?>/portal/invite" style="display:inline"><?= Csrf::field() ?><button type="submit" class="btn-sm">Send set-password link</button></form>
        <?php if ((int) $a['portal_enabled'] === 1): ?><form method="post" action="/associates/<?= $id ?>/portal/disable" style="display:inline" data-confirm="Switch off this associate's portal?"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Switch portal off</button></form><?php endif; ?>
      </div>
    </div>

    <?php if ($codeLink): ?>
    <div class="portal-block" data-testid="associate-quotation-link">
      <h3>Quotation link (with Associate code)</h3>
      <?php $__copyLink = $codeLink; $__copyNote = null; require dirname(__DIR__) . '/partials/copy_link.php'; ?>
      <p class="muted small">Buyers who ask for a quotation through this link are registered as this associate's clients.</p>
    </div>
    <?php endif; ?>

    <div class="portal-block" data-testid="associate-personal-code">
      <h3>Personal code</h3>
      <p>Current code: <b><?= !empty($a['personal_code']) ? htmlspecialchars((string) $a['personal_code']) : '— none yet' ?></b></p>
      <?php // Owner decision D-254: old codes keep bringing buyers to the associate unless blocked here (e.g. after a leak). ?>
      <form method="post" action="/associates/<?= $id ?>/code" data-confirm="Set a new personal code for this associate?">
        <?= Csrf::field() ?>
        <div class="portal-block-code-form">
          <label>New code — readable part *<input type="text" name="readable" required minlength="3" maxlength="12" pattern="[A-Za-z0-9 ]{3,12}" placeholder="e.g. DEMO"></label>
          <label class="checkbox-label"><input type="checkbox" name="block_old" value="1"> Block the old code (e.g. it leaked)</label>
          <input type="text" name="block_reason" maxlength="300" minlength="10" placeholder="Why it is blocked (needed when blocking)" aria-label="Why the old code is blocked" data-required-when="block_old=1" data-required-when-message="Say why the old code is blocked (at least 10 characters).">
        </div>
        <p style="margin-top:14px"><button type="submit" class="btn-sm">Set code</button></p>
      </form>
    <?php if (!empty($codes)): ?>
      <div class="table-scroll"><table class="list"><tr><th>Code</th><th>From</th><th>To</th><th>Status</th></tr>
        <?php foreach ($codes as $__c): ?><tr><td style="font-family:monospace"><?= htmlspecialchars((string) $__c['code']) ?></td><td><?= $__d($__c['issued_at']) ?></td><td><?= $__d($__c['retired_at']) ?></td>
          <td><?= !empty($__c['blocked_at']) ? 'Blocked — ' . htmlspecialchars((string) $__c['blocked_reason']) : ($__c['code'] === ($a['personal_code'] ?? '') ? 'Current' : 'Still accepted (old links)') ?></td></tr><?php endforeach; ?>
      </table></div>
    <?php endif; ?>
    </div>
  </div>
  <?php if (isset($portalAccess)) { require __DIR__ . '/_portal_access.php'; } // D-261 ?>
  </div>
  <?php endif; ?>
  <?php if ($full && $canManage): ?>
  <div class="tab-panel" id="tab-history" data-page-tab-panel>
  <div class="section" id="messages">
    <h2>Messages</h2>
    <?php foreach ($messages as $m): ?>
      <div class="comment"><b><?= (int) $m['from_associate'] === 1 ? htmlspecialchars((string) $a['name']) : htmlspecialchars((string) ($m['user_name'] ?? 'NexaCrest')) ?></b> <small class="muted"><?= $__d($m['created_at']) ?></small><br><?= nl2br(htmlspecialchars((string) $m['body'])) ?></div>
    <?php endforeach; ?>
    <form method="post" action="/associates/<?= $id ?>/messages">
      <?= Csrf::field() ?>
      <textarea name="body" required maxlength="4000" rows="3" aria-label="Reply" placeholder="Type your message"></textarea>
      <button type="submit" class="btn-sm">Send</button>
    </form>
  </div>
  <div class="section" id="history">
    <h2>History <small class="muted">(nobody can edit it)</small></h2>
    <div class="table-scroll"><table class="list">
      <?php foreach ($events as $e): ?><tr><td><?= htmlspecialchars((string) $e['created_at']) ?></td><td><?= htmlspecialchars((string) $e['message']) ?></td></tr><?php endforeach; ?>
    </table></div>
  </div>
  </div>
  <?php endif; ?>
    </div>
  </div>
</div>

<?php $__partyType = "associate"; $__partyId = (int) $a["id"]; require __DIR__ . "/../agreements/_party_card.php"; ?>
