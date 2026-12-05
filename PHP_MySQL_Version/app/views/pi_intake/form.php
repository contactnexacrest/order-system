<?php
use App\Helpers\Csrf;
$incoterms = $incoterms ?? [];
$incotermValue = $submission['incoterm_confirmed'] ?? '';
$incotermIsOther = $incotermValue !== '' && !in_array($incotermValue, array_column($incoterms, 'code'), true);
?>
<div class="card">
  <h1>Your details for the proforma invoice</h1>
  <p class="muted">Order <?= htmlspecialchars($submission['order_reference']) ?> — <?= htmlspecialchars($submission['client_company_legal_name']) ?></p>
  <p class="muted">You already agreed the products in your quotation. Here you confirm the exact names and addresses for your shipping documents. We will send your proforma invoice within 24 hours.</p>
  <div class="intake-summary">
    <span>&#128203; 6 short sections</span>
    <span>&#9989; Fields marked * are required</span>
    <span>&#9999; Your Details are pre-filled from your Quotation — please review and correct if needed</span>
    <span>&#128274; Confirm exactly as it should appear on official documents</span>
  </div>

  <form method="post" action="/pi-details/<?= htmlspecialchars($token) ?>">
    <?= Csrf::field() ?>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">1</span> Your Details</legend>
      <div class="field-grid">
        <label class="full">Company name, as registered *
          <input type="text" name="company_legal_name" value="<?= htmlspecialchars($submission['company_legal_name'] ?? '') ?>" placeholder="Exact legal name, no abbreviations" required maxlength="255">
        </label>
        <label class="full">Billing Address Line 1 *
          <input type="text" name="billing_address_line1" value="<?= htmlspecialchars($submission['billing_address_line1'] ?? '') ?>" placeholder="Street number and street name" required maxlength="255">
        </label>
        <label>Address Line 2
          <input type="text" name="billing_address_line2" value="<?= htmlspecialchars($submission['billing_address_line2'] ?? '') ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town *
          <input type="text" name="billing_city" value="<?= htmlspecialchars($submission['billing_city'] ?? '') ?>" placeholder="e.g., Rotterdam" required maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="billing_postcode" value="<?= htmlspecialchars($submission['billing_postcode'] ?? '') ?>" placeholder="e.g., 3011 AD" maxlength="30">
        </label>
        <label>Country *
          <input type="text" name="billing_country" value="<?= htmlspecialchars($submission['billing_country'] ?? '') ?>" placeholder="e.g., Netherlands" required maxlength="100">
        </label>
        <label>Contact Person *
          <input type="text" name="contact_person" value="<?= htmlspecialchars($submission['contact_person'] ?? '') ?>" placeholder="e.g., Purchasing Manager" required maxlength="150">
        </label>
        <label>Email *
          <input type="email" name="email" value="<?= htmlspecialchars($submission['email'] ?? '') ?>" placeholder="e.g., name@example.com" required>
        </label>
        <label>Phone *
          <input type="text" name="phone" value="<?= htmlspecialchars($submission['phone'] ?? '') ?>" placeholder="Country code and number, e.g. +[code] [number]" required>
        </label>
        <label>Company tax number (VAT, EORI or tax registration) *
          <input type="text" name="vat_eori_tax_no" value="<?= htmlspecialchars($submission['vat_eori_tax_no'] ?? '') ?>" placeholder="UK: your EORI number. Other countries: your company tax number" required maxlength="100">
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">2</span> Who receives the goods (consignee)</legend>
      <p class="muted small">The consignee is the company that receives the goods. Its name goes on the bill of lading (the shipping document). It is often your own company, but not always.</p>
      <?php $consigneeSame = (int) ($submission['consignee_same_as_buyer'] ?? 1) === 1; ?>
      <label><input type="checkbox" id="consignee_same_as_buyer" name="consignee_same_as_buyer" value="1" <?= $consigneeSame ? 'checked' : '' ?>> Same as Buyer (my own company above)</label>
      <div id="consignee_fields" class="field-grid" style="display:none">
        <label class="full">Consignee Company Legal Name
          <input type="text" name="consignee_name" value="<?= htmlspecialchars($submission['consignee_name'] ?? '') ?>" placeholder="e.g., ABC Memorial Stones Ltd" maxlength="255">
        </label>
        <label class="full">Address Line 1
          <input type="text" name="consignee_address_line1" value="<?= htmlspecialchars($submission['consignee_address_line1'] ?? '') ?>" placeholder="Street number and street name" maxlength="255">
        </label>
        <label>Address Line 2
          <input type="text" name="consignee_address_line2" value="<?= htmlspecialchars($submission['consignee_address_line2'] ?? '') ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town
          <input type="text" name="consignee_city" value="<?= htmlspecialchars($submission['consignee_city'] ?? '') ?>" placeholder="e.g., Rotterdam" maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="consignee_postcode" value="<?= htmlspecialchars($submission['consignee_postcode'] ?? '') ?>" placeholder="e.g., 3011 AD" maxlength="30">
        </label>
        <label>Country
          <input type="text" name="consignee_country" value="<?= htmlspecialchars($submission['consignee_country'] ?? '') ?>" placeholder="e.g., Netherlands" maxlength="100">
        </label>
        <label>Company tax number (VAT, EORI or tax registration)
          <input type="text" name="consignee_vat_eori_tax_no" value="<?= htmlspecialchars($submission['consignee_vat_eori_tax_no'] ?? '') ?>" placeholder="UK: your EORI number. Other countries: your company tax number" maxlength="100">
        </label>
        <label>Contact Person
          <input type="text" name="consignee_contact_person" value="<?= htmlspecialchars($submission['consignee_contact_person'] ?? '') ?>" placeholder="e.g., Logistics Manager" maxlength="150">
        </label>
        <label>Phone
          <input type="text" name="consignee_phone" value="<?= htmlspecialchars($submission['consignee_phone'] ?? '') ?>" placeholder="Country code and number, e.g. +[code] [number]" maxlength="30">
        </label>
        <label>Email
          <input type="email" name="consignee_email" value="<?= htmlspecialchars($submission['consignee_email'] ?? '') ?>" placeholder="e.g., name@example.com" maxlength="190">
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">3</span> Who to tell when the goods arrive (notify party)</legend>
      <p class="muted small">The company the shipping line tells when the goods arrive. This is usually your freight forwarder or customs agent. It can be different from the consignee.</p>
      <?php $notifySame = (int) ($submission['notify_party_same_as_consignee'] ?? 1) === 1; ?>
      <label><input type="checkbox" id="notify_party_same_as_consignee" name="notify_party_same_as_consignee" value="1" <?= $notifySame ? 'checked' : '' ?>> Same as Consignee</label>
      <div id="notify_party_fields" class="field-grid" style="display:none">
        <label class="full">Notify Party Name
          <input type="text" name="notify_party" value="<?= htmlspecialchars($submission['notify_party'] ?? '') ?>" placeholder="e.g., ABC Freight Forwarders Ltd" maxlength="255">
        </label>
        <label class="full">Address Line 1
          <input type="text" name="notify_party_address_line1" value="<?= htmlspecialchars($submission['notify_party_address_line1'] ?? '') ?>" placeholder="Street number and street name" maxlength="255">
        </label>
        <label>Address Line 2
          <input type="text" name="notify_party_address_line2" value="<?= htmlspecialchars($submission['notify_party_address_line2'] ?? '') ?>" placeholder="Area / district — if applicable" maxlength="255">
        </label>
        <label>City / Town
          <input type="text" name="notify_party_city" value="<?= htmlspecialchars($submission['notify_party_city'] ?? '') ?>" placeholder="e.g., Rotterdam" maxlength="100">
        </label>
        <label>Postcode
          <input type="text" name="notify_party_postcode" value="<?= htmlspecialchars($submission['notify_party_postcode'] ?? '') ?>" placeholder="e.g., 3011 AD" maxlength="30">
        </label>
        <label>Country
          <input type="text" name="notify_party_country" value="<?= htmlspecialchars($submission['notify_party_country'] ?? '') ?>" placeholder="e.g., Netherlands" maxlength="100">
        </label>
        <label>Contact Person
          <input type="text" name="notify_party_contact_person" value="<?= htmlspecialchars($submission['notify_party_contact_person'] ?? '') ?>" placeholder="e.g., Logistics Manager" maxlength="150">
        </label>
        <label>Phone
          <input type="text" name="notify_party_phone" value="<?= htmlspecialchars($submission['notify_party_phone'] ?? '') ?>" placeholder="Country code and number, e.g. +[code] [number]" maxlength="30">
        </label>
        <label>Email
          <input type="email" name="notify_party_email" value="<?= htmlspecialchars($submission['notify_party_email'] ?? '') ?>" placeholder="e.g., name@example.com" maxlength="190">
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">4</span> Shipping Details</legend>
      <div class="field-grid">
        <label>Port where the goods arrive *
          <input type="text" name="port_of_discharge_text" value="<?= htmlspecialchars($submission['port_of_discharge_text'] ?? '') ?>" placeholder="e.g. Rotterdam" required maxlength="150">
        </label>
        <?php // D-441 (2 Dec 2026): chosen from the one country list. A free-text value from before stays selectable. ?>
        <?php $__cod = (string) ($submission['country_of_destination'] ?? ''); $__codList = \App\Helpers\CountryList::names(); ?>
        <label>Country of Final Destination *
          <select name="country_of_destination" required>
            <option value="">Choose…</option>
            <?php if ($__cod !== '' && !in_array($__cod, $__codList, true)): ?><option value="<?= htmlspecialchars($__cod) ?>" selected><?= htmlspecialchars($__cod) ?></option><?php endif; ?>
            <?php foreach ($__codList as $__cn): ?><option value="<?= htmlspecialchars($__cn) ?>"<?= $__cod === $__cn ? ' selected' : '' ?>><?= htmlspecialchars($__cn) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Delivery terms (Incoterm) *
          <select id="incoterm_select" required>
            <option value="">Choose…</option>
            <?php foreach ($incoterms as $i): ?>
              <option value="<?= htmlspecialchars($i['code']) ?>" <?= $incotermValue === $i['code'] ? 'selected' : '' ?>><?= htmlspecialchars($i['code']) ?></option>
            <?php endforeach; ?>
            <option value="__other__" <?= $incotermIsOther ? 'selected' : '' ?>>Other (not listed) — specify</option>
          </select>
          <input type="text" id="incoterm_confirmed_input" name="incoterm_confirmed" value="<?= htmlspecialchars($incotermValue) ?>" placeholder="Type the delivery terms, e.g. DAP" style="<?= $incotermIsOther ? '' : 'display:none' ?>" <?= $incotermIsOther ? '' : 'readonly' ?> maxlength="100">
          <small class="muted">For example FOB: you book the sea freight. CIF: we book freight and insurance to your port.</small>
        </label>
        <label>Container Type
          <input type="text" name="container_type_text" value="<?= htmlspecialchars($submission['container_type_text'] ?? '') ?>" placeholder="Leave empty to keep the one in your quotation" maxlength="100">
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">5</span> Payment Terms &amp; Order Confirmation</legend>
      <div class="field-grid">
        <label class="full">Please confirm the payment terms from your quotation *
          <textarea name="payment_terms_confirmation" placeholder="<?= htmlspecialchars($paymentTermsPlaceholder) ?>" required><?= htmlspecialchars($submission['payment_terms_confirmation'] ?? $paymentTermsPlaceholder) ?></textarea>
        </label>
        <label class="full">Which quotation are you accepting? (quotation number) *
          <textarea name="quotation_acceptance_reference" placeholder="<?= htmlspecialchars($quotationAcceptancePlaceholder) ?>" required><?= htmlspecialchars($submission['quotation_acceptance_reference'] ?? $quotationAcceptancePlaceholder) ?></textarea>
        </label>
        <label>Certificate of origin you need <span class="info-bubble" tabindex="0" title="This certificate shows the country where the goods were made. Customs often ask for it. GSP Form A can lower your import duty if your country is part of the scheme. Non-preferential is the standard certificate. If you are not sure, leave it empty and we will check with you.">&#9432;</span>
          <?php // Owner report (2026-10-26): a dropdown of the real options, so what the client picks is kept exactly. ?>
          <?php $__coo = \App\Repositories\LookupRepository::matchOption(array_column($cooTypes ?? [], 'option_value'), (string) ($submission['coo_type'] ?? '')); ?>
          <select name="coo_type">
            <option value="">Not sure — please confirm with me</option>
            <?php foreach (($cooTypes ?? []) as $__o): ?>
              <option value="<?= htmlspecialchars($__o['option_value']) ?>" <?= $__coo === $__o['option_value'] ? 'selected' : '' ?>><?= htmlspecialchars($__o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Your purchase order or reference number
          <input type="text" name="buyer_po_ref" value="<?= htmlspecialchars($submission['buyer_po_ref'] ?? '') ?>" placeholder="If you have none, write NIL">
        </label>
        <label class="full">Any special document needs?
          <textarea name="special_document_requirements" placeholder="e.g. None, or: commercial invoice must be legalised by the consulate"><?= htmlspecialchars($submission['special_document_requirements'] ?? '') ?></textarea>
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">6</span> Confirmation</legend>
      <div class="intake-note">
        <strong>After you send this form, these details are locked.</strong> Neither you nor NexaCrest can change them in the normal way. If something is wrong later, we have to set up your company again from the start. There is no edit button.
      </div>
      <label><input type="checkbox" name="confirm_lock" value="1" required> I confirm the above is correct and understand it will be locked.</label>
    </fieldset>

    <button type="submit">Send my details</button>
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

  var incotermSelect = document.getElementById('incoterm_select');
  var incotermInput = document.getElementById('incoterm_confirmed_input');
  if (incotermSelect && incotermInput) {
    var applyIncoterm = function () {
      var isOther = incotermSelect.value === '__other__';
      incotermInput.style.display = isOther ? '' : 'none';
      incotermInput.readOnly = !isOther;
      if (!isOther) { incotermInput.value = incotermSelect.value; }
    };
    incotermSelect.addEventListener('change', applyIncoterm);
    applyIncoterm();
  }
})();
</script>
