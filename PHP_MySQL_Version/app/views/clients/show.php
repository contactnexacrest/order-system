<?php
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Helpers\Mask;
use App\Repositories\CompanySettingsRepository;
use App\Services\AuthService;
use App\Services\PermissionService;
$__u = AuthService::currentUser();
$canViewFullEmail = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'view_client_email_full');
$canEditLockedData = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'edit_locked_data');
// docs/schema.sql Section AV
$__canManageSettings = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'manage_company_settings');
$__canImpersonate = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'impersonate_client');
$__impersonationGloballyEnabled = CompanySettingsRepository::get('client_impersonation_enabled') === '1';
// 90-item backlog Phase 6 Item B
$__orderHistoryGlobalDefault = CompanySettingsRepository::get('client_portal_show_order_history') !== '0';
// External QA report M-02
$__documentDownloadsGlobalDefault = CompanySettingsRepository::get('client_portal_show_document_downloads') !== '0';
// docs/schema.sql Section AY — view_clients admits a read-only visitor to this page; only
// manage_orders may actually edit/deactivate the client or create a new order for them.
$canManageOrders = $__u && PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'manage_orders');
?>
<?php
// D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; mockups staff-2/3): a summary
// (status, five key facts, Needs attention) and the page in tabs. Same fields, rules and permissions as before.
$__rid = $__u['role_id'] !== null ? (int) $__u['role_id'] : null;
$__ecgcSeeTop = PermissionService::can((int) $__u['id'], $__rid, 'manage_export_benefit_claims') || PermissionService::can((int) $__u['id'], $__rid, 'ca_module_manage') || PermissionService::can((int) $__u['id'], $__rid, 'manage_order_financials');
$__agreeSee = \App\Controllers\AgreementController::can('manage_agreements') || \App\Controllers\AgreementController::can('view_agreements');
$__sv = \App\Services\ClientStaffView::summary($orders, !empty($sees['selling']),
    $__ecgcSeeTop ? \App\Services\ComplianceTrackingService::ecgcPosition((int) $client['id']) : null,
    $clientLogin ?: null, $__agreeSee ? count(\App\Repositories\AgreementRepository::forParty('client', (int) $client['id'])) : null);
$__showPortalTab = $__canManageSettings || $__canImpersonate;
$__showAdminTab = $canEditLockedData || \App\Services\DomesticOrderService::isActive();
?>
<div class="card page-wide">
  <?php $__isProspect = (int) ($client['is_prospect'] ?? 0) === 1; ?>
  <h1><?= htmlspecialchars($client['company_legal_name']) ?> <?= (int) $client['is_active'] === 1 ? '<span class="chip chip-ok" data-client-status>Active</span>' : '<span class="chip chip-grey" data-client-status>Deactivated</span>' ?><?php if ($__isProspect): ?> <span class="tag tag-gold" data-testid="prospect-badge">Prospect</span><?php endif; ?></h1>
  <p class="muted">
    <?= !empty($client['country_of_destination']) ? htmlspecialchars((string) $client['country_of_destination']) . ' &nbsp;·&nbsp; ' : '' ?>Buyer Inquiry Ref: <strong><?= htmlspecialchars($client['client_unique_number']) ?></strong>
  </p>
  <?php $__clientId = (int) $client['id']; require dirname(__DIR__) . '/partials/associate_line.php'; ?>
  <?php if ((int) $client['is_active'] === 0): ?>
    <p class="muted small">Deactivated — hidden from the main Clients list. Nothing was deleted.</p>
  <?php endif; ?>
  <?php if (!empty($client['duplicate_of_client_id'])): ?>
    <p class="muted small">Duplicated from <a href="/clients/<?= (int) $client['duplicate_of_client_id'] ?>"><?= htmlspecialchars($duplicateOfClient['company_legal_name'] ?? ('client #' . (int) $client['duplicate_of_client_id'])) ?></a>.</p>
  <?php endif; ?>
  <?php if (!empty($duplicatedInto)): ?>
    <p class="muted small">Duplicated into:
      <?php foreach ($duplicatedInto as $i => $d): ?><?= $i > 0 ? ', ' : '' ?><a href="/clients/<?= (int) $d['id'] ?>"><?= htmlspecialchars($d['company_legal_name']) ?></a><?php endforeach; ?>.
    </p>
  <?php endif; ?>
  <?php // D-379: the per-client report also needs the person's report access (and the money it shows) — the same answer as its route.
  $__canClientReport = PermissionService::can((int) $__u['id'], $__u['role_id'] !== null ? (int) $__u['role_id'] : null, 'view_reports')
      && \App\Helpers\PermittedLinks::currentUserMayOpen('/reports/client/' . (int) $client['id'])
      // R10-N09 (QA Round 10): and the person's per-client report access, exactly as ReportAccessCheck on the route.
      && \App\Services\ReportAccess::can('per_client', \App\Services\ReportAccess::pageMin('per_client'))
      // QA Round 11 (R10-N09 still open): at Own / Department level, only a client with an order in the person's scope.
      && (($__scopeIds = \App\Services\ReportAccess::clientIdsInScope('per_client')) === null || in_array((int) $client['id'], $__scopeIds, true)); ?>
  <?php if ($canManageOrders || $__canClientReport): // D-320 (point 26): the main buttons stay at the top while scrolling; D-473: + New order first, rare ones under More ?>
  <div class="btn-row sticky-actions" data-testid="client-actions">
    <?php if ($canManageOrders): ?><a class="btn btn-sm" href="/orders/create?client_id=<?= (int) $client['id'] ?>">+ New order</a><?php endif; // App audit 5 Dec 2026: navy, not green ?>
    <?php if ($canManageOrders): ?><a class="btn-sm btn-secondary" href="/clients/<?= (int) $client['id'] ?>/edit">Edit</a><?php endif; ?>
    <?php if ($__canClientReport): ?><a class="btn-sm btn-secondary" href="/reports/client/<?= (int) $client['id'] ?>">Full report</a><?php endif; ?>
    <?php if ($canManageOrders): ?>
    <details class="order-action-more">
      <summary class="btn-sm btn-secondary">More &#9662;</summary>
      <div class="order-action-more-menu">
        <a href="/clients/<?= (int) $client['id'] ?>/duplicate" title="Re-onboard a near-identical but distinct entity (e.g. a sister company) under a brand-new Buyer Inquiry Ref">Duplicate</a>
        <form method="post" action="/clients/<?= (int) $client['id'] ?>/toggle-active" onsubmit="return confirm('<?= (int) $client['is_active'] === 1 ? 'Deactivate' : 'Reactivate' ?> <?= htmlspecialchars(addslashes($client['company_legal_name'])) ?>?<?= (int) $client['is_active'] === 1 ? ' It will no longer appear in the main Clients list, but nothing is deleted and it can be reactivated any time.' : '' ?>');">
          <?= Csrf::field() ?>
          <button type="submit" class="<?= (int) $client['is_active'] === 1 ? 'menu-danger' : '' ?>"><?= (int) $client['is_active'] === 1 ? 'Deactivate' : ($__isProspect ? 'Reactivate (fresh ' . \App\Services\ProspectService::expiryDays() . ' days)' : 'Reactivate') ?></button>
        </form>
      </div>
    </details>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($__isProspect): // Owner decision D-394 (mockup 3) ?>
  <?php
    $__exp = (string) ($client['prospect_expires_on'] ?? '');
    $__auto = \App\Services\ProspectService::autoClose();
    $__days = \App\Services\ProspectService::expiryDays();
  ?>
  <div class="prospect-box" data-testid="prospect-box">
    <p><strong>Prospect — details not confirmed yet.</strong>
    <?php if ($prospectOrder): ?>
      Quotation order <a href="/orders/<?= (int) $prospectOrder['id'] ?>"><?= htmlspecialchars((string) $prospectOrder['order_reference']) ?></a> was created on <?= htmlspecialchars(\App\Helpers\Dates::short((string) $prospectOrder['created_at'])) ?>.
    <?php else: ?>
      No quotation order yet — add one with + New Order.
    <?php endif; ?>
    </p>
    <?php if ((int) $client['is_active'] !== 1): ?>
      <p><?= htmlspecialchars((string) ($client['prospect_expired_reason'] ?? 'Deactivated.')) ?><?= !empty($client['prospect_expired_on']) ? ' — closed automatically on ' . htmlspecialchars(\App\Helpers\Dates::short((string) $client['prospect_expired_on'])) . '.' : '' ?> Reactivate it for a fresh <?= $__days ?> days.</p>
    <?php elseif ($__exp !== ''): ?>
      <?php if ($__auto): ?>
      <p class="<?= \App\Services\ProspectService::isUrgent($__exp) ? 'prospect-expiry-urgent' : '' ?>">If the buyer does not go ahead, the order moves to "Did not go ahead" and this client to Deactivated on <?= htmlspecialchars(\App\Helpers\Dates::short($__exp)) ?> (<?= htmlspecialchars(\App\Services\ProspectService::relative($__exp)) ?>). The order's owner is reminded on <?= htmlspecialchars(\App\Helpers\Dates::short(\App\Services\ProspectService::reminderDate($__exp))) ?>.</p>
      <?php else: ?>
      <p class="<?= \App\Services\ProspectService::isUrgent($__exp) ? 'prospect-expiry-urgent' : '' ?>">Its quotation expires on <?= htmlspecialchars(\App\Helpers\Dates::short($__exp)) ?>. Automatic closing is off, so nothing closes on its own; the order's owner is reminded on <?= htmlspecialchars(\App\Helpers\Dates::short(\App\Services\ProspectService::reminderDate($__exp))) ?>.</p>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($canManageOrders && (int) $client['is_active'] === 1): ?>
    <div class="btn-row">
      <a class="btn-sm" href="/clients/<?= (int) $client['id'] ?>/edit">Fill in the details</a>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/send-quotation-form" style="display:inline" onsubmit="return confirm('E-mail the Public Quotation Form link to the buyer?');">
        <?= Csrf::field() ?>
        <button type="submit" class="btn-sm btn-secondary">E-mail the Public Quotation Form</button>
      </form>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/prospect-keep" style="display:inline">
        <?= Csrf::field() ?>
        <button type="submit" class="btn-sm btn-secondary">Keep for <?= $__days ?> more days</button>
      </form>
    </div>
    <?php endif; ?>
    <p class="muted small">When all the required details are filled in, the Prospect badge goes and the client never expires on its own.</p>
  </div>
  <?php endif; ?>

  <div class="glance-facts" data-client-facts>
    <?php foreach ($__sv['facts'] as $__f): ?><a class="glance-fact<?= !empty($__f['alert']) ? ' alert' : '' ?>" href="#<?= htmlspecialchars($__f['tab']) ?>"><span class="k"><?= htmlspecialchars($__f['k']) ?></span><span class="v"><?= htmlspecialchars($__f['v']) ?></span><span class="s"><?= htmlspecialchars($__f['s']) ?></span></a><?php endforeach; ?>
  </div>

  <div class="staff-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="client-overview" aria-selected="true">Overview</button>
      <button type="button" class="tab-btn" data-tab-target="client-orders" aria-selected="false">Orders (<?= count($orders) ?>)</button>
      <button type="button" class="tab-btn" data-tab-target="client-documents" aria-selected="false">Documents &amp; agreements</button>
      <?php if ($__ecgcSeeTop): ?><button type="button" class="tab-btn" data-tab-target="client-ecgc" aria-selected="false">ECGC credit limit<?= array_filter($__sv['facts'], static fn (array $f): bool => $f['tab'] === 'ecgc' && !empty($f['alert'])) !== [] ? ' <span class="portal-count">!</span>' : '' ?></button><?php endif; ?>
      <?php if ($__showPortalTab): ?><button type="button" class="tab-btn" data-tab-target="client-portal" aria-selected="false">Portal &amp; access</button><?php endif; ?>
      <?php if ($__showAdminTab): ?><button type="button" class="tab-btn" data-tab-target="client-admin" aria-selected="false">Admin</button><?php endif; ?>
    </div>

  <div class="tab-panel" id="client-overview" data-page-tab-panel>
  <div class="staff-overview">
  <div class="section">
    <h2>Buyer / Consignee Details</h2>
    <div class="kv-grid">
      <div><span class="k">Billing Address</span><span class="v"><?= nl2br(htmlspecialchars($client['billing_address'])) ?></span></div>
      <div><span class="k">Consignee</span><span class="v"><?= htmlspecialchars($client['consignee_name'] ?? 'SAME') ?></span></div>
      <div><span class="k">VAT / EORI</span><span class="v"><?= htmlspecialchars($client['vat_eori_tax_no'] ?? '—') ?></span></div>
      <div><span class="k">Country of Destination</span><span class="v"><?= htmlspecialchars($client['country_of_destination'] ?? '—') ?></span></div>
      <div><span class="k">Certificate of Origin Type</span><span class="v"><?= htmlspecialchars($client['coo_type'] ?? '—') ?></span></div>
      <div><span class="k">Contact Person</span><span class="v"><?= htmlspecialchars($client['contact_person'] ?? '—') ?></span></div>
      <div><span class="k">Email</span><span class="v"><?= $canViewFullEmail ? htmlspecialchars($client['email'] ?? '—') : '<span class="masked-value">' . htmlspecialchars(Mask::email($client['email'] ?? null)) . '</span>' ?></span></div>
      <div><span class="k">Phone</span><span class="v"><?= $canViewFullEmail ? htmlspecialchars($client['phone'] ?? '—') : '<span class="masked-value">' . htmlspecialchars(Mask::phone($client['phone'] ?? null)) . '</span>' ?></span></div>
      <?php if (!$canViewFullEmail): ?><p class="muted small">Full contact details are masked — you don't have the "View full client email" permission.</p><?php endif; ?>
    </div>
  </div>

  <div class="section" data-client-attention>
    <h2>Needs attention</h2>
    <ul class="todo-list">
      <?php foreach ($__sv['attention'] as $__t): ?><li><span class="t"><span style="color:inherit;font-size:.88rem"><?= htmlspecialchars($__t['text']) ?></span></span><a class="btn btn-sm btn-secondary" href="#<?= htmlspecialchars($__t['tab']) ?>"><?= htmlspecialchars($__t['button']) ?></a></li><?php endforeach; ?>
      <?php if ($__sv['attention'] === []): ?><li><span class="t"><span>Nothing needs attention for this client.</span></span></li><?php endif; ?>
    </ul>
    <h3 style="margin-top:1rem">Latest orders</h3>
    <?php if (empty($orders)): ?><p class="muted">No orders yet.</p><?php else: ?>
    <div class="table-scroll"><table class="list"><?php foreach (array_slice($orders, 0, 5) as $o): ?><tr><td><a href="/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars($o['order_reference']) ?></a></td><td><?= htmlspecialchars($o['current_stage_name'] ?? 'Quotation') ?></td><td><?= htmlspecialchars(ucfirst((string) $o['status'])) ?></td></tr><?php endforeach; ?></table></div>
    <?php endif; ?>
  </div>
  </div>
  </div>

  <div class="tab-panel" id="client-orders" data-page-tab-panel>
  <div class="section">
    <h2>Orders</h2>
    <?php if ($canManageOrders): ?>
    <div class="btn-row"><a class="btn btn-sm" href="/orders/create?client_id=<?= (int) $client['id'] ?>">+ New Order for this client</a></div>
    <?php endif; ?>
    <?php if (empty($orders)): ?>
      <p class="muted">No orders yet.</p>
    <?php else: ?>
    <table class="list">
      <tr><th>Order Ref</th><th>Current Stage</th><th>Status</th><th></th></tr>
      <?php foreach ($orders as $o): ?>
      <tr>
        <td><?= htmlspecialchars($o['order_reference']) ?></td>
        <td><?= htmlspecialchars($o['current_stage_name'] ?? 'Quotation') ?></td>
        <td><?= htmlspecialchars(ucfirst($o['status'])) ?></td>
        <td><a href="/orders/<?= (int) $o['id'] ?>">View</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>

  </div>

  <div class="tab-panel" id="client-documents" data-page-tab-panel>
  <?php
    // App audit 5 Dec 2026 (mockup a04): the T&C footer form and the agreement file upload moved here from the Edit
    // page (same routes, field names and permission); every save comes back to this tab.
    $__hasAgreement = !empty($client['agreement_footer_text']) || !empty($client['agreement_file_path']);
    $__agreementForceExpired = (int) ($client['agreement_force_expired'] ?? 0) === 1;
    $__agreementExpiryDate = $client['agreement_expiry_date'] ?? null;
    $__agreementExpired = $__agreementExpiryDate && $__agreementExpiryDate < date('Y-m-d');
    $__agreementActive = !$__agreementForceExpired && !$__agreementExpired;
    // Renew button: only within 30 days of the current expiry date, or once it's already passed — a UI nudge, not a security gate.
    $__agreementRenewEligible = $__agreementExpiryDate && (strtotime($__agreementExpiryDate) <= strtotime('+30 days'));
  ?>
  <?php if ($__hasAgreement || $canManageOrders): ?>
  <div class="section" data-client-agreement>
    <h2>Agreement T&amp;C footer</h2>
    <p class="muted small">Shown as an extra note on every document generated for this client, in addition to the standard terms, only while the agreement below is active. It stays editable even when the client's details are locked.</p>
    <?php if (!empty($client['agreement_footer_text'])): ?>
      <div class="client-agreement-footer-preview"><?= nl2br(htmlspecialchars($client['agreement_footer_text'])) ?></div>
    <?php elseif (!$__hasAgreement): ?>
      <p class="muted">No T&amp;C footer and no agreement file yet. Add the clause and upload the signed agreement below.</p>
    <?php endif; ?>

    <?php if ($__hasAgreement): ?>
    <div class="kv-grid" style="margin-top:10px">
      <div><span class="k">Status</span><span class="v">
        <?php if ($__agreementForceExpired): ?><span class="badge badge-inactive">Force-Expired</span>
        <?php elseif ($__agreementExpired): ?><span class="badge badge-inactive">Expired</span>
        <?php else: ?><span class="badge badge-active">Active</span>
        <?php endif; ?>
      </span></div>
      <div><span class="k">Agreement file</span><span class="v"><?php if (!empty($client['agreement_file_path'])): ?><a href="/clients/<?= (int) $client['id'] ?>/agreement/download"><?= htmlspecialchars($client['agreement_file_original_name'] ?? 'Download') ?></a><?php else: ?>No file uploaded<?php endif; ?></span></div>
      <div><span class="k">Expiry date</span><span class="v"><?= $__agreementExpiryDate ? htmlspecialchars(\App\Helpers\Dates::short((string) $__agreementExpiryDate)) : 'No automatic expiry' ?></span></div>
    </div>
    <?php endif; ?>

    <?php if ($canManageOrders): ?>
    <div class="btn-row" style="margin-top:10px;align-items:flex-start">
      <details class="open-form" data-agreement-footer-form><summary>Edit T&amp;C footer</summary>
      <!-- Batch 3 #12 — its own form/endpoint, separate from the client's details: a staff annotation of an external
           agreement, not a client-submitted detail, so it stays editable even when the client's details are locked. -->
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement-footer" style="margin-top:.6rem;">
        <?= Csrf::field() ?>
        <label>T&amp;C footer <small class="muted">(a clause from this client's own commercial agreement)</small>
          <textarea name="agreement_footer_text" rows="4" placeholder="e.g. Pre-shipment inspection by buyer's nominated agent is permitted at supplier's premises, by prior appointment."><?= htmlspecialchars($client['agreement_footer_text'] ?? '') ?></textarea>
        </label>
        <button type="submit" class="btn-sm">Save T&amp;C footer</button>
      </form>
      </details>
      <!-- Item 2 — the signed agreement file + expiry date, tracked separately from the footer text (which prints independently). -->
      <details class="open-form" data-agreement-upload-form><summary><?= !empty($client['agreement_file_path']) ? 'Replace agreement file' : 'Upload agreement file' ?></summary>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement/upload" enctype="multipart/form-data" style="margin-top:.6rem;">
        <?= Csrf::field() ?>
        <?php if (!empty($client['agreement_file_path'])): ?>
          <p class="muted small">Current file: <a href="/clients/<?= (int) $client['id'] ?>/agreement/download"><?= htmlspecialchars($client['agreement_file_original_name'] ?? 'agreement file') ?></a> — uploaded <?= htmlspecialchars(\App\Helpers\AuditWords::when((string) ($client['agreement_uploaded_at'] ?? ''))) ?>. Uploading a new file replaces it and resets Force Expire.</p>
        <?php else: ?>
          <p class="muted small">The expiry date controls how long the T&amp;C footer keeps printing on this client's documents.</p>
        <?php endif; ?>
        <div class="field-grid">
          <label>Agreement file (PDF/DOC/DOCX)
            <input type="file" name="agreement_file" required accept=".pdf,.doc,.docx">
          </label>
          <label>Expiry date <small class="muted">(leave blank for no automatic expiry — only Force Expire will end it then)</small>
            <input type="date" name="agreement_expiry_date" value="<?= htmlspecialchars((string) ($client['agreement_expiry_date'] ?? '')) ?>">
          </label>
        </div>
        <button type="submit" class="btn-sm">Upload agreement file</button>
      </form>
      </details>
    </div>
    <?php if ($__hasAgreement): ?>
    <div class="btn-row" style="margin-top:10px">
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement/force-expire" style="display:inline" onsubmit="return confirm('Force-expire this agreement now? The T&amp;C footer will stop printing on new documents immediately.');">
        <?= Csrf::field() ?>
        <button type="submit" class="btn-sm btn-danger-outline" <?= (!$__agreementActive || empty($client['agreement_file_path'])) ? 'disabled' : '' ?>>Force Expire</button>
      </form>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement/renew" enctype="multipart/form-data" style="display:inline-flex;gap:6px;align-items:center">
        <?= Csrf::field() ?>
        <input type="date" name="agreement_expiry_date" value="<?= htmlspecialchars((string) ($__agreementExpiryDate ?? '')) ?>" <?= !$__agreementRenewEligible ? 'disabled' : '' ?> aria-label="Agreement expiry date">
        <button type="submit" class="btn-sm btn-secondary" <?= !$__agreementRenewEligible ? 'disabled title="Renew becomes available only within 30 days of the current expiry date, or once it has passed."' : '' ?>>Renew</button>
      </form>
      <?php if (!$__agreementRenewEligible): ?><span class="muted small">Renew appears only within 30 days of expiry, or after it's passed.</span><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="section">
    <h2>Additional Documents <a href="/clients/<?= (int) $client['id'] ?>/additional-documents/removed" class="muted small" style="font-weight:normal;">(show removed)</a></h2>
    <p class="muted small">Free-form extras attached to this client (not tied to one order) — e.g. a standing NDA, a general compliance certificate.</p>
    <table class="list">
      <tr><th>Title</th><th>Notes</th><th>File</th><th>Uploaded</th><th></th></tr>
      <?php foreach ($additionalDocuments as $ad): ?>
      <tr>
        <td><?= htmlspecialchars($ad['document_type_label'] ?? '') ?></td>
        <td class="muted small"><?= htmlspecialchars($ad['notes'] ?? '') ?></td>
        <td><a href="/file-store/<?= (int) $ad['id'] ?>/download"><?= htmlspecialchars($ad['original_filename']) ?></a></td>
        <td><?= htmlspecialchars((string) $ad['uploaded_at']) ?><?php if (!empty($ad['uploaded_by_name'])): ?> <span class="muted small">by <?= htmlspecialchars($ad['uploaded_by_name']) ?></span><?php endif; ?></td>
        <td>
          <?php if ($canManageOrders): ?>
          <form method="post" action="/clients/<?= (int) $client['id'] ?>/additional-documents/<?= (int) $ad['id'] ?>/delete" style="display:inline" onsubmit="return confirmRemoveAdditionalDocument(this);">
            <?= Csrf::field() ?>
            <input type="hidden" name="reason" class="remove-additional-document-reason">
            <button type="button" class="btn-sm btn-danger-outline" onclick="promptRemoveAdditionalDocument(this)">Remove</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($additionalDocuments)): ?>
      <tr><td colspan="5" class="muted">No additional documents attached yet.</td></tr>
      <?php endif; ?>
    </table>
    <script>
      // External QA report L-18: same prompt()-for-reason pattern as
      // views/orders/show.php's promptRemoveAdditionalDocument().
      function promptRemoveAdditionalDocument(btn) {
        var form = btn.closest('form');
        var reason = promptForReason('Why is this document being removed? (required, at least 10 characters — recorded in the audit log)');
        if (!reason) { return; }
        form.querySelector('.remove-additional-document-reason').value = reason.trim();
        form.requestSubmit ? form.requestSubmit() : form.submit();
      }
      function confirmRemoveAdditionalDocument(form) {
        var reason = form.querySelector('.remove-additional-document-reason').value;
        if (!reason) { return false; }
        return confirm('Remove this document? The file itself is never deleted from disk.');
      }
    </script>
    <?php if ($canManageOrders): ?>
    <details class="open-form"><summary>+ Attach a document</summary><?php // D-473: the form opens from a button ?>
    <form method="post" action="/clients/<?= (int) $client['id'] ?>/additional-documents" enctype="multipart/form-data" style="margin-top:6px;display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap">
      <?= Csrf::field() ?>
      <input type="text" name="title" placeholder="Title *" required style="width:220px" aria-label="Title">
      <input type="text" name="notes" placeholder="Notes (optional)" style="width:260px" aria-label="Notes">
      <input type="file" name="document" required aria-label="Document">
      <button type="submit" class="btn-sm">Attach Document</button>
    </form>
    </details>
    <?php endif; ?>
  </div>

  <?php if (!empty($client["id"])) { $__partyType = "client"; $__partyId = (int) $client["id"]; require __DIR__ . "/../agreements/_party_card.php"; } ?>
  </div>

  <?php if ($__ecgcSeeTop): ?>
  <div class="tab-panel" id="client-ecgc" data-page-tab-panel>
  <?php require __DIR__ . '/_ecgc.php'; ?>
  </div>
  <?php endif; ?>

  <?php if ($__showPortalTab): ?>
  <div class="tab-panel" id="client-portal" data-page-tab-panel>
  <?php if ($__canManageSettings || $__canImpersonate): ?>
  <div class="section">
    <?php // Owner decision D-282 (11 Nov 2026, point 22, mockup access.png): the "Client portal login" block. ?>
    <div class="portal-block" data-testid="client-portal-login">
      <h3>Client portal login</h3>
      <?php if ($clientLogin): ?>
        <p>Portal account: <span class="badge <?= (int) $clientLogin['is_active'] === 1 ? 'badge-active' : 'badge-optional' ?>"><?= (int) $clientLogin['is_active'] === 1 ? 'Active' : 'Switched off' ?></span>
          <span class="muted small">created <?= htmlspecialchars(Dates::short(substr((string) $clientLogin['created_at'], 0, 10))) ?><?= !empty($clientLogin['created_by_order_id']) ? ' (first advance cleared)' : '' ?> · <?= !empty($clientLogin['last_login_at']) ? 'last login ' . htmlspecialchars(Dates::human((string) $clientLogin['last_login_at'])) : 'never logged in' ?></span></p>
      <?php else: ?>
        <p class="muted small">There is no portal account yet — it is created automatically when the first advance payment clears (as today). The login page below works from then on.</p>
      <?php endif; ?>
      <p class="small"><b>Login page — send this to the buyer any time</b></p>
      <?php $__copyLink = \App\Services\ClientPortalService::loginUrl(); $__copyNote = null; require dirname(__DIR__) . '/partials/copy_link.php'; ?>
      <p class="muted small">They can use "Forgot your password?" on that page themselves.</p>
      <div class="btn-row">
        <?php if ($clientLogin && $__canManageSettings): ?>
          <form method="post" action="/clients/<?= (int) $client['id'] ?>/portal/send-link" style="display:inline"><?= Csrf::field() ?><button type="submit" class="btn-sm">Send set-password link</button></form>
        <?php endif; ?>
        <?php if ($__canImpersonate && $__impersonationGloballyEnabled && !empty($client['allow_staff_impersonation']) && (int) $client['is_active'] === 1): ?>
          <form method="post" action="/clients/<?= (int) $client['id'] ?>/impersonate" target="_blank" style="display:inline" data-confirm="Log in as <?= htmlspecialchars((string) $client['company_legal_name']) ?>? This opens their client-portal view in a new tab, alongside your own session here. This is logged.">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-secondary">Log in as this client &#8599;</button>
          </form>
        <?php endif; ?>
      </div>
      <?php if ($clientLogin && $__canManageSettings): ?>
        <details style="margin-top:10px">
          <summary>Reset with a temporary password</summary>
          <p class="muted small">For a client who's locked out and can't use their own "Forgot password" email link — generates a one-time temporary password for you to hand over directly. They'll be asked to change it the next time they log in.</p>
          <form method="post" action="/clients/<?= (int) $client['id'] ?>/reset-password" data-confirm="Reset the client-portal password for <?= htmlspecialchars((string) $client['company_legal_name']) ?>? Their current password stops working immediately. This is logged.">
            <?= Csrf::field() ?>
            <label>Reason for this reset
              <input type="text" name="reason" placeholder="e.g., Client called, forgot password, can't access email" required minlength="10">
            </label>
            <button type="submit" class="btn-sm">Reset password</button>
          </form>
        </details>
      <?php endif; ?>
    </div>

    <h2>Client Portal Access</h2>
    <?php if ($__canManageSettings): ?>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/impersonation-allowed">
        <?= Csrf::field() ?>
        <label><input type="checkbox" name="allow_staff_impersonation" value="1" <?= !empty($client['allow_staff_impersonation']) ? 'checked' : '' ?> onchange="this.form.submit()"> Allow staff to log in as this client ("Log in as this client")</label>
      </form>
      <p class="muted small">
        Global switch is currently <strong><?= $__impersonationGloballyEnabled ? 'ON' : 'OFF' ?></strong> (<a href="/settings">Settings</a>).
        <?php if (!$__impersonationGloballyEnabled): ?>Turning this on alone won't allow impersonation until the global switch is also on.<?php endif; ?>
      </p>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/order-history-visibility" style="margin-top:10px">
        <?= Csrf::field() ?>
        <label>Order history visible to this client in the portal
          <select name="order_history_visibility_override" onchange="this.form.submit()">
            <option value="" <?= $client['order_history_visibility_override'] === null ? 'selected' : '' ?>>Same as everyone (currently <?= $__orderHistoryGlobalDefault ? 'full history' : 'active orders only' ?>)</option>
            <option value="1" <?= $client['order_history_visibility_override'] !== null && (int) $client['order_history_visibility_override'] === 1 ? 'selected' : '' ?>>Always show full history (including completed/lost orders)</option>
            <option value="0" <?= $client['order_history_visibility_override'] !== null && (int) $client['order_history_visibility_override'] === 0 ? 'selected' : '' ?>>Always show active orders only (hide completed/lost)</option>
          </select>
        </label>
      </form>
      <p class="muted small">Controls what this client sees on their own "My Orders" dashboard — never affects staff's own view of their orders.</p>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/document-downloads-visibility" style="margin-top:10px">
        <?= Csrf::field() ?>
        <label>Document downloads visible to this client in the portal
          <select name="document_downloads_visibility_override" onchange="this.form.submit()">
            <option value="" <?= $client['document_downloads_visibility_override'] === null ? 'selected' : '' ?>>Same as everyone (currently <?= $__documentDownloadsGlobalDefault ? 'downloads allowed' : 'downloads hidden' ?>)</option>
            <option value="1" <?= $client['document_downloads_visibility_override'] !== null && (int) $client['document_downloads_visibility_override'] === 1 ? 'selected' : '' ?>>Always allow document downloads</option>
            <option value="0" <?= $client['document_downloads_visibility_override'] !== null && (int) $client['document_downloads_visibility_override'] === 0 ? 'selected' : '' ?>>Always hide document downloads</option>
          </select>
        </label>
      </form>
      <p class="muted small">Controls whether this client sees the Documents section and can download their order's PDFs on their own order pages — independent of the order-history setting above.</p>
    <?php endif; ?>
    <?php if ($__canImpersonate): ?>
      <?php if ($__impersonationGloballyEnabled && !empty($client['allow_staff_impersonation']) && (int) $client['is_active'] === 1): ?>
        <p class="muted small">"Log in as this client" is available in the Client portal login block above.</p>
      <?php else: ?>
        <?php
          $__reasons = [];
          if (!$__impersonationGloballyEnabled) { $__reasons[] = 'the global switch is off'; }
          if (empty($client['allow_staff_impersonation'])) { $__reasons[] = 'it is not enabled for this client'; }
          if ((int) $client['is_active'] !== 1) { $__reasons[] = 'this client is deactivated'; }
        ?>
        <p class="muted small">"Log in as this client" isn't available right now — <?= htmlspecialchars(implode(', ', $__reasons)) ?>.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  </div>
  <?php endif; ?>

  <?php if ($__showAdminTab): ?>
  <div class="tab-panel" id="client-admin" data-page-tab-panel>
  <?php if ($canEditLockedData): ?>
  <div class="section">
    <h2>Admin Override</h2>
    <p class="muted small">Change the buyer inquiry ref. Needs a reason of at least 10 characters; the change is kept in the audit log.</p>
    <details class="open-form"><summary>Change buyer inquiry ref&hellip;</summary><?php // D-473: the form opens from a button ?>
    <form method="post" action="/clients/<?= (int) $client['id'] ?>/override-unique-number" onsubmit="return confirmFieldOverride(this, 'the Buyer Inquiry Ref');">
      <?= Csrf::field() ?>
      <label>Buyer Inquiry Ref <input type="text" name="client_unique_number" value="<?= htmlspecialchars($client['client_unique_number']) ?>" placeholder="e.g., 00123" maxlength="50"></label>
      <label>Reason for this change * <textarea class="override-reason" name="reason" rows="2" placeholder="e.g., Staff mistyped during intake — correcting to match buyer's PO" required></textarea></label>
      <button type="submit" class="btn-sm btn-danger-outline">Override Buyer Inquiry Ref</button>
    </form>
    </details>
  </div>
  <script>
  function confirmFieldOverride(form, label) {
    var reasonEl = form.querySelector('.override-reason');
    if (!reasonEl || reasonEl.value.trim() === '') {
      alert('A reason is required before saving.');
      return false;
    }
    return confirm('Override ' + label + '? This is logged and cannot be undone through this screen.');
  }
  </script>
  <?php endif; ?>
  <?php if (\App\Services\DomesticOrderService::isActive()): /* D-257 Phase 2: GST registration, for Domestic Trade sales — shown only once Domestic Trade is active. */
    $__states = \App\Repositories\DomesticOrderRepository::states(); ?>
  <div class="section" id="client-gst" data-testid="client-gst">
    <h2>GST registration (domestic sales)</h2>
    <form method="post" action="/clients/<?= (int) $client['id'] ?>/gst" class="field-grid">
      <?= Csrf::field() ?>
      <label>GSTIN<input type="text" name="gstin" maxlength="15" pattern="[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]" value="<?= htmlspecialchars((string) ($client['gstin'] ?? '')) ?>" placeholder="e.g. 29ABCDE1234F1Z5"></label>
      <label>State
        <select name="gst_state_code"><option value="">—</option><?php foreach ($__states as $s): ?><option value="<?= htmlspecialchars($s['code']) ?>" <?= ($client['gst_state_code'] ?? '') === $s['code'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name'] . ' (' . $s['code'] . ')') ?></option><?php endforeach; ?></select>
      </label>
      <label>Usual place of supply
        <select name="place_of_supply_state"><option value="">—</option><?php foreach ($__states as $s): ?><option value="<?= htmlspecialchars($s['code']) ?>" <?= ($client['place_of_supply_state'] ?? '') === $s['code'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name'] . ' (' . $s['code'] . ')') ?></option><?php endforeach; ?></select>
      </label>
      <p><button type="submit" class="btn-secondary">Save GST details</button></p>
    </form>
  </div>
  <?php endif; ?>
  </div>
  <?php endif; ?>
  </div>
</div>
