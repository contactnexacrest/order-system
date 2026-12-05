<?php
/**
 * App audit 5 Dec 2026 (owner "approve all", mockup a01): Unread / All tabs (D-472 look), the kind in plain words,
 * "When" as "04 Dec 2026, 22:12", the order by its reference. Node twin: notifications/index.njk.
 */
$__row = static function (array $n): string {
    ob_start(); ?>
      <tr<?= !empty($n['unread']) ? ' class="notification-unread"' : '' ?>>
        <td class="nowrap"><?= htmlspecialchars(\App\Helpers\AuditWords::when((string) $n['created_at'])) ?></td>
        <td><strong><?= htmlspecialchars((string) $n['type_label']) ?></strong><span class="cell-sub"><?= htmlspecialchars((string) $n['message']) ?></span></td>
        <td><?php if ($n['related_order_id'] && (string) $n['order_reference'] !== ''): ?><a href="/orders/<?= (int) $n['related_order_id'] ?>"><?= htmlspecialchars((string) $n['order_reference']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td><?php if ($n['type'] === 'email_send_pending_approval'): ?><a class="btn-sm btn-secondary" href="/email-approvals">Review &amp; approve</a>
          <?php elseif ($n['type'] === \App\Services\ProspectService::NOTIFICATION_TYPE && $n['related_order_id'] && !empty($n['prospect_client'])): // D-394 ?>
            <form method="post" action="/clients/<?= (int) $n['prospect_client']['id'] ?>/prospect-keep" style="display:inline">
              <?= \App\Helpers\Csrf::field() ?>
              <input type="hidden" name="back" value="notifications">
              <button type="submit" class="btn-sm btn-secondary">Keep for <?= \App\Services\ProspectService::expiryDays() ?> more days</button>
            </form>
          <?php endif; ?></td>
      </tr>
    <?php return (string) ob_get_clean();
};
$__unread = array_values(array_filter($notifications, static fn (array $n): bool => !empty($n['unread'])));
?>
<div class="card page-wide">
  <h1>Notifications</h1>
  <p class="muted">Things that happened on your orders and approvals, newest first. Opening this page marks them as read.</p>
  <div data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="notifications-unread" aria-selected="true">Unread<?= (int) $unreadOnPage > 0 ? ' <span class="nav-badge">' . (int) $unreadOnPage . '</span>' : '' ?></button>
      <button type="button" class="tab-btn" data-tab-target="notifications-all" aria-selected="false">All</button>
    </div>
    <?php foreach (['notifications-unread' => $__unread, 'notifications-all' => $notifications] as $__id => $__list): ?>
    <div class="tab-panel" id="<?= $__id ?>" data-page-tab-panel>
      <?php if ($__list === []): ?>
        <p class="muted empty-state"><?= $__id === 'notifications-unread' && $notifications !== []
            ? 'Nothing new since you last looked — earlier notifications are under All.'
            : 'No notifications yet. They appear here when something needs you, such as an approval or a message from a buyer.' ?></p>
      <?php else: ?>
      <div class="table-scroll">
      <table class="list notifications-table">
        <tr><th>When</th><th>What</th><th>Order</th><th></th></tr>
        <?php foreach ($__list as $n): ?><?= $__row($n) ?><?php endforeach; ?>
      </table>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>
