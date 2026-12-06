<?php use App\Helpers\Csrf; $__me = \App\Services\AuthService::currentUser(); $__meFounder = $__me && (int) ($__me['is_protected_account'] ?? 0) === 1; ?>
<div class="card page-wide">
  <h1>Signatories &amp; Designations</h1>
  <p class="muted">Who signs each document, in what capacity and with which seal. Order used: a choice made when generating &rarr; the default for that document &rarr; the default signatory.</p>
  <details class="small" style="margin-bottom:12px">
    <summary>How it works</summary>
    <p class="muted">Who signs a document, in what capacity, and with which seal — resolved in this order every time a document is generated: a one-off choice made at generation time, then the default for that document (Per document tab), then the default signatory (Default signatory tab). The company seal itself is a single shared asset managed on the <a href="/company-assets">Assets</a> screen and is unaffected by anything on this page.</p>
  </details>

  <div data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="sig-designations" aria-selected="true">Designations</button>
      <button type="button" class="tab-btn" data-tab-target="sig-default" aria-selected="false">Default signatory</button>
      <button type="button" class="tab-btn" data-tab-target="sig-per-doc" aria-selected="false">Per document</button>
      <button type="button" class="tab-btn" data-tab-target="sig-people" aria-selected="false">People &amp; signatures</button>
    </div>

  <div class="tab-panel" id="sig-designations" data-page-tab-panel>
    <h2>Designations</h2>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Title</th><th>Status</th><th>Action</th></tr>
      <?php foreach ($designations as $d): ?>
      <tr>
        <td>
          <?php if ((int) $d['protected_usage_count'] > 0): ?>
            <?= htmlspecialchars($d['title']) ?> <span class="badge badge-protected">In use by a protected founder</span>
          <?php else: ?>
            <form method="post" action="/signatories/designations/<?= (int) $d['id'] ?>/update" style="display:flex;gap:6px;align-items:center">
              <?= Csrf::field() ?>
              <input type="text" name="title" value="<?= htmlspecialchars($d['title']) ?>" placeholder="e.g. Director" required style="width:220px" aria-label="Title">
              <button type="submit" class="btn-sm">Rename</button>
            </form>
          <?php endif; ?>
        </td>
        <td><?= $d['is_active'] ? 'Active' : 'Inactive' ?></td>
        <td>
          <form method="post" action="/signatories/designations/<?= (int) $d['id'] ?>/toggle" style="display:inline">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm"><?= $d['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <?php if ((int) $d['usage_count'] === 0): ?>
            <form method="post" action="/signatories/designations/<?= (int) $d['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Delete the designation \'<?= htmlspecialchars(addslashes($d['title'])) ?>\'?');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger">Delete</button>
            </form>
          <?php else: ?>
            <span class="muted small">In use by <?= (int) $d['usage_count'] ?></span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <form method="post" action="/signatories/designations" style="margin-top:8px">
      <?= Csrf::field() ?>
      <input type="text" name="title" placeholder="New designation (e.g. Director)" required style="width:240px" aria-label="New designation">
      <button type="submit" class="btn-sm">Add Designation</button>
    </form>
  </div>

  <div class="tab-panel" id="sig-default" data-page-tab-panel>
    <h2>Default signatory</h2>
    <p class="muted small">Used whenever a document has no default of its own on the Per document tab.</p>
    <form method="post" action="/signatories/global-default">
      <?= Csrf::field() ?>
      <select name="user_id" aria-label="Signatory" style="min-width:240px">
        <?php foreach ($eligible as $e): ?>
          <option value="<?= (int) $e['id'] ?>" <?= (int) $globalDefaultUserId === (int) $e['id'] ? 'selected' : '' ?>>
            <?= htmlspecialchars($e['name']) ?><?= $e['designation_title'] ? ' — ' . htmlspecialchars($e['designation_title']) : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn-sm">Save</button>
    </form>
    <?php if (empty($eligible)): ?>
      <p class="muted small">No signatory-eligible users yet — mark someone eligible on the People &amp; signatures tab first.</p>
    <?php endif; ?>
  </div>

  <div class="tab-panel" id="sig-per-doc" data-page-tab-panel>
    <h2>Default signatory for each document</h2>
    <p class="muted small">Leave a document on "Default signatory" to use the one on the Default signatory tab. Without "Designation seal" the company seal is used.</p>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Document</th><th>Signatory and seal</th></tr>
      <?php foreach ($documentTypeSignatories as $row): ?>
      <tr>
        <td><?= htmlspecialchars($row['name']) ?><br><span class="muted small"><?= htmlspecialchars($row['code']) ?></span></td>
        <td>
          <form method="post" action="/signatories/document-types/<?= (int) $row['document_type_id'] ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <?= Csrf::field() ?>
            <select name="user_id" aria-label="Signatory" style="min-width:240px">
              <option value="">Default signatory</option>
              <?php foreach ($eligible as $e): ?>
                <option value="<?= (int) $e['id'] ?>" <?= (int) ($row['user_id'] ?? 0) === (int) $e['id'] ? 'selected' : '' ?>><?= htmlspecialchars($e['name']) ?><?= $e['designation_title'] ? ' — ' . htmlspecialchars($e['designation_title']) : '' ?></option>
              <?php endforeach; ?>
            </select>
            <label style="white-space:nowrap"><input type="checkbox" name="use_designation_seal" value="1" <?= (int) $row['use_designation_seal'] ? 'checked' : '' ?>> Designation seal</label>
            <button type="submit" class="btn-sm">Save</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
  </div>

  <div class="tab-panel" id="sig-people" data-page-tab-panel>
    <h2>People &amp; signatures</h2>
    <p class="muted small">Grant a person signatory rights with a designation, then upload their signature and, if they have one, their designation seal.</p>
    <input type="search" class="table-find" data-table-filter="#sig-people-table" autocomplete="off" aria-label="Find a person" placeholder="Find a person — e.g. name or designation">
    <div class="table-scroll">
    <table class="list" id="sig-people-table">
      <tr><th>Name</th><th>Designation &amp; Eligibility</th><th>Signature / Designation Seal</th></tr>
      <?php foreach ($users as $u): ?>
      <tr>
        <td><?= htmlspecialchars($u['name']) ?><?php if ((int) $u['is_protected_account'] === 1): ?> <span class="badge badge-protected">Protected founder</span><?php endif; ?><br><span class="muted small"><?= htmlspecialchars($u['email']) ?></span></td>
        <td>
          <?php if ((int) $u['is_protected_account'] === 1): ?>
            <div><strong><?= $u['designation_title'] ? htmlspecialchars($u['designation_title']) : '(no designation)' ?></strong></div>
            <span class="muted small">Protected — designation locked.</span>
          <?php else: ?>
          <form method="post" action="/signatories/users/<?= (int) $u['id'] ?>/eligibility" style="display:flex;gap:4px;align-items:center">
            <?= Csrf::field() ?>
            <select name="designation_id" aria-label="Designation"<?= $u['is_signatory_eligible'] ? '' : ' required' ?>>
              <option value="">(none)</option>
              <?php foreach ($designations as $d): if (!$d['is_active'] && (int) $d['id'] !== (int) $u['designation_id']) continue; ?>
                <option value="<?= (int) $d['id'] ?>" <?= (int) $u['designation_id'] === (int) $d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['title']) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" name="eligible" value="<?= $u['is_signatory_eligible'] ? '0' : '1' ?>">
            <button type="submit" class="btn-sm"><?= $u['is_signatory_eligible'] ? 'Revoke' : 'Grant' ?></button>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($u['is_signatory_eligible']): ?>
            <?php /* D-514 / D-516: a protected founder's images can be changed only by a founder (MD or ED). */ $__canChange = (int) $u['is_protected_account'] !== 1 || $__meFounder; ?>
            <?php foreach (($userAssets[$u['id']] ?? []) as $a): if (!$a['is_active']) continue; ?>
              <div class="muted small" style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                <img src="/signatories/user-assets/<?= (int) $a['id'] ?>/preview" alt="" style="width:48px;height:48px;object-fit:contain;border:1px solid var(--line);border-radius:6px;background:#fff;flex:0 0 auto;">
                <span>
                  <?= $a['asset_kind'] === 'signature' ? 'Signature' : 'Designation seal' ?> for <strong><?= htmlspecialchars($u['name']) ?></strong>: <?= htmlspecialchars($a['label']) ?>
                  <?php if ($a['is_default_for_kind']): ?><strong>(default)</strong><?php endif; ?>
                  <?php if ($__canChange): ?>
                  <form method="post" action="/signatories/user-assets/<?= (int) $a['id'] ?>/deactivate" style="display:inline" onsubmit="return confirm('Remove this <?= $a['asset_kind'] === 'signature' ? 'signature' : 'designation seal' ?>? Documents already generated with it keep their existing image; this only stops it being used going forward.');">
                    <?= Csrf::field() ?>
                    <button type="submit" class="btn-sm btn-danger">Remove</button>
                  </form>
                  <?php endif; ?>
                </span>
              </div>
            <?php endforeach; ?>
            <?php if (!$__canChange): ?>
            <p class="muted small" data-founder-locked>Protected founder account — only the Managing Director or the Executive Director can change its signature or seal.</p>
            <?php else: ?>
            <details style="margin-top:4px">
              <summary class="muted small">Upload new</summary>
              <form method="post" action="/signatories/users/<?= (int) $u['id'] ?>/upload" enctype="multipart/form-data" style="margin-top:4px">
                <?= Csrf::field() ?>
                <select name="asset_kind" aria-label="Asset kind">
                  <option value="signature">Signature</option>
                  <option value="designation_seal">Designation Seal</option>
                </select>
                <input type="text" name="label" placeholder="Label (e.g. Default)" style="width:120px" aria-label="Label">
                <input type="file" name="file" accept=".png,.jpg,.jpeg,.webp,.svg" required aria-label="File">
                <button type="submit" class="btn-sm">Upload</button>
              </form>
            </details>
            <?php endif; ?>
          <?php else: ?>
            <span class="muted small">—</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
  </div>
  </div>
</div>
