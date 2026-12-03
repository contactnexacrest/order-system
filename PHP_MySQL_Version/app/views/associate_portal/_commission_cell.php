<?php $cm = $o['commission']; ?>
<?php // D-292: the % fixed on the order (never a level name) and the owner's statuses. ?>
<?= $cm['amount'] !== null ? htmlspecialchars((string) $o['currency_code']) . ' ' . number_format((float) $cm['amount'], 2) . (!empty($cm['rate_text']) ? ' <small class="muted">(' . htmlspecialchars((string) $cm['rate_text']) . ')</small>' : '') . '<br>' : '' ?>
<?php $__b = \App\Repositories\AssociatePortalRepository::badge($cm); // D-453: ⚪ waiting · 🟠 eligible · 🔵 earned · 🟢 paid ?>
<span class="badge <?= ['paid' => 'badge-active', 'to_be_paid' => 'badge-tobepaid', 'eligible' => 'badge-notyet', 'waiting' => 'badge-inactive'][$__b] ?? (['held' => 'badge-lost'][$cm['state']] ?? 'badge-inactive') ?>" data-badge="<?= htmlspecialchars((string) $__b) ?>"><?= ['paid' => '🟢 ', 'to_be_paid' => '🔵 ', 'eligible' => '🟠 ', 'waiting' => '⚪ '][$__b] ?? '' ?><?= htmlspecialchars($cm['label']) ?></span>
<?php if (!empty($cm['fixed_inr']) && !empty($cm['fixed_rate']) && $cm['state'] !== 'paid' && \App\Services\AssociatePayoutService::isIndia($me ?? null)): // D-264: India only, once fixed ?>
<br><small data-fixed-rupees><?= htmlspecialchars(\App\Services\AssociatePayoutService::fixedRupeeLine((float) $cm['fixed_inr'], (float) $cm['fixed_rate'], (string) $cm['currency'], (string) $cm['fixed_on'])) ?></small>
<?php endif; ?>
