<?php
use App\Helpers\AuditWords;
/**
 * App audit 5 Dec 2026 (mockup a03): the facts of one waiting quotation request (the left side of its card) —
 * shared by the list and the board. Expects $s.
 */
?>
  <div class="intake-details">
    <h3 style="margin:0 0 .2rem;"><?= htmlspecialchars((string) $s['company_legal_name']) ?><?= !empty($s['billing_country']) ? ' — ' . htmlspecialchars((string) $s['billing_country']) : '' ?></h3>
    <div class="muted small">Sent <?= htmlspecialchars(AuditWords::when((string) $s['submitted_at'])) ?></div>
    <?php require __DIR__ . '/_associate_info.php'; ?>
    <div style="margin-top:.4rem;"><?= htmlspecialchars((string) $s['contact_person']) ?><span class="cell-sub"><?= htmlspecialchars((string) $s['email']) ?><?= !empty($s['phone']) ? ' · ' . htmlspecialchars((string) $s['phone']) : '' ?></span></div>
    <div class="muted small" style="margin-top:.3rem;"><?= htmlspecialchars((string) $s['billing_address']) ?></div>
    <div class="small" style="margin-top:.3rem;">Ships to <?= htmlspecialchars((string) $s['country_of_destination']) ?><?php if (!empty($s['port_of_discharge_text'])): ?> · Port: <?= htmlspecialchars((string) $s['port_of_discharge_text']) ?><?php endif; ?><?php if (!empty($s['incoterm_preference'])): ?> · Incoterm: <?= htmlspecialchars((string) $s['incoterm_preference']) ?><?php endif; ?><?php if (!empty($s['coo_type'])): ?> · COO: <?= htmlspecialchars((string) $s['coo_type']) ?><?php endif; ?></div>
    <div class="muted small">Consignee: <?= (int) ($s['consignee_same_as_buyer'] ?? 1) === 1 ? 'Same as buyer' : htmlspecialchars((string) ($s['consignee_name'] ?? '—')) ?></div>
  </div>
