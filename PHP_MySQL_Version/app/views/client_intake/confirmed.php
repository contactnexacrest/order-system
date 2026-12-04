<?php /** D-463: the buyer's one-click confirmation of his quotation request. Expects $s (null for an unknown link). */ ?>
<div class="card intake-wrap" data-intake-confirmed>
  <?php if ($s !== null): ?>
    <h1>Thank you</h1>
    <p>Your quotation request for <b><?= htmlspecialchars((string) $s['company_legal_name']) ?></b> is confirmed. We are preparing your quotation and will e-mail it to you.</p>
  <?php else: ?>
    <h1>Thank you</h1>
    <p>This confirmation link is not valid. Your request is not affected — if you sent one, we have it and will contact you.</p>
  <?php endif; ?>
</div>
