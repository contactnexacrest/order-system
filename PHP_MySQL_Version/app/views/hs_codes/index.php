<?php use App\Helpers\Csrf; ?>
<?php /* Whole-app redesign (owner "approve all", 5 Dec 2026, mockup a06): D-472 tabs — Codes · Bulk import · Product guide; the
   codes are a read-only table with "Edit" (a row fold with the same form) and Deactivate / Delete as red outline buttons.
   Every POST comes back to its tab. Node twin: views/hs_codes/index.njk. */ ?>
<div class="card page-wide">
  <h1>HS codes</h1>
  <p class="muted">The HS codes products and order lines may use — a new code is added here first (exactly 6 or 8 digits, no dots).</p>
  <div data-page-tabs>
  <nav class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="hs-codes-list" aria-selected="true">Codes <span class="nav-badge"><?= count($codes) ?></span></button>
    <button type="button" class="tab-btn" data-tab-target="hs-bulk" aria-selected="false">Bulk import</button>
    <button type="button" class="tab-btn" data-tab-target="hs-guide" aria-selected="false">Product guide (<?= count($productGuide) ?>)</button>
  </nav>

  <div id="hs-codes-list" data-page-tab-panel>
    <div class="filter-bar">
      <input type="search" placeholder="Find: code or word (e.g. 6802)" aria-label="Find a code or word" data-table-filter="#hs-code-list">
      <details class="add-hs-code" id="add-hs-code"><summary class="btn-sm">+ Add HS code</summary>
        <form method="post" action="/hs-codes" class="filter-bar" style="margin-top:8px">
          <?= Csrf::field() ?>
          <input type="text" name="code" placeholder="e.g. 680293" pattern="\d{6}|\d{8}" title="Exactly 6 or 8 digits, no dots" required style="width:140px" aria-label="Code">
          <input type="text" name="description" placeholder="e.g. Granite, polished, other than slabs" required style="width:320px" aria-label="Description">
          <button type="submit" class="btn-sm">Add HS code</button>
        </form>
      </details>
    </div>
    <div class="table-scroll"><table class="list" id="hs-code-list" data-hs-codes>
      <tr><th>Code</th><th>Description</th><th>Status</th><th>Actions</th></tr>
      <?php if (empty($codes)): ?>
      <tr><td colspan="4" class="muted">No HS codes yet. Add the first one with "+ Add HS code".</td></tr>
      <?php endif; ?>
      <?php foreach ($codes as $c): ?>
      <tr>
        <td><code><?= htmlspecialchars($c['code']) ?></code></td>
        <td><?= htmlspecialchars($c['description']) ?><?php if (!empty($c['usage_note'])): ?><span class="cell-sub"><?= htmlspecialchars((string) $c['usage_note']) ?></span><?php endif; ?></td>
        <td><span class="badge <?= $c['is_active'] ? 'badge-success' : 'badge-muted' ?>"><?= $c['is_active'] ? 'Active' : 'Inactive' ?></span></td>
        <td class="row-actions">
          <details class="row-edit" style="display:inline-block"><summary class="btn-sm btn-secondary">Edit</summary>
            <form method="post" action="/hs-codes/<?= (int) $c['id'] ?>/update" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:6px">
              <?= Csrf::field() ?>
              <input type="text" name="description" value="<?= htmlspecialchars($c['description']) ?>" placeholder="e.g. Granite, polished, other than slabs" required style="width:280px" aria-label="Description">
              <input type="text" name="usage_note" value="<?= htmlspecialchars($c['usage_note'] ?? '') ?>" placeholder="When to use this one (optional, e.g. polished slabs only)" style="width:320px" aria-label="When to use this one (optional, for freshers)" maxlength="500">
              <button type="submit" class="btn-sm">Save</button>
            </form>
          </details>
          <form method="post" action="/hs-codes/<?= (int) $c['id'] ?>/toggle" style="display:inline">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm <?= $c['is_active'] ? 'btn-danger-outline' : 'btn-secondary' ?>"><?= $c['is_active'] ? 'Deactivate' : 'Reactivate' ?></button>
          </form>
          <form method="post" action="/hs-codes/<?= (int) $c['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Delete HS code <?= htmlspecialchars($c['code']) ?>? Only possible if it has never been used on an order.');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
  </div>

  <div id="hs-bulk" data-page-tab-panel>
    <p class="muted">Paste a customs reference sheet straight from Excel — two columns (Code, Description), one line per code. A comma also works if you type lines by hand. A line that is not a valid 6- or 8-digit code, or already exists, is skipped and listed below the result.</p>
    <form method="post" action="/hs-codes/bulk-import">
      <?= Csrf::field() ?>
      <textarea name="bulk_codes" rows="6" style="width:100%;font-family:monospace" placeholder="25161100&#9;Granite - crude / roughly trimmed&#10;25161200&#9;Granite - cut into blocks or slabs" required aria-label="Bulk codes"></textarea>
      <button type="submit" class="btn-sm" style="margin-top:8px">Import codes</button>
    </form>
  </div>

  <div id="hs-guide" data-page-tab-panel>
    <p class="muted">Which code to use for which product — a reference for whoever picks a code for a new product line. Not a hard rule: confirm per product when a row lists more than one code.</p>
    <div class="table-scroll"><table class="list" data-hs-guide>
      <tr><th>Product</th><th>Code</th><th>Note</th><th>Action</th></tr>
      <?php if (empty($productGuide)): ?>
      <tr><td colspan="4" class="muted">No product guide entries yet. Import some below.</td></tr>
      <?php endif; ?>
      <?php foreach ($productGuide as $g): ?>
      <tr>
        <td><?= htmlspecialchars($g['product_description']) ?></td>
        <td><code><?= htmlspecialchars($g['code_reference']) ?></code></td>
        <td class="muted"><?= htmlspecialchars($g['note'] ?? '') ?></td>
        <td>
          <form method="post" action="/hs-codes/product-guide/<?= (int) $g['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Remove this product guide entry?');">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Remove</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>

    <form method="post" action="/hs-codes/product-guide" style="margin-top:8px">
      <?= Csrf::field() ?>
      <textarea name="bulk_guide" rows="6" style="width:100%;font-family:monospace" placeholder="Custom-to-size slabs (polished)&#9;68022310&#10;Monument slabs / blanks&#9;68022310 / 68029300&#9;Flat blank -&gt; .2310; pre-shaped/profiled blank -&gt; .9300 - check per SKU" required aria-label="Bulk guide"></textarea>
      <p class="muted" style="margin:4px 0">Each line is Product, Code, and an optional Note — Tab-separated (paste straight from Excel) or separated with <code>|</code> if typing by hand.</p>
      <button type="submit" class="btn-sm">Import product guide rows</button>
    </form>
  </div>
  </div>
</div>
