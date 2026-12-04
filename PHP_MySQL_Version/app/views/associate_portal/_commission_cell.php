<?php $cm = $o['commission']; ?>
<?php // D-292: the % fixed on the order (never a level name) and the owner's statuses. ?>
<?php // D-484 (owner 4 Dec 2026: "wherever we show the commission — even for each order — show like this"): once fixed, ₹ first and the order currency in brackets; before the buyer has paid in full the order currency, and the rupees once fixed (never an estimate, D-264 / D-469). ?>
<?php $__fx = isset($cm['fixed_inr'], $cm['fixed_rate']) && $cm['fixed_inr'] !== null && $cm['fixed_rate'] !== null && (float) $cm['fixed_inr'] > 0; ?>
<?= $cm['amount'] !== null ? ($__fx
    ? '<span data-inr-first>₹' . \App\Helpers\MoneyFormat::indian((float) $cm['fixed_inr']) . ' <small class="fc-bracket">(' . htmlspecialchars((string) $o['currency_code']) . ' ' . number_format((float) $cm['amount'], 2) . ')</small></span>'
    : htmlspecialchars((string) $o['currency_code']) . ' ' . number_format((float) $cm['amount'], 2) . ' <small class="muted" data-inr-later>— in ₹ once the buyer has paid in full</small>')
    . (!empty($cm['rate_text']) ? ' <small class="muted">(' . htmlspecialchars((string) $cm['rate_text']) . ')</small>' : '') . '<br>' : '' ?>
<?php $__b = \App\Repositories\AssociatePortalRepository::badge($cm); // D-453: ⚪ waiting · 🟠 eligible · 🔵 earned · 🟢 paid ?>
<span class="badge <?= ['paid' => 'badge-active', 'to_be_paid' => 'badge-tobepaid', 'eligible' => 'badge-notyet', 'waiting' => 'badge-waiting'][$__b] ?? (['held' => 'badge-lost'][$cm['state']] ?? 'badge-inactive') ?>" data-badge="<?= htmlspecialchars((string) $__b) ?>"><?= ['paid' => '🟢 ', 'to_be_paid' => '🔵 ', 'eligible' => '🟠 ', 'waiting' => '⚪ '][$__b] ?? '' ?><?= htmlspecialchars($cm['label']) ?></span>
<?php if (!empty($cm['fixed_inr']) && !empty($cm['fixed_rate']) && $cm['state'] !== 'paid'): // D-264 / D-469: every associate is paid in rupees — the fixed amount, once fixed ?>
<br><small data-fixed-rupees><?= htmlspecialchars(\App\Services\AssociatePayoutService::fixedRupeeLine((float) $cm['fixed_inr'], (float) $cm['fixed_rate'], (string) $cm['currency'], (string) $cm['fixed_on'])) ?></small>
<?php endif; ?>
