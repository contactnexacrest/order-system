<?php
use App\Helpers\Csrf;
use App\Helpers\AuditWords;
// App audit 5 Dec 2026: dates "04 Dec 2026, 22:12"; a resolved request shows its lines read-only and who resolved it;
// navy Approve, red-outline Reject; the menu bar already links back to Reorder requests.
?>
<div class="card page-wide">
  <h1>Reorder request — <?= htmlspecialchars($request['company_legal_name']) ?></h1>
  <p class="muted">
    From <a href="/orders/<?= (int) $request['source_order_id'] ?>"><?= htmlspecialchars($request['source_order_reference']) ?></a>,
    sent <?= htmlspecialchars(AuditWords::when((string) $request['submitted_at'])) ?>.
    <?php if ($request['notes']): ?><br>Client's note: <?= htmlspecialchars($request['notes']) ?><?php endif; ?>
  </p>

  <?php if ($request['status'] !== 'pending'): ?>
    <p class="notice" data-reorder-resolved>
      <?php if ($request['status'] === 'approved'): ?><span class="badge badge-success">Approved</span><?php elseif ($request['status'] === 'rejected'): ?><span class="badge badge-danger">Rejected</span><?php else: ?><span class="badge badge-muted"><?= htmlspecialchars(ucfirst((string) $request['status'])) ?></span><?php endif; ?>
      by <?= htmlspecialchars((string) ($request['reviewed_by_name'] ?? '—')) ?> on <?= htmlspecialchars(AuditWords::when((string) ($request['reviewed_at'] ?? ''))) ?><?php if ($request['status'] === 'approved' && !empty($request['new_order_id'])): ?> — new order <a href="/orders/<?= (int) $request['new_order_id'] ?>"><?= htmlspecialchars((string) ($request['new_order_reference'] ?? '')) ?></a><?php endif; ?>.
      <?php if ($request['status'] === 'rejected' && !empty($request['rejection_reason'])): ?><br>Reason: <?= htmlspecialchars((string) $request['rejection_reason']) ?><?php endif; ?>
    </p>
    <h2>Product lines</h2>
    <?php if (empty($lines)): ?>
      <p class="muted">This request has no product lines.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="list" data-reorder-lines>
      <tr><th>#</th><th>Description</th><th>Size and finish</th><th>Qty</th><th>Unit price</th><th>HS code</th></tr>
      <?php foreach ($lines as $i => $l): ?>
      <tr>
        <td><?= (int) ($l['line_no'] ?? $i + 1) ?></td>
        <td><?= htmlspecialchars((string) $l['description']) ?></td>
        <td><?= htmlspecialchars(trim((string) ($l['dimensions'] ?? '')) !== '' ? (string) $l['dimensions'] : '—') ?><?php if (trim((string) ($l['finish'] ?? '')) !== ''): ?><span class="cell-sub"><?= htmlspecialchars((string) $l['finish']) ?></span><?php endif; ?><?php if (!empty($l['as_per_annexure'])): ?><span class="cell-sub">As per annexure</span><?php endif; ?></td>
        <td class="nowrap"><?= !empty($l['quantity_is_tbc']) ? 'To be confirmed' : htmlspecialchars(trim((string) ($l['quantity'] ?? '') . ' ' . (string) ($l['unit'] ?? ''))) ?></td>
        <td><?= htmlspecialchars((string) ($l['unit_price'] ?? '—')) ?></td>
        <td><?= htmlspecialchars((string) ($l['hs_code'] ?? '—')) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
  <?php else: ?>
    <form method="post" action="/reorder-requests/<?= (int) $request['id'] ?>/approve">
      <?= Csrf::field() ?>
      <div class="section">
        <h2>Product lines <small class="muted">(confirm HS code and unit price for each before approving)</small></h2>
        <?php foreach ($lines as $i => $l): ?>
          <div class="card-nested" data-annexure-scope>
            <div class="field-grid">
              <label class="full">Description *
                <input type="text" name="description[<?= $i ?>]" required value="<?= htmlspecialchars($l['description']) ?>" placeholder="e.g. Granite Memorial Headstone">
              </label>
              <label>Dimensions
                <input type="text" name="dimensions[<?= $i ?>]" value="<?= htmlspecialchars($l['dimensions'] ?? '') ?>" placeholder="e.g. 24x12x3 inches" data-annexure-size maxlength="150">
              </label>
              <label>Finish
                <input type="text" name="finish[<?= $i ?>]" value="<?= htmlspecialchars($l['finish'] ?? '') ?>" placeholder="e.g. Polished" maxlength="150">
              </label>
              <label>Qty
                <input type="text" name="quantity[<?= $i ?>]" value="<?= htmlspecialchars((string) ($l['quantity'] ?? '')) ?>" placeholder="e.g. 100" data-annexure-qty>
              </label>
              <label><input type="checkbox" name="quantity_is_tbc[<?= $i ?>]" value="1" style="display:inline-block;width:auto;" data-annexure-tbc <?= $l['quantity_is_tbc'] ? 'checked' : '' ?>> Qty To Be Confirmed</label>
              <?php // Owner decision D-338 (1a): the size is given in the annexure — never with "Qty To Be Confirmed". ?>
              <label><input type="checkbox" name="as_per_annexure[<?= $i ?>]" value="1" style="display:inline-block;width:auto;" data-annexure-line <?= !empty($l['as_per_annexure']) ? 'checked' : '' ?>> As per annexure</label>
              <label>Unit
                <select name="unit[<?= $i ?>]">
                  <?php $__unitVal = (string) ($l['unit'] ?? ''); ?>
                  <?php foreach ($units as $o): ?>
                    <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= ($__unitVal === $o['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label>Unit Price *
                <input type="text" name="unit_price[<?= $i ?>]" required value="<?= htmlspecialchars((string) ($l['unit_price'] ?? '')) ?>" placeholder="e.g. 45.00">
              </label>
              <label>HS Code *
                <input type="text" name="hs_code[<?= $i ?>]" value="<?= htmlspecialchars($l['hs_code'] ?? '') ?>" list="hs_code_list" placeholder="Type to search…" required maxlength="20">
              </label>
            </div>
          </div>
        <?php endforeach; ?>
        <datalist id="hs_code_list">
          <?php foreach ($hsCodes as $hc): ?>
            <option value="<?= htmlspecialchars($hc['code']) ?>"><?= htmlspecialchars($hc['description'] ?? '') ?></option>
          <?php endforeach; ?>
        </datalist>
      </div>
      <button type="submit" onclick="return confirm('Create a new order from these lines?');">Approve &amp; Create Order</button>
    </form>

    <div class="section">
      <h2>Reject instead</h2>
      <form method="post" action="/reorder-requests/<?= (int) $request['id'] ?>/reject" onsubmit="return confirm('Reject this reorder request?');">
        <?= Csrf::field() ?>
        <textarea name="reason" rows="2" placeholder="Reason — e.g. The client asked for a new design instead" required minlength="10" aria-label="Reason for rejecting"></textarea>
        <button type="submit" class="btn-sm btn-danger-outline">Reject</button>
      </form>
    </div>
  <?php endif; ?>
</div>
