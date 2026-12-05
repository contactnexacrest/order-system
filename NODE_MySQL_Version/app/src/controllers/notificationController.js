'use strict';

const notificationRepository = require('../repositories/notificationRepository');

// Port of App\Controllers\NotificationController.

async function index(req, res) {
  const user = req.user;
  const notifications = await notificationRepository.forUser(user.id, 50);
  await notificationRepository.markAllRead(user.id);
  // sessionAuth's requireAuth computes req.unreadCount once, before this
  // controller runs — markAllRead() above makes that value stale (it's
  // what renderView's common context reads for the sidebar badge), so
  // it's corrected here rather than left to report what's no longer true.
  req.unreadCount = 0;

  // Owner decision D-394: a prospect reminder offers "Keep for N more days" while its client is still an active prospect.
  const prospectService = require('../services/prospectService');
  const canManageOrders = !!(req.permissions && req.permissions.manage_orders);
  for (const n of notifications) {
    n.prospect_client = null;
    if (canManageOrders && n.type === prospectService.NOTIFICATION_TYPE && n.related_order_id) {
      const order = await require('../repositories/orderRepository').find(Number(n.related_order_id));
      const client = order ? await require('../repositories/clientRepository').find(Number(order.client_id)) : null;
      if (client && Number(client.is_prospect || 0) === 1 && Number(client.is_active) === 1) n.prospect_client = client;
    }
  }

  // App audit 5 Dec 2026 (mockup a01): the kind in plain words, the order by its reference (not "Order #46"),
  // and Unread / All tabs — "unread" = not yet read when the page was opened (opening it marks them read).
  const notificationLabels = require('../helpers/notificationLabels');
  const orderIds = [...new Set(notifications.map((n) => parseInt(n.related_order_id || 0, 10)).filter((v) => v > 0))];
  const refs = {};
  if (orderIds.length) {
    for (const o of await require('../config/db').query(`SELECT id, order_reference FROM orders WHERE id IN (${orderIds.join(',')})`)) {
      refs[Number(o.id)] = String(o.order_reference || '');
    }
  }
  let unreadOnPage = 0;
  for (const n of notifications) {
    n.type_label = notificationLabels.label(n.type);
    n.order_reference = n.related_order_id ? (refs[Number(n.related_order_id)] || '') : '';
    n.unread = Number(n.is_read || 0) === 0;
    if (n.unread) unreadOnPage += 1;
  }

  res.renderView('notifications/index', { notifications, unreadOnPage, prospectExpiryDays: await prospectService.expiryDays() }, 'layout/base');
}

module.exports = { index };
