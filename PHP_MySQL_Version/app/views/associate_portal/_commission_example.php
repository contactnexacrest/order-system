<?php
/** D-482 (owner 4 Dec 2026): "See an example with numbers" — one made-up order, in a fold. Expects $me, $commissionSettings. Node twin: _commission_example.njk. */
$__ex = \App\Services\AssociateCommissionExample::build($me, $commissionSettings);
?>
<details class="small" data-commission-example><summary>See an example with numbers</summary>
  <ol><?php foreach ($__ex['lines'] as $__l): ?><li><?= preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', htmlspecialchars($__l)) ?></li><?php endforeach; ?></ol>
  <p class="muted small"><?= htmlspecialchars($__ex['note']) ?></p>
</details>
