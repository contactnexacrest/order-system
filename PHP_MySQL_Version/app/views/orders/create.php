<?php use App\Helpers\Csrf; $old = $old ?? []; ?>
<div class="card page-wide">
  <p class="muted small"><a href="/orders">&larr; Back to Orders</a></p>
  <h1>New Order</h1>
  <form method="post" action="/orders">
    <?= Csrf::field() ?>

    <?php
      // Owner decision (2 Nov 2026, Q-6b): soft ECGC warning for a pre-selected buyer.
      $__ecgcClientId = (int) ($old['client_id'] ?? ($preselectedClientId ?? 0));
      $__ecgcNew = $__ecgcClientId > 0 ? \App\Services\ComplianceTrackingService::ecgcPosition($__ecgcClientId) : null;
    ?>
    <?php if ($__ecgcNew !== null && $__ecgcNew['limit'] !== null && $__ecgcNew['over_limit']): ?>
      <p class="review-banner warn" id="ecgc-new-order-warning">&#9888; <?= !empty($sees['selling']) ? htmlspecialchars($__ecgcNew['warning']) : 'This buyer\'s open orders are already above (or outside) the ECGC-approved credit limit — check with Finance.' ?> You can still create the order.</p>
    <?php endif; ?>
    <fieldset>
      <legend>Client</legend>
      <?php
      // Owner, 14 Nov 2026 (D-375): opened from a client's page ("Create order"), the drop-down offers only that client.
      $__onlyClient = null;
      if (!empty($preselectedClientId)) {
          foreach ($clients as $__c) {
              if ((int) $__c['id'] === (int) $preselectedClientId) {
                  $__onlyClient = $__c;
              }
          }
      }
      $__clientChoices = $__onlyClient !== null ? [$__onlyClient] : $clients;
      ?>
      <label>Client *
        <select name="client_id" required>
          <?php if ($__onlyClient === null): ?><option value="">Choose…</option><?php endif; ?>
          <?php foreach ($__clientChoices as $c): ?>
            <option value="<?= (int) $c['id'] ?>"<?= isset($clientPriceKeys[(int) $c['id']]) ? ' data-price-key="' . htmlspecialchars($clientPriceKeys[(int) $c['id']]) . '"' : '' ?> <?= ((int) $c['id'] === (int) ($old['client_id'] ?? $preselectedClientId)) ? 'selected' : '' ?>>
              <?= htmlspecialchars($c['company_legal_name']) ?> (<?= htmlspecialchars($c['client_unique_number']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php if ($__onlyClient !== null): ?><p class="muted small">Order for this client (opened from the client's page). For another client, start from <a href="/clients">Clients</a>.</p><?php endif; ?>
      <?php if (\App\Services\DivisionService::needsChoiceOnCreate()): // D-257: company level, several active divisions, "All divisions" chosen ?>
      <label>Division *
        <select name="division_id" required>
          <option value="">Choose…</option>
          <?php foreach (\App\Services\DivisionService::active() as $__d): ?>
            <option value="<?= (int) $__d['id'] ?>" <?= (int) ($old['division_id'] ?? 0) === (int) $__d['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $__d['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="help">The order belongs to this division for life.</small>
      </label>
      <?php endif; ?>
    </fieldset>

    <fieldset>
      <legend>Commercial &amp; Shipping Terms</legend>
      <div class="field-grid">
        <label>Incoterm *
          <select name="incoterm_id" id="incoterm-select" required onchange="updateFreightFieldsAvailability(true)">
            <option value="">Choose…</option>
            <?php foreach ($incoterms as $i): ?>
              <option value="<?= (int) $i['id'] ?>" <?= (isset($old['incoterm_id']) && (int) $i['id'] === (int) $old['incoterm_id']) ? 'selected' : '' ?> data-code="<?= htmlspecialchars($i['code']) ?>"><?= htmlspecialchars($i['code']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Port of Loading
          <select name="port_of_loading_id" id="port-of-loading-select" onchange="lookupSailingLeadTime()">
            <?php foreach ($loadingPorts as $p): ?>
              <option value="<?= (int) $p['id'] ?>" <?= isset($old['port_of_loading_id']) ? ((int) $p['id'] === (int) $old['port_of_loading_id'] ? 'selected' : '') : ($p['is_default'] ? 'selected' : '') ?>><?= htmlspecialchars($p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Currency *<small class="muted">(this order's foreign trade currency — everything priced below is in this currency unless marked INR)</small>
          <?php // Owner decision UI-013 (13 Nov 2026): a required drop-down on a create form starts at "Choose…". ?>
          <select name="currency_id" id="order-currency-select" required onchange="updateFreightCurrencyLabels(this)">
            <option value="">Choose…</option>
            <?php foreach ($currencies as $cur): ?>
              <option value="<?= (int) $cur['id'] ?>" data-code="<?= htmlspecialchars($cur['code']) ?>" <?= isset($old['currency_id']) && (int) $cur['id'] === (int) $old['currency_id'] ? 'selected' : '' ?>><?= htmlspecialchars($cur['code']) ?> — <?= htmlspecialchars($cur['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Payment Preset *
          <select name="payment_preset_id" required>
            <option value="">Choose…</option>
            <?php foreach ($paymentPresets as $p): ?>
              <option value="<?= (int) $p['id'] ?>" <?= (isset($old['payment_preset_id']) && (int) $p['id'] === (int) $old['payment_preset_id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['preset_name']) ?> (<?= (float) $p['advance_pct'] ?>% adv / <?= (float) $p['balance_pct'] ?>% bal)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Certificate of Origin Type
          <select name="coo_type">
            <option value="">— To Be Confirmed —</option>
            <?php foreach ($cooTypes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= (($old['coo_type'] ?? '') === $o['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Container Type *
          <select name="container_type" required>
            <option value="">Choose…</option>
            <?php foreach ($containerTypes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= (($old['container_type'] ?? '') === $o['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php // D-441 (2 Dec 2026): each order has its own country of destination (it decides the destination market of its prices). ?>
        <?php $__cod = (string) ($old['country_of_destination'] ?? ''); $__codList = \App\Helpers\CountryList::names(); ?>
        <label>Country of destination <small class="muted">(e.g. a buyer in Pakistan shipping to the USA)</small>
          <select name="country_of_destination">
            <option value="">Same as the client</option>
            <?php if ($__cod !== '' && !in_array($__cod, $__codList, true)): ?><option value="<?= htmlspecialchars($__cod) ?>" selected><?= htmlspecialchars($__cod) ?></option><?php endif; ?>
            <?php foreach ($__codList as $__cn): ?><option value="<?= htmlspecialchars($__cn) ?>"<?= $__cod === $__cn ? ' selected' : '' ?>><?= htmlspecialchars($__cn) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Port of Discharge <small class="muted">(select if it's a repeat port, or type a new one below)</small>
          <select name="port_of_discharge_id" id="port-of-discharge-select" onchange="lookupSailingLeadTime()">
            <option value="">— Type below instead —</option>
            <?php foreach ($dischargePorts as $p): ?>
              <option value="<?= (int) $p['id'] ?>" <?= (isset($old['port_of_discharge_id']) && (int) $p['id'] === (int) $old['port_of_discharge_id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Port of Discharge (new / not listed)
          <input type="text" name="port_of_discharge_text" value="<?= htmlspecialchars((string) ($old['port_of_discharge_text'] ?? '')) ?>" placeholder="Buyer's nominated discharge port" maxlength="150">
        </label>
        <label class="full">Est. Lead Time <small class="muted">(free text, shown on the Quotation)</small>
          <input type="text" name="est_lead_time_text" value="<?= htmlspecialchars((string) ($old['est_lead_time_text'] ?? '')) ?>" placeholder="e.g. 45-60 days from advance receipt" maxlength="255">
        </label>
        <label>Production Lead Time Min (days) <small class="muted">(internal only, not shown on documents)</small>
          <input max="365" type="number" min="0" data-not-more-than="[name=lead_time_max_days]" data-not-more-than-message="The minimum cannot be more than the maximum." name="lead_time_min_days" value="<?= htmlspecialchars((string) ($old['lead_time_min_days'] ?? '')) ?>" placeholder="e.g. 45">
        </label>
        <label>Production Lead Time Max (days) <small class="muted">(internal only, not shown on documents)</small>
          <input max="365" type="number" min="0" name="lead_time_max_days" value="<?= htmlspecialchars((string) ($old['lead_time_max_days'] ?? '')) ?>" placeholder="e.g. 60">
        </label>
        <label>Sailing Lead Time Min (days) <small class="muted">(internal only — auto-suggested from <?= \App\Helpers\PermittedLinks::currentUserMayOpen('/port-routes') ? '<a href="/port-routes" target="_blank">Port Routes</a>' : 'Port Routes' ?> once both ports are picked, still editable)</small>
          <input max="365" type="number" min="0" data-not-more-than="[name=sailing_lead_time_max_days]" data-not-more-than-message="The minimum cannot be more than the maximum." name="sailing_lead_time_min_days" id="sailing-lead-time-min" value="<?= htmlspecialchars((string) ($old['sailing_lead_time_min_days'] ?? '')) ?>" placeholder="e.g. 18">
        </label>
        <label>Sailing Lead Time Max (days) <small class="muted">(internal only, not shown on documents)</small>
          <input max="365" type="number" min="0" name="sailing_lead_time_max_days" id="sailing-lead-time-max" value="<?= htmlspecialchars((string) ($old['sailing_lead_time_max_days'] ?? '')) ?>" placeholder="e.g. 24">
        </label>
      </div>
    </fieldset>

    <fieldset>
      <legend>Estimated Weight &amp; Volume <small class="muted">(shown on QT/PI — actuals confirmed later at Packing List)</small></legend>
      <div class="field-grid">
        <label>Total CBM (m&sup3;)<input data-max-value="10000" data-max-decimals="3" type="text" name="estimated_total_cbm" value="<?= htmlspecialchars((string) ($old['estimated_total_cbm'] ?? '')) ?>" placeholder="e.g. 28.5"></label>
        <label>No. of Packages / Crates<input type="text" name="estimated_package_count" value="<?= htmlspecialchars((string) ($old['estimated_package_count'] ?? '')) ?>" placeholder="e.g. 45 crates" maxlength="50"></label>
        <label>Gross Weight, kg <span class="tag-hint">product + packing</span><input data-max-value="1000000" data-max-decimals="2" type="text" name="estimated_gross_weight_kg" value="<?= htmlspecialchars((string) ($old['estimated_gross_weight_kg'] ?? '')) ?>" placeholder="e.g. 24000"></label>
        <label>Net Weight, kg <span class="tag-hint">product only</span><input data-max-value="1000000" data-max-decimals="2" type="text" data-not-more-than="[name=estimated_gross_weight_kg]" data-not-more-than-message="The net weight cannot be more than the gross weight." name="estimated_net_weight_kg" value="<?= htmlspecialchars((string) ($old['estimated_net_weight_kg'] ?? '')) ?>" placeholder="e.g. 23500"></label>
        <label class="full">Package Type
          <select name="estimated_package_type">
            <?php foreach ($packageTypes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= (($old['estimated_package_type'] ?? '') === $o['option_value']) ? 'selected' : ((($old['estimated_package_type'] ?? '') === '' && $o['is_default']) ? 'selected' : '') ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
    </fieldset>

    <fieldset id="freight-insurance-fieldset"<?= \App\Services\MarineInsurance::formAttributeHtml() ?>>
      <legend>Indicative Freight / Insurance <small class="muted">(printed on the Quotation only for CFR/CIF — not needed for FOB; insurance is CIF only)</small></legend>
      <div class="field-grid">
        <label>Freight (indicative, <span class="muted">in <span id="freight-currency-unit">order currency</span></span>)<input data-max-value="10000000" data-max-decimals="2" type="text" name="indicative_freight_amount" value="<?= htmlspecialchars((string) ($old['indicative_freight_amount'] ?? '')) ?>" placeholder="e.g. 950"></label>
        <label id="insurance-field">Insurance (indicative, <span class="muted">in <span id="insurance-currency-unit">order currency</span></span>)<input data-max-value="10000000" data-max-decimals="2" type="text" name="indicative_insurance_amount" value="<?= htmlspecialchars((string) ($old['indicative_insurance_amount'] ?? '')) ?>" placeholder="e.g. 120"></label>
      </div>
      <p class="muted small">Ocean freight isn't booked yet at this stage, so rates can move before the actual booking. This is the current indicative rate only — the real rate is confirmed by Debit Note once cargo is packed and ready (Stage 6). Ocean freight rates are changing often at the moment, so the rate confirmed at the time of vessel booking may be lower or higher. Freight and insurance are paid in full in advance against the Debit Note, before the vessel is booked.</p>
    </fieldset>

    <fieldset>
      <legend>Products</legend>
      <?php
        // Batch 3 #4 — on a validation failure (e.g. a bad HS code on one line) the old
        // product rows are rebuilt here instead of losing every line the user had typed.
        // Falls back to a single empty row, same as before this feature existed.
        $__oldDescriptions = $old['product_description'] ?? [''];
      ?>
      <div id="product-rows">
        <?php foreach ($__oldDescriptions as $__i => $__desc): ?>
        <div class="product-row">
          <?php $__pickerName = 'product_catalog_id[]'; $__pickerSelected = (int) ($old['product_catalog_id'][$__i] ?? 0); $__pickerSpecSel = (string) ($old['product_spec_json'][$__i] ?? ''); $__pickerOrderId = null; include __DIR__ . '/_product_picker.php'; ?>
          <?php // Owner decision D-385 (18 Nov 2026): "Sold as" — sets the row's HS code, units and finishes.
          $__soldAsName = 'product_hs_spec_id[]'; $__soldAsSelected = (int) ($old['product_hs_spec_id'][$__i] ?? 0); $__soldAsLine = ['hs_code' => (string) ($old['product_hs_code'][$__i] ?? ''), 'hs_override_reason' => (string) ($old['product_hs_override_reason'][$__i] ?? '')];
          $__soldAsReasonName = 'product_hs_override_reason[]'; $__soldAsReason = (string) ($old['product_hs_override_reason'][$__i] ?? ''); include __DIR__ . '/_sold_as.php'; ?>
          <label>Description *<input type="text" name="product_description[]" required value="<?= htmlspecialchars((string) $__desc) ?>" placeholder="e.g. Granite Memorial Headstone"></label>
          <?php // Owner decision D-270 (point 25): the piece size the line's price is converted with; it fills the Dimensions text. ?>
          <label>Length (cm)<input type="text" inputmode="decimal" name="product_piece_length_cm[]" data-piece-size="length" data-max-decimals="2" data-max-value="10000" value="<?= htmlspecialchars((string) ($old['product_piece_length_cm'][$__i] ?? '')) ?>" placeholder="e.g. 180"></label>
          <label>Width (cm)<input type="text" inputmode="decimal" name="product_piece_width_cm[]" data-piece-size="width" data-max-decimals="2" data-max-value="10000" value="<?= htmlspecialchars((string) ($old['product_piece_width_cm'][$__i] ?? '')) ?>" placeholder="e.g. 80"></label>
          <label>Thickness (cm)<input type="text" inputmode="decimal" name="product_piece_thickness_cm[]" data-piece-size="thickness" data-max-decimals="2" data-max-value="10000" value="<?= htmlspecialchars((string) ($old['product_piece_thickness_cm'][$__i] ?? '')) ?>" placeholder="e.g. 13"></label>
          <label>Dimensions <small class="muted">(prints on the documents — follows the three sizes; your own wording is kept)</small><input type="text" name="product_dimensions[]" value="<?= htmlspecialchars((string) ($old['product_dimensions'][$__i] ?? '')) ?>" placeholder="e.g. 180 × 80 × 13 cm"></label>
          <?php // D-357: a line picked from Products takes its finish from the Surface finish option above — this box is for lines typed by hand. ?>
          <p class="muted small finish-from-option" data-finish-note hidden>Finish: the one chosen in the options above (Surface finish).</p>
          <label data-finish-box>Finish
            <select name="product_finish[]">
              <?php $__finishVal = (string) ($old['product_finish'][$__i] ?? ''); ?>
              <option value="">—</option>
              <?php foreach ($surfaceFinishes as $o): ?>
                <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= ($__finishVal === $o['option_value'] || ($__finishVal === '' && $o['is_default'])) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php // Owner decision D-339: No. of pieces — with the size given in CBM / SQM / SQFT the Qty is worked out from it (PCS: the Qty is the pieces). ?>
          <label>No. of pieces<input type="text" inputmode="numeric" name="product_pieces_count[]" data-pieces-count maxlength="7" value="<?= htmlspecialchars((string) ($old['product_pieces_count'][$__i] ?? '')) ?>" placeholder="e.g. 25"></label>
          <?php // Owner decision item 10a: at most 1,000,000 in any unit; above about 20 containers of the unit only with "I confirm this quantity" (app.js and the server). ?>
          <label>Qty<input type="text" name="product_quantity[]" data-max-decimals="3" data-max-value="1000000" data-min-exclusive="0" data-min-exclusive-message="The quantity must be more than 0."<?= \App\Services\QuantityLimits::fieldAttributes('product_unit[]') ?> value="<?= htmlspecialchars((string) ($old['product_quantity'][$__i] ?? '')) ?>" placeholder="e.g. 100"><small class="muted qty-worked-out" aria-live="polite"></small></label>
          <?php $__confirmQty = (string) ($old['product_confirm_large_quantity'][$__i] ?? '') === '1'; ?>
          <input type="hidden" name="product_confirm_large_quantity[]" value="<?= $__confirmQty ? '1' : '0' ?>">
          <label class="checkbox-row" data-confirm-tick-box><input type="checkbox" data-confirm-tick="product_confirm_large_quantity[]" <?= $__confirmQty ? 'checked' : '' ?>> I confirm this quantity</label>
          <label>Size note <small class="muted">(only when no size is given)</small><input type="text" name="product_size_note[]" maxlength="200" value="<?= htmlspecialchars((string) ($old['product_size_note'][$__i] ?? '')) ?>" placeholder="e.g. Random sizes, as available"></label>
          <label>Unit
            <select name="product_unit[]">
              <?php $__unitVal = (string) ($old['product_unit'][$__i] ?? ''); ?>
              <?php foreach ($units as $o): // D-385: data-unit-kind — the units a Sold as allows ?>
                <option value="<?= htmlspecialchars($o['option_value']) ?>" data-unit-kind="<?= htmlspecialchars((string) \App\Services\LineUnits::canonical((string) $o['option_value'])) ?>" <?= ($__unitVal === $o['option_value'] || ($__unitVal === '' && $o['is_default'])) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Unit Price<input type="text" name="product_unit_price[]" data-max-decimals="2" data-max-value="999999999999.99" value="<?= htmlspecialchars((string) ($old['product_unit_price'][$__i] ?? '')) ?>" placeholder="e.g. 45.00" data-floor-show></label>
          <p class="line-pieces-summary small" aria-live="polite" hidden></p>
          <label>HS Code <small class="muted">(with a Sold as, it comes from it)</small><input type="text" name="product_hs_code[]" class="line-hs-code" value="<?= htmlspecialchars((string) ($old['product_hs_code'][$__i] ?? '')) ?>" list="hs_code_list" data-in-list="hs_code_list" data-in-list-message="Pick an HS code from the HS Code Master List." placeholder="Type to search…" autocomplete="off" required></label>
          <div class="product-row-actions">
            <button type="button" class="btn-sm btn-secondary duplicate-row" title="Clone this line with its values — handy when only the name or dimensions differ">Duplicate</button>
            <button type="button" class="remove-row" onclick="this.closest('.product-row').remove()">&times;</button>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="btn-row"><button type="button" class="btn-secondary btn-sm" id="add-product-row">+ Add product line</button></div>
      <datalist id="hs_code_list">
        <?php foreach ($hsCodes as $hc): ?>
          <option value="<?= htmlspecialchars($hc['code']) ?>"><?= htmlspecialchars($hc['description']) ?></option>
        <?php endforeach; ?>
      </datalist>
      <?php if (empty($hsCodes)): ?>
        <p class="muted small">No HS codes on the master list yet — <a href="/hs-codes">add one</a> before creating this order.</p>
      <?php endif; ?>
    </fieldset>

    <fieldset>
      <legend>Special Requirements/Instructions</legend>
      <textarea name="special_requirements" rows="2" placeholder="e.g. Fragile items — extra cushioning required in crate" aria-label="Special requirements"><?= htmlspecialchars((string) ($old['special_requirements'] ?? '')) ?></textarea>
    </fieldset>

    <fieldset>
      <legend>Annexure A</legend>
      <label><input type="checkbox" name="include_annexure_a" value="1" <?= !empty($old['include_annexure_a']) ? 'checked' : '' ?> style="display:inline-block;width:auto;"> Include Annexure A — Product Technical Specifications
        <small class="muted">Referenced from the Quotation/PI/OC/Buyer PO as an attached, integral document. Manage its product entries and images from the order page once this order is created.</small>
      </label>
    </fieldset>

    <button type="submit">Create Order</button>
  </form>
</div>
<?php include __DIR__ . '/_product_picker_js.php'; ?>
<script>
// 90-item backlog #67: the Freight/Insurance hints used to say the literal
// placeholder text "order currency" instead of the actual currency the
// staff member just picked above — reflect the selected <option>'s
// data-code live, since the order hasn't been saved yet at this screen.
function updateFreightCurrencyLabels(selectEl) {
  var opt = selectEl.options[selectEl.selectedIndex];
  var code = (opt && opt.getAttribute('data-code')) || 'order currency';
  var freightLabel = document.getElementById('freight-currency-unit');
  var insuranceLabel = document.getElementById('insurance-currency-unit');
  if (freightLabel) { freightLabel.textContent = code; }
  if (insuranceLabel) { insuranceLabel.textContent = code; }
}
updateFreightCurrencyLabels(document.getElementById('order-currency-select'));

// User report: Freight/Insurance is only ever relevant when the seller
// is on the hook for it (CFR/CIF etc.) — under FOB the buyer arranges
// and pays freight directly, so these fields have nothing to record.
// Hiding and disabling the whole <fieldset> (rather than each input)
// takes the section off the page and its inputs out of the form
// submission in one place. Matches the app's
// own is_fob rule everywhere else: strtoupper(incoterm_code) === 'FOB'.
function updateFreightFieldsAvailability(clearOnDisable) {
  var incotermSelect = document.getElementById('incoterm-select');
  var fieldset = document.getElementById('freight-insurance-fieldset');
  if (!incotermSelect || !fieldset) { return; }
  var opt = incotermSelect.options[incotermSelect.selectedIndex];
  var code = ((opt && opt.getAttribute('data-code')) || '').toUpperCase();
  var isFob = code === 'FOB';
  // Owner request: not shown at all for FOB (hidden), and disabled so its
  // inputs are left out of the submission.
  fieldset.hidden = isFob;
  fieldset.disabled = isFob;
  // QA Round 5, Q-R5-2: under Incoterms 2020 only a CIF seller insures —
  // on FOB and CFR the buyer arranges insurance, so the field is CIF-only.
  var insuranceField = document.getElementById('insurance-field');
  if (insuranceField) {
    var noInsurance = code !== 'CIF';
    var insuranceOnly = insuranceField.querySelector('input');
    // style.display, not just hidden: the sitewide label rule sets display:block.
    insuranceField.hidden = noInsurance;
    insuranceField.style.display = noInsurance ? 'none' : '';
    if (insuranceOnly) {
      insuranceOnly.disabled = noInsurance;
      if (noInsurance && clearOnDisable) { insuranceOnly.value = ''; }
    }
  }
  if (isFob && clearOnDisable) {
    var freightInput = fieldset.querySelector('input[name="indicative_freight_amount"]');
    var insuranceInput = fieldset.querySelector('input[name="indicative_insurance_amount"]');
    if (freightInput) { freightInput.value = ''; }
    if (insuranceInput) { insuranceInput.value = ''; }
  }
}
// Page load: just set the disabled state — don't clear a value the user
// (or a failed-validation resubmit) already has sitting in the field.
updateFreightFieldsAvailability(false);

// 90-item backlog item 15: once both ports are picked, offer (never
// force — the fields stay freely editable) a sailing lead-time suggestion
// from the Port Routes reference document. Only fills in currently-blank
// fields, so it never clobbers a value staff already typed.
function lookupSailingLeadTime() {
  var fromSel = document.getElementById('port-of-loading-select');
  var toSel = document.getElementById('port-of-discharge-select');
  var minField = document.getElementById('sailing-lead-time-min');
  var maxField = document.getElementById('sailing-lead-time-max');
  if (!fromSel || !toSel || !minField || !maxField) { return; }
  var from = fromSel.value;
  var to = toSel.value;
  if (!from || !to) { return; }
  fetch('/port-routes/lookup?from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to))
    .then(function (res) { return res.json(); })
    .then(function (data) {
      if (data && data.found) {
        if (minField.value === '') { minField.value = data.min; }
        if (maxField.value === '') { maxField.value = data.max; }
      }
    })
    .catch(function () { /* best-effort suggestion only — a failed lookup never blocks the form */ });
}

// UI-004: a copy of the first line is kept from page load, so "+ Add product line" still
// works after every line has been removed with ×.
var productRowTemplate = document.getElementById('product-rows').firstElementChild.cloneNode(true);
document.getElementById('add-product-row').addEventListener('click', function () {
  var rows = document.getElementById('product-rows');
  var clone = (rows.firstElementChild || productRowTemplate).cloneNode(true);
  clone.querySelectorAll('input').forEach(function (el) { el.value = ''; });
  // Item 10a: a new row starts without "I confirm this quantity".
  clone.querySelectorAll('[data-confirm-tick]').forEach(function (el) { el.checked = false; });
  clone.querySelectorAll('[name="product_confirm_large_quantity[]"]').forEach(function (el) { el.value = '0'; });
  clone.querySelectorAll('select.product-picker').forEach(function (el) { el.selectedIndex = 0; });
  // D-385: a new row starts without a Sold as (every specification offered, every unit, an HS code typed or picked).
  clone.querySelectorAll('select.sold-as-select').forEach(function (el) { el.selectedIndex = 0; el.required = false; Array.prototype.forEach.call(el.options, function (o) { o.hidden = false; o.disabled = false; }); });
  clone.querySelectorAll('[data-sold-as-hs], [data-hs-override-reason]').forEach(function (el) { el.hidden = true; });
  clone.querySelectorAll('select[name="product_unit[]"] option').forEach(function (o) { o.hidden = false; o.disabled = false; });
  clone.querySelectorAll('.line-hs-code').forEach(function (el) { el.readOnly = false; });
  clone.querySelectorAll('.product-picker-hint').forEach(function (el) { el.textContent = ''; });
  // D-271 (point 13): a new row starts without the first row's options.
  clone.querySelectorAll('.spec-options').forEach(function (el) { el.innerHTML = ''; });
  // D-339: a new row starts with a typed Qty and no pieces summary.
  clone.querySelectorAll('.qty-auto').forEach(function (el) { el.readOnly = false; el.classList.remove('qty-auto'); });
  clone.querySelectorAll('.qty-worked-out, .line-pieces-summary, .floor-note').forEach(function (el) { el.textContent = ''; });
  clone.querySelectorAll('.line-pieces-summary').forEach(function (el) { el.hidden = true; });
  // D-357: a new row is typed by hand until a product is picked — the Finish box shows again.
  clone.querySelectorAll('[data-finish-box]').forEach(function (el) { el.hidden = false; });
  clone.querySelectorAll('[data-finish-note]').forEach(function (el) { el.hidden = true; });
  rows.appendChild(clone);
});
// Point 6 — same idea as the "Duplicate" button on the post-confirmation
// edit screen, but client-side since these rows aren't saved yet: clone a
// line WITH its values, for when only the name or dimensions differ and
// retyping everything else would be pointless.
document.getElementById('product-rows').addEventListener('click', function (e) {
  if (!e.target.classList.contains('duplicate-row')) return;
  var sourceRow = e.target.closest('.product-row');
  var clone = sourceRow.cloneNode(true);
  // Owner, 12 Nov 2026: a copy is an exact copy. cloneNode keeps typed boxes but not the
  // drop-down choices, ticks or text areas — copy every field's current value across.
  var from = sourceRow.querySelectorAll('select, input, textarea');
  var to = clone.querySelectorAll('select, input, textarea');
  for (var i = 0; i < from.length && i < to.length; i++) {
    if (to[i].type === 'checkbox' || to[i].type === 'radio') { to[i].checked = from[i].checked; }
    else if (to[i].type !== 'file') { to[i].value = from[i].value; }
  }
  document.getElementById('product-rows').appendChild(clone);
  // Let the worked-out Qty, floor note and summary refresh on the copy. Only typed boxes are
  // nudged: a "change" on the product drop-down would refill the line from the product.
  clone.querySelectorAll('input').forEach(function (el) {
    if (el.type !== 'file' && el.type !== 'hidden' && el.type !== 'checkbox' && el.type !== 'radio') { el.dispatchEvent(new Event('input', { bubbles: true })); }
  });
});
</script>
<?php // D-402: the calculated insurance on CIF orders. ?>
<?php include __DIR__ . '/_insurance_calc_js.php'; ?>
