<?php use App\Helpers\Csrf; ?>
<div class="card">
  <h1>Company Settings</h1>
  <?php if ($uploadLimitWarning): ?>
    <div class="alert alert-warning">&#9888; <?= htmlspecialchars($uploadLimitWarning) ?></div>
  <?php endif; ?>
  <?php /* Settings redesign (owner "approve all", 5 Dec 2026, mockup s2): one short line; the rules behind "How it works" (D-465). */ ?>
  <p class="muted">Every value here is used when documents and e-mails are made. Every change needs a reason and is in the Audit Log.</p>
  <details class="small settings-how" style="margin-bottom:12px">
    <summary>How it works</summary>
    <p class="muted small">Every value here is what document templates actually read at generation time — nothing is hardcoded in a template. Fields marked <span class="badge badge-sensitive">sensitive</span> affect banking/RBI-facing documents; double-check before saving.</p>
    <p class="muted small">Every change here is kept in the Audit Log (who, when, which setting, the old and new value and the reason). It cannot be undone on this screen; only a further change sets a value back. The small grey name under each setting is its technical name, for support.</p>
    <p class="muted small">&#128274; <strong>Protected</strong> fields are locked against accidental edits — click <em>Unlock</em> on a row before you can change it. Protecting or unprotecting a field itself is a separate, peer-approved request: see <a href="/admin/field-protection">Field Protection</a>.</p>
    <p class="muted small"><strong>Super Admin only</strong> fields (the mail CC list) can only be changed by a Super Admin — everyone else sees them read-only, with no unlock option.</p>
    <p class="muted small">&#9776; <a href="/settings/remittance-reasons">Remittance difference reasons</a> — the list behind "Why is it different?" when a buyer remittance differs from what is due (bank charges, buyer paid less, buyer paid more).</p>
    <p class="muted small">&#8377; <a href="/settings/associate-tds">Associate TDS</a> — section, rate, threshold, rate without PAN and the rules for associates abroad used to work out TDS on associate commission (D-235).</p>
    <p class="muted small">&#128465; <a href="/settings/document-cleanup">Document copies clean-up</a> — remove draft and other un-needed copies of generated documents to save storage (off until switched on).</p>
    <p class="muted small">&#128214; <a href="/admin/sop-access">SOP access</a> — the SOP library on or off, which chapters each role sees, and chapters switched off for everyone (D-266).</p>
    <p class="muted small">Typing in "Find a setting" shows the matching settings from every tab; clear the box to go back to the tabs. Saving always sends every tab, so a change in one tab never touches the others.</p>
  </details>

  <div data-page-tabs id="settings-tabs">
  <?php /* Not part of the settings form and has no name: it only filters the screen (app.js [data-settings-filter]). */ ?>
  <input type="search" class="settings-find" style="width:100%;margin-bottom:0.6rem" data-settings-filter autocomplete="off" aria-label="Find a setting" placeholder="Find a setting — e.g. session, bank, LUT">
  <p class="muted small settings-find-status" data-settings-filter-status hidden></p>
  <div class="tabs-nav" role="tablist">
    <?php foreach ($tabs as $__i => $__tab): ?>
      <button type="button" class="tab-btn" data-tab-target="<?= htmlspecialchars($__tab['id']) ?>" aria-selected="<?= $__i === 0 ? 'true' : 'false' ?>"><?= htmlspecialchars($__tab['title']) ?></button>
    <?php endforeach; ?>
  </div>

  <form method="post" action="/settings/update" onsubmit="return confirmSettingsSave(this);">
    <?= Csrf::field() ?>
    <div class="settings-toolbar">
      <button type="button" class="btn-sm" onclick="toggleAllSettingsSections(true)">Expand all</button>
      <button type="button" class="btn-sm" onclick="toggleAllSettingsSections(false)">Collapse all</button>
    </div>
    <?php foreach ($tabs as $__tab): ?>
    <?php /* Panels are only hidden: every input stays in this one form, so Save sends every tab. */ ?>
    <div class="tab-panel" id="<?= htmlspecialchars($__tab['id']) ?>" data-page-tab-panel role="tabpanel">
    <?php if ($__tab['sections'] === []): ?><p class="muted">No settings in this tab.</p><?php endif; ?>
    <?php foreach ($__tab['sections'] as $category => $rows): ?>
      <?php // D-320: Settings › Security / Zoho now open their tab (#settings-security, #settings-zoho); each section keeps its own id ?>
      <details class="collapsible-section settings-section" data-category="<?= htmlspecialchars($category) ?>" id="settings-section-<?= htmlspecialchars($category) ?>">
      <summary><?= htmlspecialchars(\App\Helpers\SettingLabels::sectionTitle((string) $category)) ?> <span class="muted small settings-section-count"><?= count($rows) ?> <?= count($rows) === 1 ? 'setting' : 'settings' ?></span></summary>
      <fieldset>
        <?php foreach ($rows as $row): ?>
          <?php $lockedToSuperAdmin = $row['requires_super_admin'] && !$isSuperAdmin; ?>
          <?php $passwordRules = $row['setting_key'] === 'password_complexity_json' ? \App\Helpers\SettingLabels::passwordRuleFields($row['setting_value'] ?? null) : null; ?>
          <?php if ($passwordRules !== null): // tick-boxes carry their own labels (no label inside a label) ?>
          <div class="setting-row<?= $row['is_protected'] ? ' protected-row' : '' ?>" data-filter-item>
          <?php else: ?>
          <label class="setting-row<?= $row['is_protected'] ? ' protected-row' : '' ?>" data-filter-item>
          <?php endif; ?>
            <span class="setting-label" data-filter-text>
              <?php if ($row['is_protected']): ?><span class="lock-icon" title="Protected — unlock to edit">&#128274;</span><?php endif; ?>
              <?php /* D-332: the plain name; the technical key only as small grey text (for support). */ ?>
              <span class="setting-name" title="Technical name: <?= htmlspecialchars($row['setting_key']) ?>"><?= htmlspecialchars(\App\Helpers\SettingLabels::label((string) $row['setting_key'])) ?></span>
              <?php if ($row['setting_key'] === 'storage_base_path'): ?><span class="badge badge-superadmin" title="Editing this has no effect on the app — it always reads STORAGE_BASE_PATH from .env, not from this row">read-only</span><?php endif; ?>
              <?php if ($row['is_sensitive']): ?><span class="badge badge-sensitive">sensitive</span><?php endif; ?>
              <?php if ($row['is_protected']): ?><span class="badge badge-protected">protected</span><?php endif; ?>
              <?php if ($row['requires_super_admin']): ?><span class="badge badge-superadmin" title="Only a Super Admin can change this">Super Admin only</span><?php endif; ?>
              <?php $settingHelp = \App\Helpers\SettingLabels::help((string) $row['setting_key'], $row['description'] ?? null); ?>
              <?php if ($settingHelp !== ''): ?><small class="muted setting-help"><?= htmlspecialchars($settingHelp) ?></small><?php endif; ?>
              <small class="muted setting-key" title="Technical name of this setting (for support)"><?= htmlspecialchars($row['setting_key']) ?></small>
            </span>
            <?php /* 90-item backlog #31: special-cased by setting_key rather than
               adding a generic value_type='select' — company_settings.value_type
               has no dropdown variant today and nothing else needs one yet, so a
               new generic field type would be speculative generalization for a
               fix that only ever applies to these 3 keys. */ ?>
            <?php if (in_array($row['setting_key'], ['rbi_purpose_code_advance', 'rbi_purpose_code_balance', 'rbi_purpose_code_freight'], true)): ?>
              <?php $currentValue = (string) ($row['setting_value'] ?? ''); $seenCurrent = false; ?>
              <input type="hidden" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]" value="<?= htmlspecialchars($currentValue) ?>">
              <select
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                data-initial-value="<?= htmlspecialchars($currentValue) ?>"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>
                onchange="this.previousElementSibling.value = this.value;"
              >
                <?php foreach ($rbiPurposeCodes as $opt): ?>
                  <?php if ($opt['option_value'] === $currentValue) { $seenCurrent = true; } ?>
                  <option value="<?= htmlspecialchars($opt['option_value']) ?>" <?= $opt['option_value'] === $currentValue ? 'selected' : '' ?>><?= htmlspecialchars($opt['option_value']) ?></option>
                <?php endforeach; ?>
                <?php if (!$seenCurrent && $currentValue !== ''): ?>
                  <option value="<?= htmlspecialchars($currentValue) ?>" selected><?= htmlspecialchars($currentValue) ?> (not in admin list)</option>
                <?php endif; ?>
              </select>
            <?php elseif ($row['setting_key'] === 'default_ui_template'): ?>
              <?php /* docs/schema.sql Section BQ — same by-setting_key special case as the
                 RBI purpose codes above, sourced from the active ui_templates rows rather
                 than a lookup list. Only active templates are offered, and the validation
                 in SettingsController::update() rejects anything else server-side too. */ ?>
              <?php $currentValue = (string) ($row['setting_value'] ?? ''); $seenCurrent = false; ?>
              <input type="hidden" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]" value="<?= htmlspecialchars($currentValue) ?>">
              <select
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                data-initial-value="<?= htmlspecialchars($currentValue) ?>"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>
                onchange="this.previousElementSibling.value = this.value;"
              >
                <?php foreach ($activeUiTemplates as $opt): ?>
                  <?php if ($opt['template_key'] === $currentValue) { $seenCurrent = true; } ?>
                  <option value="<?= htmlspecialchars($opt['template_key']) ?>" <?= $opt['template_key'] === $currentValue ? 'selected' : '' ?>><?= htmlspecialchars($opt['name']) ?></option>
                <?php endforeach; ?>
                <?php if (!$seenCurrent && $currentValue !== ''): ?>
                  <option value="<?= htmlspecialchars($currentValue) ?>" selected><?= htmlspecialchars($currentValue) ?> (inactive)</option>
                <?php endif; ?>
              </select>
            <?php elseif ($row['setting_key'] === 'lead_time_display_unit'): ?>
              <?php /* 90-item backlog item 16: a fixed, non-admin-configurable 2-option
                 choice — special-cased by key, same reasoning as the RBI purpose
                 code block above, rather than a generic value_type='select'. */ ?>
              <?php $currentValue = (string) ($row['setting_value'] ?? 'days'); ?>
              <input type="hidden" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]" value="<?= htmlspecialchars($currentValue) ?>">
              <select
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                data-initial-value="<?= htmlspecialchars($currentValue) ?>"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>
                onchange="this.previousElementSibling.value = this.value;"
              >
                <option value="days" <?= $currentValue === 'days' ? 'selected' : '' ?>>Days</option>
                <option value="weeks" <?= $currentValue === 'weeks' ? 'selected' : '' ?>>Weeks</option>
              </select>
            <?php elseif ($passwordRules !== null): ?>
              <?php /* Settings redesign (5 Dec 2026): tick-boxes instead of code text. app.js [data-json-flags] writes the
                 same JSON object back into the hidden field; untouched, the stored text is sent back exactly as it was. */ ?>
              <span class="password-rules" data-json-flags>
                <input type="hidden" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]" value="<?= htmlspecialchars((string) $row['setting_value']) ?>" data-json-flags-value>
                <?php foreach ($passwordRules as $__rule): ?>
                  <label class="password-rule"><input type="checkbox" value="1" data-flag="<?= htmlspecialchars($__rule['rule']) ?>"
                    data-key="<?= htmlspecialchars($row['setting_key']) ?>" <?= $__rule['checked'] ? 'checked' : '' ?>
                    data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>" data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                    <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>> <?= htmlspecialchars($__rule['label']) ?></label>
                <?php endforeach; ?>
              </span>
            <?php elseif ($row['value_type'] === 'boolean'): ?>
              <input type="hidden" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]" value="<?= $row['setting_value'] === '1' ? '1' : '0' ?>">
              <input
                type="checkbox"
                value="1"
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                <?= $row['setting_value'] === '1' ? 'checked' : '' ?>
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>
                onchange="this.previousElementSibling.value = this.checked ? '1' : '0';"
              >
            <?php elseif (\App\Helpers\SecretSetting::isSecret((string) $row['setting_key'])): ?>
              <?php /* Owner decision 1 Nov 2026 (C-14): a secret is never sent to the browser. */ ?>
              <input type="password" autocomplete="new-password" name="settings[<?= htmlspecialchars($row['setting_key']) ?>]"
                data-key="<?= htmlspecialchars($row['setting_key']) ?>" value=""
                placeholder="<?= htmlspecialchars(\App\Helpers\SecretSetting::hint($row['setting_value'] ?? null)) ?> — type a new value to replace it"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>" data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'disabled' : '' ?>>
              <small class="muted"><?= htmlspecialchars(\App\Helpers\SecretSetting::hint($row['setting_value'] ?? null)) ?>. Leave empty to keep it.</small>
            <?php elseif (mb_strlen((string) ($row['setting_value'] ?? '')) > 100): ?>
              <textarea
                name="settings[<?= htmlspecialchars($row['setting_key']) ?>]"
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                rows="3"
                placeholder="<?= htmlspecialchars(\App\Helpers\SettingLabels::placeholder((string) $row['setting_key'], $row['value_type'] ?? null)) ?>"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?= ($row['is_protected'] || $lockedToSuperAdmin) ? 'readonly' : '' ?>
              ><?= htmlspecialchars($row['setting_value'] ?? '') ?></textarea>
            <?php else: ?>
              <input
                type="<?= $row['value_type'] === 'number' ? 'number' : 'text' ?>"
                <?php $__range = \App\Helpers\SettingValueValidator::RANGES[(string) $row['setting_key']] ?? null; // item 10a: the browser's min / max ?>
                <?php // D-394: a number with a fixed range is required (the server refuses it empty too). ?>
                <?= $row['value_type'] === 'number' ? ($__range !== null ? 'min="' . $__range[0] . '" max="' . $__range[1] . '" step="1" required' : 'min="0" step="any"') : '' ?>
                name="settings[<?= htmlspecialchars($row['setting_key']) ?>]"
                data-key="<?= htmlspecialchars($row['setting_key']) ?>"
                value="<?= htmlspecialchars($row['setting_value'] ?? '') ?>"
                placeholder="<?= htmlspecialchars(\App\Helpers\SettingLabels::placeholder((string) $row['setting_key'], $row['value_type'] ?? null)) ?>"
                data-sensitive="<?= $row['is_sensitive'] ? '1' : '0' ?>"
                data-protected="<?= $row['is_protected'] ? '1' : '0' ?>"
                <?php /* 90-item backlog #33: storage_base_path is forced readonly here
                   regardless of is_protected/unlock — unlike a genuinely protected field,
                   there is no state in which saving a new value here would have any
                   effect (the app only ever reads STORAGE_BASE_PATH from .env), so
                   offering an Unlock button would be actively misleading. */ ?>
                <?= ($row['is_protected'] || $lockedToSuperAdmin || $row['setting_key'] === 'storage_base_path') ? 'readonly' : '' ?>
              >
            <?php endif; ?>
            <?php if ($row['is_protected']): ?>
              <input type="hidden" name="unlocked[<?= htmlspecialchars($row['setting_key']) ?>]" value="0" class="unlock-flag">
              <button type="button" class="btn-sm unlock-btn" onclick="unlockRow(this)">Unlock</button>
            <?php endif; ?>
          <?php if ($passwordRules !== null): ?></div><?php else: ?></label><?php endif; ?>
        <?php endforeach; ?>
      </fieldset>
      </details>
    <?php endforeach; ?>
    <?php if ($__tab['id'] === 'settings-layout'): ?>
      <p><a href="/ui-templates">UI templates (Standard / Kanban look) &rarr;</a></p>
    <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php /* Stays visible at the bottom while scrolling (.settings-save-bar). */ ?>
    <div class="settings-save-bar">
      <label>Reason for this change * <small class="muted">(mandatory — recorded in the audit log against every field you change, in every tab)</small>
        <textarea name="reason" id="settings-reason" rows="2" required placeholder="At least 10 characters — say why"></textarea>
      </label>
      <button type="submit">Save changes</button>
    </div>
  </form>

  <?php /* Separate forms (never inside the settings form): shown with their tab (app.js [data-page-tab-extra]). */ ?>
  <div data-page-tab-extra="settings-email">
  <div class="section" id="smtp-test">
    <h2>Test SMTP Mail Connection</h2>
    <p class="muted">Sends a real email straight through the SMTP server configured in <code>.env</code> (SMTP_HOST etc. — not editable from this screen) so you can confirm those credentials actually work.</p>
    <form method="post" action="/settings/test-smtp-email" style="display:flex;gap:8px;align-items:center">
      <?= Csrf::field() ?>
      <input type="email" name="test_to" placeholder="you@example.com" required style="width:260px" aria-label="Test to">
      <button type="submit" class="btn-sm">Send Test Email</button>
    </form>
  </div>
  </div>

  <div data-page-tab-extra="settings-zoho">
  <?php if (isset($grouped['zoho'])): ?>
  <div class="section">
    <h2>Test Zoho Mail Connection</h2>
    <p class="muted">Sends a real email straight through Zoho (bypassing the SMTP fallback) so you can confirm the credentials above actually work. Save your changes above first.</p>
    <form method="post" action="/settings/test-zoho-email" style="display:flex;gap:8px;align-items:center">
      <?= Csrf::field() ?>
      <input type="email" name="test_to" placeholder="you@example.com" required style="width:260px" aria-label="Test to">
      <button type="submit" class="btn-sm">Send Test Email</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if (isset($grouped['zoho_books'])): ?>
  <div class="section">
    <h2>Test Zoho Books Connection</h2>
    <p class="muted">Logs in to Zoho Books with the details above and checks the organisation, the deposit account and the currencies. It only reads — nothing is created in Zoho. Save your changes above first.</p>
    <p class="zoho-server-status"><strong>This server (set in .env):</strong>
      Zoho integration <strong><?= $zohoServer['enabled'] ? 'ON' : 'OFF' ?></strong> ·
      environment <strong><?= htmlspecialchars($zohoServer['environment']) ?></strong> ·
      GST e-invoice / e-way bill / GST filing <strong><?= $zohoServer['government'] ? 'allowed' : 'blocked' ?></strong></p>
    <?php if ($zohoServer['missing'] !== []): ?>
    <div class="alert alert-warning">Not written out in .env: <?= htmlspecialchars(implode(', ', $zohoServer['missing'])) ?>. Read as the safe choice (Zoho off, test, e-invoice off) — add them to .env with their values.</div>
    <?php endif; ?>
    <form method="post" action="/settings/test-zoho-books">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm">Test Books Connection</button>
    </form>
  </div>
  <?php endif; ?>
  </div>
  </div>
</div>
<script>
/* 90-item backlog #27: ~20 settings categories as plain <details>/<summary>
   sections (no library) so each one is collapsible independently; open/closed
   state is remembered per category (and per browser) via localStorage so a
   staff member who collapses the sections they never touch doesn't have to
   redo that every time they open this page. Inputs inside a closed <details>
   still submit normally, so collapsing a section never drops its values.
   The actual open/closed persistence now lives in layout/base.php's own
   sitewide script (90-item backlog "sitewide collapsible sections beyond
   Settings") — every .collapsible-section on every page gets it, this
   page's sections included, since they carry that class too alongside
   their original .settings-section. Only this page's own "Expand/Collapse
   all" toolbar helper stays here, since no other page has that toolbar. */
function toggleAllSettingsSections(open) {
  document.querySelectorAll('.settings-section[data-category]').forEach(function (details) {
    details.open = open;
    try { localStorage.setItem('settings-section-open:' + details.dataset.category, open ? '1' : '0'); } catch (e) { /* ignore */ }
  });
}
function unlockRow(btn) {
  var label = btn.closest('.setting-row');
  var fields = label.querySelectorAll('input[type=text][data-key], input[type=checkbox][data-key], textarea[data-key], select[data-key]');
  var field = fields[0];
  var flag = label.querySelector('.unlock-flag');
  var reason = promptForReason('Why are you unlocking this protected field? (required)');
  if (!reason) { return; }
  Array.prototype.forEach.call(fields, function (f) {
    if (f.type === 'checkbox' || f.tagName === 'SELECT') { f.disabled = false; } else { f.removeAttribute('readonly'); }
  });
  field.focus();
  flag.value = '1';
  var icon = label.querySelector('.lock-icon');
  if (icon) { icon.textContent = '\u{1F513}'; icon.title = 'Unlocked for this edit'; }
  btn.textContent = 'Unlocked';
  btn.disabled = true;
}
function confirmSettingsSave(form) {
  var changedAny = false;
  var changedSensitive = false;
  var changedProtected = 0;
  var blockedProtected = [];
  form.querySelectorAll('input[data-key], textarea[data-key], select[data-key]').forEach(function (el) {
    var isChanged = el.type === 'checkbox'
      ? (el.checked !== el.defaultChecked)
      : (el.tagName === 'SELECT' ? (el.value !== el.dataset.initialValue) : (el.value !== el.defaultValue));
    if (isChanged) {
      changedAny = true;
      if (el.dataset.sensitive === '1') changedSensitive = true;
      if (el.dataset.protected === '1') {
        changedProtected++;
        var label = el.closest('.setting-row');
        var flag = label ? label.querySelector('.unlock-flag') : null;
        if (!flag || flag.value !== '1') { blockedProtected.push(el.dataset.key); }
      }
    }
  });
  if (!changedAny) {
    return true; // nothing changed — let the controller say so, no reason needed for a no-op submit
  }
  if (blockedProtected.length > 0) {
    alert('Unlock every protected field you are changing before saving.');
    return false;
  }
  var reason = document.getElementById('settings-reason').value.trim();
  if (reason === '') {
    alert('A reason is required before saving a settings change.');
    return false;
  }
  var msg = changedProtected > 0
    ? ('You are changing ' + changedProtected + ' PROTECTED field(s) that require special authorization. Continue?')
    : (changedSensitive
      ? 'You are changing a banking/RBI-sensitive field. Continue?'
      : 'Save this settings change? This is logged and cannot be undone through this screen.');
  return confirm(msg);
}
</script>
