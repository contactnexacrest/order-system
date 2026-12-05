<?php use App\Helpers\Csrf;
// Settings audit mockup s7 (5 Dec 2026): the plain template name first, the technical key small and grey below it.
// A template added later without a name here shows its key in words. Node twin: email_templates/index.njk.
$templateNames = ['send_qt' => 'Quotation', 'send_pi' => 'Proforma invoice', 'send_oc' => 'Order confirmation', 'send_ci' => 'Commercial invoice', 'send_fdn' => 'Freight bill (debit note)', 'send_buyerpo' => 'Buyer PO', 'send_annexa' => 'Annexure A', 'send_pl' => 'Packing list', 'send_ble' => 'Bill of lading endorsement', 'send_esi' => 'Export service invoice', 'payment_followup' => 'Payment follow-up', 'shipment_readiness' => 'Shipment readiness', 'bl_copy_sent' => 'Bill of lading copy sent', 'balance_receipt_confirmation' => 'Balance payment received', 'two_factor_code' => 'Staff login code', 'client_portal_invite' => 'Client portal invitation', 'client_login_code' => 'Client portal login code', 'staff_password_reset' => 'Staff password reset', 'client_portal_password_reset' => 'Client portal password reset', 'quotation_correction_link' => 'Quotation correction link', 'pi_form_link' => 'Proforma invoice details form', 'buyer_action_link' => 'Buyer PO signing link'];
?>
<div class="card page-wide">
  <h1>Email Templates</h1>
  <p class="muted">Templates are added or edited here, never deleted — every email already sent keeps its own frozen copy of exactly what it said, in the Email Log, regardless of what happens to the template afterward. Deactivating a template just stops it being offered for a new send.</p>
  <div class="list-add"><a href="/email-templates/create" class="btn">+ Add template</a></div>

  <div class="section">
    <table class="list">
      <tr><th>Template</th><th>Subject</th><th>Status</th><th>Actions</th></tr>
      <?php if (empty($templates)): ?>
      <tr><td colspan="4" class="muted">No templates yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($templates as $t): ?>
      <tr>
        <td><?= htmlspecialchars($templateNames[$t['template_key']] ?? ucfirst(str_replace('_', ' ', (string) $t['template_key']))) ?><code class="cell-sub" data-template-key><?= htmlspecialchars($t['template_key']) ?></code></td>
        <td><?= htmlspecialchars($t['subject']) ?></td>
        <td><span class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span></td>
        <td><div class="row-actions">
          <a class="btn-sm btn-secondary" href="/email-templates/<?= (int) $t['id'] ?>/edit">Edit</a>
          <form method="post" action="/email-templates/<?= (int) $t['id'] ?>/toggle-active" style="display:inline">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm <?= $t['is_active'] ? 'btn-danger-outline' : 'btn-secondary' ?>"><?= $t['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
        </div></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
</div>
