<?php
use App\Helpers\Csrf;
$containerTypes = $containerTypes ?? [];
$incoterms = $incoterms ?? [];
$countries = $countries ?? [];
$incotermValue = $submission['incoterm_preference'] ?? '';
$incotermIsOther = $incotermValue !== '' && !in_array($incotermValue, array_column($incoterms, 'code'), true);

// External QA report U-06: same select-plus-hidden-fallback pattern as
// Incoterm above, pre-selecting the submission's already-saved value.
$countryField = function (string $idPrefix, string $name, bool $required, array $countries, string $value): void {
    $req = $required ? 'required' : '';
    $isOther = $value !== '' && $value !== 'Not sure' && !in_array($value, $countries, true);
    ?>
    <select id="<?= $idPrefix ?>_select">
      <option value="">Choose…</option>
      <option value="Not sure" <?= $value === 'Not sure' ? 'selected' : '' ?>>Not sure</option>
      <?php foreach ($countries as $c): ?>
        <option value="<?= htmlspecialchars($c) ?>" <?= $value === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
      <?php endforeach; ?>
      <option value="__other__" <?= $isOther ? 'selected' : '' ?>>Other (not listed) — specify</option>
    </select>
    <input type="text" id="<?= $idPrefix ?>_input" name="<?= $name ?>" value="<?= htmlspecialchars($value) ?>" placeholder="Type the country" style="<?= $isOther ? '' : 'display:none' ?>" <?= $isOther ? '' : 'readonly' ?> <?= $req ?>>
    <?php
};
?>
<div class="card">
  <h1>Correct your quotation request</h1>
  <p class="muted">We haven't reviewed your request yet, so you can still fix anything here. Fields marked * are required.</p>

  <form method="post" action="/quotation-details/edit/<?= htmlspecialchars($token) ?>">
    <?= Csrf::field() ?>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">1</span> Your Details</legend>
      <div class="field-grid">
        <label class="full">Company name, as registered *
          <input type="text" name="company_legal_name" value="<?= htmlspecialchars($submission['company_legal_name']) ?>" placeholder="e.g., Test Company Ltd" required maxlength="255">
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
          <?php $countryField('billing_country', 'billing_country', true, $countries, (string) ($submission['billing_country'] ?? '')); ?>
        </label>
        <label>Contact Person *
          <input type="text" name="contact_person" value="<?= htmlspecialchars($submission['contact_person']) ?>" placeholder="e.g., Purchasing Manager" required maxlength="150">
        </label>
        <label>Email *
          <input type="email" name="email" value="<?= htmlspecialchars($submission['email']) ?>" placeholder="e.g., name@example.com" required>
        </label>
        <label>Phone
          <input type="text" name="phone" value="<?= htmlspecialchars($submission['phone'] ?? '') ?>" placeholder="Country code and number, e.g. +[code] [number]">
        </label>
        <label>Company tax number (VAT, EORI or tax registration) *
          <input type="text" name="vat_eori_tax_no" value="<?= htmlspecialchars($submission['vat_eori_tax_no'] ?? '') ?>" placeholder="e.g., GB123456789" required maxlength="100">
          <small class="muted">In the UK, give your EORI number. In other countries, give your company tax or VAT number.</small>
        </label>
        <label>Country the goods go to *
          <?php $countryField('country_of_destination', 'country_of_destination', true, $countries, (string) ($submission['country_of_destination'] ?? '')); ?>
        </label>
        <label>Port where the goods arrive
          <input type="text" name="port_of_discharge_text" value="<?= htmlspecialchars($submission['port_of_discharge_text'] ?? '') ?>" placeholder="Optional — we can suggest one" maxlength="150">
        </label>
        <label class="full">Certificate of origin you need
          <?php // Owner report (2026-10-26): a dropdown of the real options, so what the client picks is kept exactly. ?>
          <?php $__coo = \App\Repositories\LookupRepository::matchOption(array_column($cooTypes ?? [], 'option_value'), (string) ($submission['coo_type'] ?? '')); ?>
          <select name="coo_type">
            <option value="">Not sure — please confirm with me</option>
            <?php foreach (($cooTypes ?? []) as $__o): ?>
              <option value="<?= htmlspecialchars($__o['option_value']) ?>" <?= $__coo === $__o['option_value'] ? 'selected' : '' ?>><?= htmlspecialchars($__o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
          <small class="muted">A preferential certificate (GSP Form A) can lower import duty in some countries. If you are not sure, ask your customs agent or choose 'Not sure'.</small>
        </label>
      </div>
    </fieldset>

    <fieldset class="intake-step">
      <legend><span class="intake-step-num">2</span> Who receives the goods (consignee)</legend>
      <p class="muted small">The consignee is the company the goods are shipped to. It is often your own company, but not always.</p>
      <?php $consigneeSame = (int) ($submission['consignee_same_as_buyer'] ?? 1) === 1; ?>
      <label><input type="checkbox" id="consignee_same_as_buyer" name="consignee_same_as_buyer" value="1" <?= $consigneeSame ? 'checked' : '' ?>> Same as Buyer (my own company above)</label>
      <div id="consignee_fields" class="field-grid" style="display:none">
        <label class="full">Consignee Company Legal Name
          <input type="text" name="consignee_name" value="<?= htmlspecialchars($submission['consignee_name'] ?? '') ?>" placeholder="e.g., ABC Memorial Stones Ltd" maxlength="255">
        </label>
        <label class="full">Consignee Address Line 1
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
          <?php $countryField('consignee_country', 'consignee_country', false, $countries, (string) ($submission['consignee_country'] ?? '')); ?>
        </label>
        <label>Company tax number (VAT, EORI or tax registration)
          <input type="text" name="consignee_vat_eori_tax_no" value="<?= htmlspecialchars($submission['consignee_vat_eori_tax_no'] ?? '') ?>" placeholder="e.g., GB123456789" maxlength="100">
          <small class="muted">In the UK, give your EORI number. In other countries, give your company tax or VAT number.</small>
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
      <legend><span class="intake-step-num">3</span> How you want the goods shipped</legend>
      <div class="field-grid">
        <label>Delivery terms (Incoterm) *
          <select id="incoterm_select" required>
            <option value="">Choose…</option>
            <?php foreach ($incoterms as $i): ?>
              <option value="<?= htmlspecialchars($i['code']) ?>" <?= $incotermValue === $i['code'] ? 'selected' : '' ?>><?= htmlspecialchars($i['code']) ?></option>
            <?php endforeach; ?>
            <option value="__other__" <?= $incotermIsOther ? 'selected' : '' ?>>Other (not listed) — specify</option>
          </select>
          <input type="text" id="incoterm_preference_input" name="incoterm_preference" value="<?= htmlspecialchars($incotermValue) ?>" placeholder="Type the delivery terms, e.g. DAP" style="<?= $incotermIsOther ? '' : 'display:none' ?>" <?= $incotermIsOther ? '' : 'readonly' ?> maxlength="100">
          <small class="muted">For example FOB: you book the sea freight. CIF: we book freight and insurance to your port.</small>
        </label>
        <label>Container Type
          <select name="container_type_text">
            <option value="">Not sure yet</option>
            <?php foreach ($containerTypes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= ($submission['container_type_text'] ?? '') === $o['option_value'] ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="full">Your reference number
          <input type="text" name="buyer_own_reference" value="<?= htmlspecialchars($submission['buyer_own_reference'] ?? '') ?>" placeholder="Your own reference for this request. If you have none, write NIL." maxlength="100">
        </label>
        <label class="full">Anything else we should know?
          <textarea name="notes" placeholder="Product details, quantities, timeline, etc."><?= htmlspecialchars($submission['notes'] ?? '') ?></textarea>
        </label>
      </div>
    </fieldset>

    <button type="submit">Save Correction</button>
  </form>
</div>
<script>
(function () {
  var checkbox = document.getElementById('consignee_same_as_buyer');
  var container = document.getElementById('consignee_fields');
  if (!checkbox || !container) { return; }
  var inputs = container.querySelectorAll('input, textarea, select');
  function apply() {
    var same = checkbox.checked;
    container.style.display = same ? 'none' : '';
    inputs.forEach(function (el) { el.disabled = same; });
  }
  checkbox.addEventListener('change', apply);
  apply();
})();
(function () {
  var select = document.getElementById('incoterm_select');
  var input = document.getElementById('incoterm_preference_input');
  if (!select || !input) { return; }
  function apply() {
    var isOther = select.value === '__other__';
    input.style.display = isOther ? '' : 'none';
    input.readOnly = !isOther;
    if (!isOther) { input.value = select.value; }
  }
  select.addEventListener('change', apply);
  apply();
})();
function wireCountryField(idPrefix) {
  var select = document.getElementById(idPrefix + '_select');
  var input = document.getElementById(idPrefix + '_input');
  if (!select || !input) { return; }
  function apply() {
    var isOther = select.value === '__other__';
    input.style.display = isOther ? '' : 'none';
    input.readOnly = !isOther;
    if (!isOther) { input.value = select.value; }
  }
  select.addEventListener('change', apply);
  apply();
}
wireCountryField('billing_country');
wireCountryField('country_of_destination');
wireCountryField('consignee_country');
</script>
