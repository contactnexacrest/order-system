<?php
use App\Helpers\Csrf;
use App\Repositories\AssociateDocumentRepository;

$__m = static fn ($v): string => number_format((float) $v, 2);
$__d = static fn ($v): string => $v ? \App\Helpers\Dates::short(substr((string) $v, 0, 10)) : '—';
?>
<div class="card page-wide">
  <h1>My commission</h1>
  <?php if (!empty($access['commission'])): // D-261 ?>
  <?php if (!$print && (int) ($me['no_commission'] ?? 0) !== 1) { require __DIR__ . '/_my_commission.php'; } // D-292 ?>
  <?php if (!$print && !empty($access['commission_statement'])): ?><p><a class="btn-sm btn-secondary" href="/associate/commission?format=csv">Statement (CSV)</a> <a class="btn-sm btn-secondary" href="/associate/commission?print=1" target="_blank" rel="noopener">Printable statement</a></p><?php endif; ?>
  <?php // D-264: the order currency is the figure every associate sees; rupees only for an associate in India, once fixed. ?>
  <?php $__india = true; /* D-469 (owner 4 Dec 2026): every associate is paid in rupees */ $__box = \App\Services\AssociatePayoutService::howFixedBox($me ?? null); $__fc = static function (string $k) use ($totals, $print): string { // D-484: ₹ first, the order currency in brackets — on screen; the printable statement is unchanged
      if ($print) { return htmlspecialchars(\App\Repositories\AssociatePortalRepository::fcText($totals['fc'][$k] ?? [])); }
      $p = \App\Repositories\AssociatePortalRepository::inrFcParts((float) ($totals[$k] ?? 0), $totals['fc'][$k] ?? []); return htmlspecialchars($p['inr']) . ' <small class="fc-bracket">' . htmlspecialchars($p['fc']) . '</small>'; }; ?>
  <?php if (!$print): ?><div class="alert alert-info" data-how-fixed><b><?= htmlspecialchars($__box['title']) ?></b><br><?= htmlspecialchars($__box['text']) ?></div><?php if ((int) ($me['no_commission'] ?? 0) !== 1) { require __DIR__ . '/_commission_example.php'; } // D-482 ?><?php endif; ?>
  <p>Earned in the last <?= (int) $totals['months'] ?> months: <b><?= $__fc('earned') ?></b> · Paid in the last <?= (int) $totals['months'] ?> months: <b><?= $__fc('paid') ?></b> · Waiting to be paid: <b><?= $__fc('waiting') ?></b><?= $totals['held'] > 0 ? ' · On hold: <b>' . $__fc('held') . '</b>' : '' ?></p>
  <?php if (!$print): ?><p class="muted small" data-fx-note>Each amount is fixed in ₹ at the exchange rate of that buyer's payment — see each order.</p><?php endif; // D-484 ?>
  <p class="muted small" data-commission-period>This shows the commission of the last <?= (int) $totals['months'] ?> months, and any commission still waiting to be paid.</p>
  <p class="muted small">We pay each commission in the month shown, after you send us your invoice. Upload your invoice for each line below. We pay only into the bank account we have checked.</p>
  <table class="list">
    <?php $__pctCol = !empty($access['commission_pct']); // D-292: the % fixed on each order (with "Show commission %") ?>
    <tr><th>Month</th><th>Order</th><th>Client</th><?php if ($__pctCol): ?><th>Your %</th><?php endif; ?><th>Amount</th><th>Status</th><th>Paid</th><?php if (!$print): ?><th>Your invoice</th><?php endif; ?></tr>
    <?php foreach ($payouts as $p): $inv = AssociateDocumentRepository::invoiceForPayout((int) $p['id']); ?>
      <tr><td><?= htmlspecialchars(\App\Services\IncentiveService::monthLabel((string) $p['incentive_month'])) ?></td><td><?= htmlspecialchars((string) $p['order_reference']) ?><?= $p['note'] ? '<br><small class="muted">' . htmlspecialchars((string) $p['note']) . '</small>' : '' ?></td><td><?= htmlspecialchars((string) $p['company_legal_name']) ?></td>
        <?php if ($__pctCol): ?><td data-order-pct><?= htmlspecialchars(\App\Repositories\AssociatePortalRepository::orderRateText($p) ?? '—') ?></td><?php endif; ?>
        <td><?= !$print && $p['fixed_rate'] !== null && $p['amount_fc'] !== null /* D-484: ₹ first on screen */ ? '<span data-inr-first>₹' . \App\Helpers\MoneyFormat::indian((float) $p['amount_inr']) . ' <small class="fc-bracket">(' . htmlspecialchars((string) $p['currency_code']) . ' ' . $__m($p['amount_fc']) . ')</small></span>' : ($p['amount_fc'] !== null ? htmlspecialchars((string) $p['currency_code']) . ' ' . $__m($p['amount_fc']) : '') ?><?= $p['fixed_rate'] !== null ? ' <span class="badge badge-active">Fixed</span>' : '' ?>
          <?php if ($__india && $p['fixed_rate'] !== null && $p['status'] !== 'paid' && (float) $p['amount_inr'] > 0): ?><br><small data-fixed-rupees><?= htmlspecialchars(\App\Services\AssociatePayoutService::fixedRupeeLine((float) $p['amount_inr'], (float) $p['fixed_rate'], (string) $p['currency_code'], (string) $p['fixed_on'])) ?></small><?php elseif ($__india && $p['fixed_rate'] === null): ?><br><small>₹<?= \App\Helpers\MoneyFormat::indian((float) ($p['amount_inr']), 2) ?></small><?php endif; ?></td>
        <?php $__neg = (float) $p['amount_inr'] < 0 && $p['status'] === 'due'; $__b = $__neg ? null : ($p['status'] === 'paid' ? 'paid' : ($p['status'] === 'due' ? 'to_be_paid' : null)); // D-410 badges ?>
        <td><span class="badge <?= $__b === 'paid' ? 'badge-active' : ($__b === 'to_be_paid' ? 'badge-tobepaid' : 'badge-inactive') ?>" data-badge="<?= (string) $__b ?>"><?= $__b === 'paid' ? '🟢 ' : ($__b === 'to_be_paid' ? '🔵 ' : '') ?><?= htmlspecialchars($__neg ? 'We will take this off your next payment' : \App\Repositories\AssociatePortalRepository::payoutLabel($p, false, (string) $p['incentive_month'])) ?></span></td>
        <td><?= $p['status'] === 'paid' && $p['bank_debited_inr'] !== null /* paid abroad in foreign currency before D-469 */ ? $__d($p['paid_on']) . ' · ' . htmlspecialchars((string) $p['currency_code']) . ' ' . $__m($p['amount_fc']) . ' sent' . ($p['paid_reference'] ? '<br><small>Ref ' . htmlspecialchars((string) $p['paid_reference']) . '</small>' : '') : ($p['status'] === 'paid' ? $__d($p['paid_on']) . ((float) $p['tds_inr'] > 0
            ? '<br><small data-tds-breakdown>Before tax ₹' . \App\Helpers\MoneyFormat::indian((float) ((float) $p['paid_inr'] + (float) $p['tds_inr']), 2) . ' · Tax we deducted (TDS) ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['tds_inr']), 2)
                . (!empty($p['tds_section']) ? ' (Income Tax Act section ' . htmlspecialchars((string) $p['tds_section']) . (!empty($p['tds_rate']) ? ', ' . \App\Services\AssociateTds::pct((float) $p['tds_rate']) : '') . ')' : '') . '</small><br>Paid to you ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['paid_inr']), 2)
            : ' · ₹' . \App\Helpers\MoneyFormat::indian((float) ($p['paid_inr']), 2)) . ($p['paid_reference'] ? '<br><small>Ref ' . htmlspecialchars((string) $p['paid_reference']) . '</small>' : '') : '—') ?></td>
        <?php if (!$print): ?><td>
          <?php if ($inv): ?><a href="/associate/documents/<?= (int) $inv['id'] ?>"><?= htmlspecialchars((string) ($inv['reference'] ?? 'Invoice')) ?></a>
          <?php elseif ((float) $p['amount_inr'] > 0 && $p['status'] !== 'paid'): ?>
            <form method="post" action="/associate/commission/<?= (int) $p['id'] ?>/invoice" enctype="multipart/form-data" class="inline-form"><?= Csrf::field() ?>
              <input type="text" name="invoice_no" required maxlength="100" placeholder="Invoice no." aria-label="Invoice number">
              <input type="file" name="invoice_file" required accept=".pdf,.jpg,.jpeg,.png" aria-label="Invoice file"><button type="submit" class="btn-sm">Upload</button></form>
          <?php else: ?>—<?php endif; ?>
        </td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php if ($payouts === []): ?><tr><td colspan="8" class="muted">No commission yet. It is earned once a buyer has paid an order in full.</td></tr><?php endif; ?>
  </table>
  <?php if ($__pctCol): ?><p class="muted small">Each order shows the % it was given when its Proforma Invoice was sent. Orders the buyer is still paying are listed under Orders as "Waiting for the buyer's advance" or "Eligible — waiting for the buyer's full payment".</p><?php endif; ?>
  <?php endif; ?>
  <?php if (!$print && !empty($advices)): // D-410 (8): "Payments to you" — one line per bank transfer, with its advice ?>
  <h2 id="payments-to-you">Payments to you</h2>
  <table class="list" data-payments-to-you>
    <tr><th>Paid on</th><th>Bank reference</th><th class="num">Paid to you</th><th>Payment advice</th></tr>
    <?php foreach ($advices as $__v): ?>
      <tr><td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $__v['paid_on'])) ?></td><td><?= htmlspecialchars((string) ($__v['paid_reference'] ?? '—')) ?></td>
        <td class="num"><span class="badge badge-active">🟢 <?= htmlspecialchars(($__v['currency_code'] === 'INR' ? '₹' . \App\Helpers\MoneyFormat::indian((float) $__v['total_paid']) : $__v['currency_code'] . ' ' . number_format((float) $__v['total_paid'], 2))) ?></span></td>
        <td><?= htmlspecialchars((string) $__v['advice_no']) ?><?= (int) $__v['revision'] > 0 ? ' Rev ' . (int) $__v['revision'] : '' ?><?= !empty($__v['superseded_at']) ? ' <small class="muted">(replaced by a corrected advice)</small>' : '' ?>
          · <a href="/associate/payment-advices/<?= (int) $__v['id'] ?>/pdf">PDF</a> · <a href="/associate/payment-advices/<?= (int) $__v['id'] ?>/docx">Word</a></td></tr>
    <?php endforeach; ?>
  </table>
  <p class="muted small">Each line is one bank transfer to you. The payment advice lists the orders it pays, the tax deducted and the bank reference.</p>
  <?php endif; ?>
  <?php if (!$print && !empty($access['tds_certificates'])): ?>
  <h2>Tax certificates (Form 16A) and foreign payment forms (15CA / 15CB) from NexaCrest</h2>
  <p class="small muted">By law, we deduct tax (TDS) from your commission. Every three months we give you a certificate of this tax (Form 16A). You will find it here.</p>
  <table class="list">
    <?php foreach (array_filter($documents, static fn (array $d): bool => in_array($d['kind'], ['form_16a', 'form_15ca', 'form_15cb'], true)) as $d): ?>
      <tr><td><?= $__d($d['created_at']) ?></td><td><a href="/associate/documents/<?= (int) $d['id'] ?>"><?= htmlspecialchars(AssociateDocumentRepository::KINDS[$d['kind']]) ?></a></td><td><?= htmlspecialchars((string) ($d['reference'] ?? '')) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php elseif ($print): ?><script>window.addEventListener('load', () => window.print());</script><?php endif; ?>
</div>
