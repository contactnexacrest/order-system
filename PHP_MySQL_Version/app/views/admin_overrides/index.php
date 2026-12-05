<?php use App\Helpers\Csrf; ?>
<div class="card page-wide">
  <h1>Admin overrides</h1>
  <p class="muted">Changes the reference numbers and the standard wording of documents. Every edit below needs a reason and a confirmation click, and is logged in the Audit Log (who, when, field, old value, new value, reason). Nothing here can be undone through this screen — only a further edit changes a value back.</p>
  <p class="muted small">&#128274; <strong>Protected</strong> items are locked against accidental edits — click <em>Unlock</em> before changing them. Protecting or unprotecting an item is a separate, peer-approved request: see <a href="/admin/field-protection">Field Protection</a>.</p>

  <?php // D-472 (5 Dec 2026, Settings audit s3): one tab per subject — no stacked sections. ?>
  <div class="staff-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist" aria-label="Admin overrides">
      <button type="button" class="tab-btn" data-tab-target="tab-reference-numbers" aria-selected="true">Reference numbers</button>
      <button type="button" class="tab-btn" data-tab-target="tab-terms" aria-selected="false">Terms, legal terms &amp; definitions</button>
      <button type="button" class="tab-btn" data-tab-target="tab-payment-presets" aria-selected="false">Payment presets</button>
    </div>

    <div id="tab-reference-numbers" data-page-tab-panel>
    <h2>Reference numbers</h2>
    <p class="muted small">Changing a format only affects references minted <em>after</em> the change — already-generated documents keep the reference they were given.</p>
    <form method="post" action="/admin/overrides/document-types" onsubmit="return confirmOverride(this, 'document reference formats');">
      <?= Csrf::field() ?>
      <table class="list">
        <tr><th>Document</th><th>Reference format</th><th>Reviewers needed</th></tr>
        <?php foreach ($documentTypes as $dt): ?>
        <tr>
          <td><?= htmlspecialchars($dt['name']) ?><br><small class="muted"><?= htmlspecialchars($dt['code']) ?></small></td>
          <td><input type="text" name="ref_format[<?= (int) $dt['id'] ?>]" value="<?= htmlspecialchars($dt['ref_format'] ?? '') ?>" placeholder="(none)" aria-label="Reference format" maxlength="100"></td>
          <td><input type="text" name="min_reviewers[<?= (int) $dt['id'] ?>]" value="<?= (int) $dt['min_reviewers_default'] ?>" placeholder="e.g., 2" style="width:4rem" aria-label="Reviewers needed"></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <label>Reason for this change * <textarea name="reason" class="override-reason" rows="2" placeholder="e.g., Correcting a data-entry typo" required></textarea></label>
      <button type="submit" class="btn-sm">Save reference numbers</button>
    </form>
    </div>

    <div id="tab-terms" data-page-tab-panel>
    <h2>Terms, legal terms &amp; definitions</h2>
    <p class="muted small">The three groups are one form and are saved together with one reason. Each prints in a different place on buyer-facing documents: the numbered Terms &amp; Conditions list, the red Legal Terms box and the blue Definitions box.</p>
    <p class="small">Go to: <a href="#tc-standard">Terms &amp; Conditions</a> · <a href="#tc-legal-terms">Legal terms</a> · <a href="#tc-definitions">Definitions</a></p>
    <form method="post" action="/admin/overrides/tc-clauses" onsubmit="return confirmOverride(this, 'T&amp;C clause text');">
      <?= Csrf::field() ?>

      <h3 id="tc-standard">Terms &amp; Conditions <span class="muted small">(numbered list)</span></h3>
      <?php foreach ($tcClausesStandard as $c): ?>
        <fieldset class="<?= $c['is_protected'] ? 'protected-row' : '' ?>">
          <legend>
            <?php if ($c['is_protected']): ?><span class="lock-icon" title="Protected — unlock to edit">&#128274;</span><?php endif; ?>
            <?= htmlspecialchars($c['clause_number'] ?? '—') ?>
            <?= $c['is_locked'] ? '<span class="badge badge-sensitive">mandatory clause</span>' : '' ?>
            <?php if ($c['is_protected']): ?><span class="badge badge-protected">protected</span><?php endif; ?>
            <?php if (!empty($c['clause_set'])): ?><span class="badge" title="D-257: prints only on orders whose product category uses this clause set">only for: <?= htmlspecialchars(implode(', ', array_map(static fn ($k) => \App\Repositories\ProductCategoryRepository::TC_CLAUSE_SETS[trim($k)] ?? trim($k), explode(',', (string) $c['clause_set'])))) ?></span><?php endif; ?>
          </legend>
          <div class="field-grid">
            <label>Title
              <input type="text" name="clause_title[<?= (int) $c['id'] ?>]" value="<?= htmlspecialchars($c['clause_title']) ?>" placeholder="e.g., Force Majeure" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?> maxlength="255">
            </label>
            <label class="full">Text
              <div class="md-toolbar">
                <button type="button" class="btn-sm md-btn" data-wrap="**" title="Bold" <?= $c['is_protected'] ? 'disabled' : '' ?>><strong>B</strong></button>
                <button type="button" class="btn-sm md-btn" data-wrap="*" title="Italic" <?= $c['is_protected'] ? 'disabled' : '' ?>><em>I</em></button>
                <button type="button" class="btn-sm md-btn" data-wrap="_" title="Underline" <?= $c['is_protected'] ? 'disabled' : '' ?>><u>U</u></button>
                <span class="muted small">**bold**, *italic*, _underline_</span>
              </div>
              <textarea name="clause_text[<?= (int) $c['id'] ?>]" rows="3" placeholder="Full clause wording" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?>><?= htmlspecialchars($c['clause_text']) ?></textarea>
            </label>
          </div>
          <?php if ($c['is_protected']): ?>
            <input type="hidden" name="unlocked_clause[<?= (int) $c['id'] ?>]" value="0" class="unlock-flag">
            <button type="button" class="btn-sm unlock-btn" onclick="unlockFieldset(this)">Unlock this clause</button>
          <?php endif; ?>
        </fieldset>
      <?php endforeach; ?>

      <h3 id="tc-legal-terms">Legal terms</h3>
      <p class="muted small">Printed in the red Legal Terms box — which document types it appears on is set per clause below (Legal Terms is a buyer-facing section, so only customer-facing document types are offered).</p>
      <?php foreach ($tcClausesLegalTerms as $c): ?>
        <fieldset class="<?= $c['is_protected'] ? 'protected-row' : '' ?>">
          <legend>
            <?php if ($c['is_protected']): ?><span class="lock-icon" title="Protected — unlock to edit">&#128274;</span><?php endif; ?>
            <?= htmlspecialchars($c['clause_title']) ?>
            <?= $c['is_locked'] ? '<span class="badge badge-sensitive">mandatory clause</span>' : '' ?>
            <?php if ($c['is_protected']): ?><span class="badge badge-protected">protected</span><?php endif; ?>
          </legend>
          <div class="field-grid">
            <label>Title
              <input type="text" name="clause_title[<?= (int) $c['id'] ?>]" value="<?= htmlspecialchars($c['clause_title']) ?>" placeholder="e.g., Force Majeure" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?> maxlength="255">
            </label>
            <label class="full">Text
              <div class="md-toolbar">
                <button type="button" class="btn-sm md-btn" data-wrap="**" title="Bold" <?= $c['is_protected'] ? 'disabled' : '' ?>><strong>B</strong></button>
                <button type="button" class="btn-sm md-btn" data-wrap="*" title="Italic" <?= $c['is_protected'] ? 'disabled' : '' ?>><em>I</em></button>
                <button type="button" class="btn-sm md-btn" data-wrap="_" title="Underline" <?= $c['is_protected'] ? 'disabled' : '' ?>><u>U</u></button>
                <span class="muted small">**bold**, *italic*, _underline_</span>
              </div>
              <textarea name="clause_text[<?= (int) $c['id'] ?>]" rows="3" placeholder="Full clause wording" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?>><?= htmlspecialchars($c['clause_text']) ?></textarea>
            </label>
          </div>
          <div class="field-grid doc-type-toggle">
            <span class="muted small full">Shown on:</span>
            <?php foreach ($customerFacingDocumentTypes as $dt): ?>
              <label style="display:inline-block;width:auto;">
                <input type="checkbox" name="document_types[<?= (int) $c['id'] ?>][]" value="<?= (int) $dt['id'] ?>" <?= in_array((int) $dt['id'], $c['document_type_ids'], true) ? 'checked' : '' ?> <?= $c['is_protected'] ? 'disabled' : '' ?>>
                <?= htmlspecialchars($dt['code']) ?>
              </label>
            <?php endforeach; ?>
          </div>
          <?php if ($c['is_protected']): ?>
            <input type="hidden" name="unlocked_clause[<?= (int) $c['id'] ?>]" value="0" class="unlock-flag">
            <button type="button" class="btn-sm unlock-btn" onclick="unlockFieldset(this)">Unlock this clause</button>
          <?php endif; ?>
        </fieldset>
      <?php endforeach; ?>

      <h3 id="tc-definitions">Definitions</h3>
      <p class="muted small">Printed in the blue Definitions box on the same documents.</p>
      <?php foreach ($tcClausesDefinitions as $c): ?>
        <fieldset class="<?= $c['is_protected'] ? 'protected-row' : '' ?>">
          <legend>
            <?php if ($c['is_protected']): ?><span class="lock-icon" title="Protected — unlock to edit">&#128274;</span><?php endif; ?>
            <?= htmlspecialchars($c['clause_title']) ?>
            <?= $c['is_locked'] ? '<span class="badge badge-sensitive">mandatory clause</span>' : '' ?>
            <?php if ($c['is_protected']): ?><span class="badge badge-protected">protected</span><?php endif; ?>
          </legend>
          <div class="field-grid">
            <label>Term
              <input type="text" name="clause_title[<?= (int) $c['id'] ?>]" value="<?= htmlspecialchars($c['clause_title']) ?>" placeholder="e.g., Shipment" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?> maxlength="255">
            </label>
            <label class="full">Definition
              <div class="md-toolbar">
                <button type="button" class="btn-sm md-btn" data-wrap="**" title="Bold" <?= $c['is_protected'] ? 'disabled' : '' ?>><strong>B</strong></button>
                <button type="button" class="btn-sm md-btn" data-wrap="*" title="Italic" <?= $c['is_protected'] ? 'disabled' : '' ?>><em>I</em></button>
                <button type="button" class="btn-sm md-btn" data-wrap="_" title="Underline" <?= $c['is_protected'] ? 'disabled' : '' ?>><u>U</u></button>
                <span class="muted small">**bold**, *italic*, _underline_</span>
              </div>
              <textarea name="clause_text[<?= (int) $c['id'] ?>]" rows="3" placeholder="Full definition wording" data-protected="<?= $c['is_protected'] ? '1' : '0' ?>" <?= $c['is_protected'] ? 'readonly' : '' ?>><?= htmlspecialchars($c['clause_text']) ?></textarea>
            </label>
          </div>
          <?php if ($c['is_protected']): ?>
            <input type="hidden" name="unlocked_clause[<?= (int) $c['id'] ?>]" value="0" class="unlock-flag">
            <button type="button" class="btn-sm unlock-btn" onclick="unlockFieldset(this)">Unlock this clause</button>
          <?php endif; ?>
        </fieldset>
      <?php endforeach; ?>

      <label>Reason for this change * <textarea name="reason" class="override-reason" rows="2" placeholder="e.g., Correcting a data-entry typo" required></textarea></label>
      <button type="submit" class="btn-sm">Save terms, legal terms &amp; definitions</button>
    </form>
    </div>

    <div id="tab-payment-presets" data-page-tab-panel>
    <h2>Payment presets</h2>
    <p class="muted small">Change the % and trigger values of an existing preset here, with a reason (logged field by field). To add a preset, rename it, switch it off or change its other settings, use <?php if (!empty($canManagePresets)): ?><a href="/payment-presets">Lists › Payment presets</a><?php else: ?>Lists › Payment presets<?php endif; ?>.</p>
    <form method="post" action="/admin/overrides/payment-presets" onsubmit="return confirmOverride(this, 'payment preset values');">
      <?= Csrf::field() ?>
      <?php foreach ($paymentPresets as $p): ?>
        <fieldset class="<?= $p['is_protected'] ? 'protected-row' : '' ?>">
          <legend>
            <?php if ($p['is_protected']): ?><span class="lock-icon" title="Protected — unlock to edit">&#128274;</span><?php endif; ?>
            <?= htmlspecialchars($p['preset_name']) ?> (<?= htmlspecialchars($p['currency_code']) ?>)
            <?php if ($p['is_protected']): ?><span class="badge badge-protected">protected</span><?php endif; ?>
          </legend>
          <div class="field-grid">
            <label>Advance %
              <input type="text" name="advance_pct[<?= (int) $p['id'] ?>]" value="<?= htmlspecialchars($p['advance_pct']) ?>" placeholder="e.g., 30" data-protected="<?= $p['is_protected'] ? '1' : '0' ?>" <?= $p['is_protected'] ? 'readonly' : '' ?>>
            </label>
            <label>Advance Trigger Text
              <input type="text" name="advance_trigger_text[<?= (int) $p['id'] ?>]" value="<?= htmlspecialchars($p['advance_trigger_text']) ?>" placeholder="e.g., On order confirmation" data-protected="<?= $p['is_protected'] ? '1' : '0' ?>" <?= $p['is_protected'] ? 'readonly' : '' ?> maxlength="255">
            </label>
            <label>Balance %
              <input type="text" name="balance_pct[<?= (int) $p['id'] ?>]" value="<?= htmlspecialchars($p['balance_pct']) ?>" placeholder="e.g., 70" data-protected="<?= $p['is_protected'] ? '1' : '0' ?>" <?= $p['is_protected'] ? 'readonly' : '' ?>>
            </label>
            <label>Balance Trigger
              <select name="balance_trigger_option[<?= (int) $p['id'] ?>]" <?= $p['is_protected'] ? 'disabled' : '' ?>>
                <option value="A_BEFORE_SHIPMENT" <?= $p['balance_trigger_option'] === 'A_BEFORE_SHIPMENT' ? 'selected' : '' ?>>Before Shipment</option>
                <option value="B_AGAINST_BL" <?= $p['balance_trigger_option'] === 'B_AGAINST_BL' ? 'selected' : '' ?>>Against BL</option>
              </select>
            </label>
            <label>Balance Days
              <input type="text" name="balance_days[<?= (int) $p['id'] ?>]" value="<?= (int) $p['balance_days'] ?>" placeholder="e.g., 30" data-protected="<?= $p['is_protected'] ? '1' : '0' ?>" <?= $p['is_protected'] ? 'readonly' : '' ?>>
            </label>
          </div>
          <?php if ($p['is_protected']): ?>
            <input type="hidden" name="unlocked_preset[<?= (int) $p['id'] ?>]" value="0" class="unlock-flag">
            <button type="button" class="btn-sm unlock-btn" onclick="unlockFieldset(this)">Unlock this preset</button>
          <?php endif; ?>
        </fieldset>
      <?php endforeach; ?>
      <p class="muted small">Warning: every order still pointing at this preset (i.e. with no activated amendment overriding it) reads these values live at document-generation time — editing a preset here changes terms for every one of those orders immediately, not just new ones. To change ONE order's terms without touching this shared preset, use that order's Payment Terms Amendment (SC/AMD) workflow instead.</p>
      <label>Reason for this change * <textarea name="reason" class="override-reason" rows="2" placeholder="e.g., Correcting a data-entry typo" required></textarea></label>
      <button type="submit" class="btn-sm">Save payment presets</button>
    </form>
    </div>
  </div>
</div>
<script>
// 90-item backlog Phase 5: wraps the textarea's current selection in
// **/*/_ markers (see App\Helpers\MarkdownLite) — a convenience only;
// typing the markers directly works identically. clause_text stays
// plain text in the database either way, so this never touches a
// readonly/protected textarea's value (the browser already refuses
// that), hence disabling the button for a still-locked clause above.
document.querySelectorAll('.md-btn').forEach(function (btn) {
  btn.addEventListener('click', function () {
    var marker = btn.getAttribute('data-wrap');
    var textarea = btn.closest('.md-toolbar').nextElementSibling;
    if (!textarea) { return; }
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var value = textarea.value;
    var selected = value.slice(start, end);
    textarea.value = value.slice(0, start) + marker + selected + marker + value.slice(end);
    textarea.focus();
    textarea.selectionStart = start + marker.length;
    textarea.selectionEnd = start + marker.length + selected.length;
  });
});

function unlockFieldset(btn) {
  var fieldset = btn.closest('fieldset');
  var reason = promptForReason('Why are you unlocking this protected item? (required)');
  if (!reason) { return; }
  fieldset.querySelectorAll('input[data-protected="1"], textarea[data-protected="1"]').forEach(function (el) {
    el.removeAttribute('readonly');
  });
  fieldset.querySelectorAll('select, input[type=checkbox]').forEach(function (el) { el.disabled = false; });
  var flag = fieldset.querySelector('.unlock-flag');
  if (flag) { flag.value = '1'; }
  var icon = fieldset.querySelector('.lock-icon');
  if (icon) { icon.textContent = '\u{1F513}'; icon.title = 'Unlocked for this edit'; }
  btn.textContent = 'Unlocked';
  btn.disabled = true;
}
function confirmOverride(form, label) {
  var reasonEl = form.querySelector('.override-reason');
  if (!reasonEl || reasonEl.value.trim() === '') {
    alert('A reason is required before saving.');
    return false;
  }
  var changedProtected = 0;
  var blocked = false;
  form.querySelectorAll('[data-protected="1"]').forEach(function (el) {
    if (el.value !== el.defaultValue) {
      var fieldset = el.closest('fieldset');
      var flag = fieldset ? fieldset.querySelector('.unlock-flag') : null;
      if (!flag || flag.value !== '1') { blocked = true; }
      else { changedProtected++; }
    }
  });
  if (blocked) {
    alert('Unlock every protected item you are changing before saving.');
    return false;
  }
  var msg = changedProtected > 0
    ? ('You are changing ' + changedProtected + ' PROTECTED item(s) that require special authorization. Continue?')
    : ('Save these changes to ' + label + '? This is logged and cannot be undone through this screen.');
  return confirm(msg);
}
</script>
