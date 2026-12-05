<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\View;
use App\Repositories\NotificationRepository;
use App\Services\AuthService;

final class NotificationController
{
    public function index(array $params): void
    {
        $user = AuthService::currentUser();
        $notifications = NotificationRepository::forUser((int) $user['id'], 50);
        NotificationRepository::markAllRead((int) $user['id']);
        // Owner decision D-394: a prospect reminder offers "Keep for N more days" while its client is still an active prospect.
        $canManageOrders = \App\Services\PermissionService::can((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null, 'manage_orders');
        foreach ($notifications as $i => $n) {
            $notifications[$i]['prospect_client'] = null;
            if ($canManageOrders && $n['type'] === \App\Services\ProspectService::NOTIFICATION_TYPE && $n['related_order_id']) {
                $order = \App\Repositories\OrderRepository::find((int) $n['related_order_id']);
                $client = $order ? \App\Repositories\ClientRepository::find((int) $order['client_id']) : null;
                if ($client && (int) ($client['is_prospect'] ?? 0) === 1 && (int) $client['is_active'] === 1) {
                    $notifications[$i]['prospect_client'] = $client;
                }
            }
        }

        // App audit 5 Dec 2026 (mockup a01): the kind in plain words, the order by its reference (not "Order #46"),
        // and Unread / All tabs — "unread" = not yet read when the page was opened (opening it marks them read).
        $refs = [];
        $orderIds = array_values(array_unique(array_filter(array_map(static fn (array $n): int => (int) ($n['related_order_id'] ?? 0), $notifications))));
        if ($orderIds !== []) {
            foreach (\App\Config\Database::connection()->query('SELECT id, order_reference FROM orders WHERE id IN (' . implode(',', $orderIds) . ')')->fetchAll() as $o) {
                $refs[(int) $o['id']] = (string) $o['order_reference'];
            }
        }
        $unread = 0;
        foreach ($notifications as $i => $n) {
            $notifications[$i]['type_label'] = \App\Helpers\NotificationLabels::label((string) $n['type']);
            $notifications[$i]['order_reference'] = $n['related_order_id'] ? ($refs[(int) $n['related_order_id']] ?? '') : '';
            $notifications[$i]['unread'] = (int) ($n['is_read'] ?? 0) === 0;
            $unread += $notifications[$i]['unread'] ? 1 : 0;
        }

        View::render('notifications/index', [
            'notifications' => $notifications,
            'unreadOnPage' => $unread,
        ], 'layout/base');
    }
}
