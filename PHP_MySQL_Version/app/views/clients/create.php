<?php use App\Helpers\Csrf; $old = $old ?? []; $cooTypes = $cooTypes ?? []; $duplicateOf = $duplicateOf ?? null; ?>
<div class="card">
  <h1><?= $duplicateOf ? 'Duplicate client' : 'New client' ?></h1>
  <?php if ($duplicateOf): ?>
  <div class="review-banner warn" style="margin-bottom:14px">
    ℹ <span>Duplicating "<?= htmlspecialchars($duplicateOf['company_legal_name']) ?>" (Buyer Inquiry Ref <?= htmlspecialchars($duplicateOf['client_unique_number']) ?>) — this will get its own, brand-new Buyer Inquiry Ref. Change at least one detail below before saving; an exact copy with nothing different is refused.</span>
  </div>
  <?php else: ?>
  <p class="muted">A Buyer Inquiry Ref is generated automatically and reused on every order and document for this client.</p>
  <?php endif; ?>
  <div class="review-banner warn" style="margin-bottom:14px">
    ℹ <span>Once this client confirms their details (PI-details form) or an order's advance payment is recorded, whichever happens first, these details lock permanently — no further edits, by anyone but a Super Admin fixing a genuine mistake. Get everything right before that point.</span>
  </div>
  <form method="post" action="<?= $duplicateOf ? '/clients/' . (int) $duplicateOf['id'] . '/duplicate' : '/clients' ?>">
    <?= Csrf::field() ?>
    <?php if (!$duplicateOf): ?>
    <?php // Owner decision D-394 (mockup 1): Quick quote — a prospect needs only the company name, e-mail and country of destination. ?>
    <fieldset class="prospect-fieldset" data-testid="quick-quote">
      <legend>Quick quote</legend>
      <label class="prospect-toggle"><input type="checkbox" name="is_prospect" value="1"<?= !empty($old['is_prospect']) ? ' checked' : '' ?>> Quick quote — the buyer has not sent their details yet (prospect)</label>
      <p class="muted small">Tick this to quote before the buyer has filled in the Public Quotation Form: only Company Legal Name, Email and Country of Destination are needed; details left empty print "To Be Confirmed" on documents. If no order goes ahead, after <?= \App\Services\ProspectService::expiryDays() ?> days the quotation order moves to "Did not go ahead" and the client to Deactivated (Settings › Quick-quote prospects). Nothing is deleted.</p>
    </fieldset>
    <?php endif; ?>
    <fieldset>
      <legend>Buyer Details</legend>
      <div class="field-grid">
        <label class="full">Company Legal Name *
          <input type="text" name="company_legal_name" value="<?= htmlspecialchars((string) ($old['company_legal_name'] ?? '')) ?>" placeholder="e.g., Test Company Ltd" required maxlength="255">
        </label>
        <label>Billing Address Line 1 <small class="muted prospect-optional" data-show-when="is_prospect=1" hidden>optional for a prospect</small>
          <input type="text" name="billing_address_line1" value="<?= htmlspecialchars((string) ($old['billing_address_line1'] ?? '')) ?>" placeholder="Street number and street name" required data-required-unless-ticked="is_prospect" maxlength="255">
        </label>
        <label>Billing Address Line 2
          <input type="text" name="billing_address_line2" value="<?= htmlspecialchars((string) ($old['billing_address_line2'] ?? '')) ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town <small class="muted prospect-optional" data-show-when="is_prospect=1" hidden>optional for a prospect</small>
          <input type="text" name="billing_city" value="<?= htmlspecialchars((string) ($old['billing_city'] ?? '')) ?>" placeholder="e.g., Birmingham" required data-required-unless-ticked="is_prospect" maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="billing_postcode" value="<?= htmlspecialchars((string) ($old['billing_postcode'] ?? '')) ?>" placeholder="e.g., B1 1AA" maxlength="30">
        </label>
        <label>Billing Country <small class="muted prospect-optional" data-show-when="is_prospect=1" hidden>optional for a prospect</small>
          <input type="text" name="billing_country" value="<?= htmlspecialchars((string) ($old['billing_country'] ?? '')) ?>" placeholder="e.g., United Kingdom" required data-required-unless-ticked="is_prospect" maxlength="100">
        </label>
        <label>VAT / EORI / Tax Reg. No.
          <input type="text" name="vat_eori_tax_no" value="<?= htmlspecialchars((string) ($old['vat_eori_tax_no'] ?? '')) ?>" placeholder="UK: EORI No. | Others: Tax Reg. No." maxlength="100">
        </label>
        <?php // D-441 (2 Dec 2026): required, chosen from the one country list — it decides the destination market. A free-text value from before stays selectable. ?>
        <?php $__cod = (string) ($old['country_of_destination'] ?? ''); $__codList = \App\Helpers\CountryList::names(); ?>
        <label>Country of Destination *
          <select name="country_of_destination" required>
            <option value="">Choose…</option>
            <?php if ($__cod !== '' && !in_array($__cod, $__codList, true)): ?><option value="<?= htmlspecialchars($__cod) ?>" selected><?= htmlspecialchars($__cod) ?> (as entered before — choose from the list)</option><?php endif; ?>
            <?php foreach ($__codList as $__cn): ?><option value="<?= htmlspecialchars($__cn) ?>"<?= $__cod === $__cn ? ' selected' : '' ?>><?= htmlspecialchars($__cn) ?></option><?php endforeach; ?>
          </select>
          <span class="help-line">The usual destination for this client; each order can have its own. It decides the destination market (prices).</span>
        </label>
        <label>Certificate of Origin Type
          <select name="coo_type">
            <option value="">— To Be Confirmed —</option>
            <?php foreach ($cooTypes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= (($old['coo_type'] ?? '') === $o['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
    </fieldset>

    <fieldset>
      <legend>Consignee Details</legend>
      <label><input type="checkbox" id="consignee_same_as_buyer" name="consignee_same_as_buyer" value="1" <?= (!array_key_exists('consignee_same_as_buyer', $old) || $old['consignee_same_as_buyer']) ? 'checked' : '' ?>> Same as Buyer</label>
      <div id="consignee_fields" class="field-grid" style="display:none">
        <label class="full">Consignee Company Name
          <input type="text" name="consignee_name" disabled value="<?= htmlspecialchars((string) ($old['consignee_name'] ?? '')) ?>" placeholder="e.g., ABC Memorial Stones Ltd" maxlength="255">
        </label>
        <label class="full">Address Line 1
          <input type="text" name="consignee_address_line1" disabled value="<?= htmlspecialchars((string) ($old['consignee_address_line1'] ?? '')) ?>" placeholder="Street number and street name" maxlength="255">
        </label>
        <label>Address Line 2
          <input type="text" name="consignee_address_line2" disabled value="<?= htmlspecialchars((string) ($old['consignee_address_line2'] ?? '')) ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town
          <input type="text" name="consignee_city" disabled value="<?= htmlspecialchars((string) ($old['consignee_city'] ?? '')) ?>" placeholder="e.g., Rotterdam" maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="consignee_postcode" disabled value="<?= htmlspecialchars((string) ($old['consignee_postcode'] ?? '')) ?>" placeholder="e.g., 3011 AD" maxlength="30">
        </label>
        <label>Country
          <input type="text" name="consignee_country" disabled value="<?= htmlspecialchars((string) ($old['consignee_country'] ?? '')) ?>" placeholder="e.g., Netherlands" maxlength="100">
        </label>
        <label>VAT / EORI / Tax Reg. No.
          <input type="text" name="consignee_vat_eori_tax_no" disabled value="<?= htmlspecialchars((string) ($old['consignee_vat_eori_tax_no'] ?? '')) ?>" placeholder="UK: EORI No. | Others: Tax Reg. No." maxlength="100">
        </label>
        <label>Contact Person
          <input type="text" name="consignee_contact_person" disabled value="<?= htmlspecialchars((string) ($old['consignee_contact_person'] ?? '')) ?>" placeholder="e.g., Logistics Manager" maxlength="150">
        </label>
        <label>Phone
          <input type="text" name="consignee_phone" disabled value="<?= htmlspecialchars((string) ($old['consignee_phone'] ?? '')) ?>" placeholder="Country code and number, e.g. +[code] [number]" maxlength="30">
        </label>
        <label>Email
          <input type="email" name="consignee_email" disabled value="<?= htmlspecialchars((string) ($old['consignee_email'] ?? '')) ?>" placeholder="e.g., name@example.com" maxlength="190">
        </label>
      </div>
    </fieldset>

    <fieldset>
      <legend>Notify Party</legend>
      <label><input type="checkbox" id="notify_party_same_as_consignee" name="notify_party_same_as_consignee" value="1" <?= (!array_key_exists('notify_party_same_as_consignee', $old) || $old['notify_party_same_as_consignee']) ? 'checked' : '' ?>> Same as Consignee</label>
      <div id="notify_party_fields" class="field-grid" style="display:none">
        <label class="full">Notify Party Name
          <input type="text" name="notify_party" disabled value="<?= htmlspecialchars((string) ($old['notify_party'] ?? '')) ?>" placeholder="e.g., ABC Freight Forwarders Ltd" maxlength="255">
        </label>
        <label class="full">Address Line 1
          <input type="text" name="notify_party_address_line1" disabled value="<?= htmlspecialchars((string) ($old['notify_party_address_line1'] ?? '')) ?>" placeholder="Street number and street name" maxlength="255">
        </label>
        <label>Address Line 2
          <input type="text" name="notify_party_address_line2" disabled value="<?= htmlspecialchars((string) ($old['notify_party_address_line2'] ?? '')) ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town
          <input type="text" name="notify_party_city" disabled value="<?= htmlspecialchars((string) ($old['notify_party_city'] ?? '')) ?>" placeholder="e.g., Rotterdam" maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="notify_party_postcode" disabled value="<?= htmlspecialchars((string) ($old['notify_party_postcode'] ?? '')) ?>" placeholder="e.g., 3011 AD" maxlength="30">
        </label>
        <label>Country
          <input type="text" name="notify_party_country" disabled value="<?= htmlspecialchars((string) ($old['notify_party_country'] ?? '')) ?>" placeholder="e.g., Netherlands" maxlength="100">
        </label>
        <label>Contact Person
          <input type="text" name="notify_party_contact_person" disabled value="<?= htmlspecialchars((string) ($old['notify_party_contact_person'] ?? '')) ?>" placeholder="e.g., Logistics Manager" maxlength="150">
        </label>
        <label>Phone
          <input type="text" name="notify_party_phone" disabled value="<?= htmlspecialchars((string) ($old['notify_party_phone'] ?? '')) ?>" placeholder="Country code and number, e.g. +[code] [number]" maxlength="30">
        </label>
        <label>Email
          <input type="email" name="notify_party_email" disabled value="<?= htmlspecialchars((string) ($old['notify_party_email'] ?? '')) ?>" placeholder="e.g., name@example.com" maxlength="190">
        </label>
      </div>
    </fieldset>

    <fieldset>
      <legend>Contact</legend>
      <div class="field-grid">
        <label>Contact Person
          <input type="text" name="contact_person" value="<?= htmlspecialchars((string) ($old['contact_person'] ?? '')) ?>" placeholder="e.g., Purchasing Manager" maxlength="150">
        </label>
        <label>Email
          <input type="email" name="email" value="<?= htmlspecialchars((string) ($old['email'] ?? '')) ?>" placeholder="e.g., name@example.com" maxlength="190" data-required-if-ticked="is_prospect">
        </label>
        <label>Phone
          <input type="text" name="phone" value="<?= htmlspecialchars((string) ($old['phone'] ?? '')) ?>" placeholder="Country code and number, e.g. +[code] [number]">
        </label>
      </div>
    </fieldset>
    <button type="submit"><?= $duplicateOf ? 'Create Duplicate' : 'Create Client' ?></button>
  </form>
</div>
<script>
(function () {
  function wireSameAs(checkboxId, fieldsId) {
    var checkbox = document.getElementById(checkboxId);
    var container = document.getElementById(fieldsId);
    if (!checkbox || !container) { return; }
    var inputs = container.querySelectorAll('input, textarea, select');
    function apply() {
      var same = checkbox.checked;
      container.style.display = same ? 'none' : '';
      inputs.forEach(function (el) { el.disabled = same; });
    }
    checkbox.addEventListener('change', apply);
    apply();
  }
  wireSameAs('consignee_same_as_buyer', 'consignee_fields');
  wireSameAs('notify_party_same_as_consignee', 'notify_party_fields');
})();
</script>
