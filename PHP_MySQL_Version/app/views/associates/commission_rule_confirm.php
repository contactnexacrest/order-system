<?php
/**
 * Owner 4 Dec 2026: a double confirmation before an associate's commission rule or rates change. "Save the rule" shows
 * this page — now → after; nothing is saved until "I have checked this change" is ticked and "Yes, save the change" is
 * clicked. "No — go back" saves nothing. Expects $a, $changes ([label, now, after]), $post (the form as sent), $reason.
 * Node twin: views/associates/commission_rule_confirm.njk.
 */
use App\Helpers\Csrf;

$__hidden = static function (array $post): string {
    $out = '';
    foreach ($post as $k => $v) {
        if (in_array($k, ['_csrf', 'confirmed', 'checked'], true)) {
            continue;
        }
        if (is_array($v)) {
            foreach ($v as $i => $vv) {
                $out .= '<input type="hidden" name="' . htmlspecialchars($k . '[' . $i . ']') . '" value="' . htmlspecialchars((string) $vv) . '">';
            }
        } else {
            $out .= '<input type="hidden" name="' . htmlspecialchars((string) $k) . '" value="' . htmlspecialchars((string) $v) . '">';
        }
    }
    return $out;
};
?>
<div class="card page-wide" data-commission-rule-confirm>
  <h1>Check before saving — <?= htmlspecialchars((string) $a['name']) ?></h1>
  <p class="alert alert-warning">Nothing is saved yet. Please check the change below.</p>
  <div class="table-scroll"><table class="list">
    <tr><th>What</th><th>Now</th><th>After saving</th></tr>
    <?php foreach ($changes as [$__what, $__now, $__after]): ?>
      <tr><td><?= htmlspecialchars($__what) ?></td><td><?= htmlspecialchars($__now) ?></td><td><b><?= htmlspecialchars($__after) ?></b></td></tr>
    <?php endforeach; ?>
  </table></div>
  <p>Reason: <i><?= htmlspecialchars($reason) ?></i></p>
  <p class="muted small">It applies to new orders only<?= $mode === 'rate_card' ? ' — and the Option 2 rates to clients registered from today; clients already registered keep theirs' : '' ?>. The associate is told and the Audit Log keeps old and new.</p>
  <form method="post" action="/associates/<?= (int) $a['id'] ?>/commission-rule">
    <?= Csrf::field() ?>
    <?= $__hidden($post) ?>
    <input type="hidden" name="confirmed" value="1">
    <label class="checkbox-label"><input type="checkbox" name="checked" value="1" required> I have checked this change and want to save it *</label>
    <div class="btn-row"><button type="submit">Yes, save the change</button> <a class="btn btn-secondary" href="/associates/<?= (int) $a['id'] ?>/commission-rule?rule=<?= urlencode((string) $mode) ?>" data-go-back>No — go back (nothing is saved)</a></div>
  </form>
</div>
