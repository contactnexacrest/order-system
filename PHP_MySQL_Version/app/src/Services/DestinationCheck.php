<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Helpers\CountryList;
use App\Repositories\AuditLogRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PermissionRepository;

/**
 * Owner decision D-441 point 7(c) (2 Dec 2026): the Bill of Lading destination check. The country of discharge, the port
 * of discharge and the consignee country are recorded with the BL; a country different from the order's country of
 * destination is only a WARNING — the order always goes on and the associate's commission is paid as usual. The MD / ED
 * ("See price build-up") are told; they may keep the quoted price (recorded) or re-price through an amendment. The case
 * counts under "Destination changed" in Reports › Prices by destination market. Node twin: src/services/destinationCheck.js.
 */
final class DestinationCheck
{
    /** Saves the BL destination; returns the warning for the flash when it differs, else null. */
    public static function recordFromBl(int $orderId, string $country, string $port, string $consignee, int $userId): ?string
    {
        $country = trim($country);
        $consignee = trim($consignee);
        $names = CountryList::names();
        $country = in_array($country, $names, true) ? $country : null;
        $consignee = in_array($consignee, $names, true) ? $consignee : null;
        $port = trim($port) !== '' ? mb_substr(trim($port), 0, 150) : null;
        Database::connection()->prepare('UPDATE order_shipping SET bl_discharge_country = :c, bl_discharge_port = :p, bl_consignee_country = :g WHERE order_id = :o')
            ->execute(['c' => $country, 'p' => $port, 'g' => $consignee, 'o' => $orderId]);
        $st = self::status($orderId);
        if ($st === null || $st['matches']) {
            return null;
        }
        $order = OrderRepository::find($orderId);
        $text = 'Order ' . ($order['order_reference'] ?? '#' . $orderId) . ': the Bill of Lading shows ' . $st['bl'] . ', the order was quoted for '
            . $st['quoted'] . ' (' . DestinationMarkets::name($st['quoted_market']) . ' → ' . DestinationMarkets::name($st['bl_market']) . ' market). The order goes on; keep the quoted price or re-price (D-441).';
        foreach (PermissionRepository::usersWithPermission('view_price_buildup') as $uid) {
            NotificationRepository::create((int) $uid, null, 'destination_changed', $orderId, $text);
        }
        AuditLogRepository::log($userId, 'BL_DESTINATION_DIFFERS', 'orders', $orderId, 'country_of_destination', $st['quoted'], $st['bl']);
        return '⚠ The Bill of Lading shows ' . $st['bl'] . ', not ' . $st['quoted'] . ' — the MD / ED have been told; the order goes on.';
    }

    /**
     * Where the order stands, or null before the BL destination is recorded.
     *
     * @return array{quoted: string, bl: string, matches: bool, quoted_market: string, bl_market: string, kept: bool, kept_note: ?string}|null
     */
    public static function status(int $orderId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT o.country_of_destination, s.bl_discharge_country, s.bl_consignee_country, s.destination_kept_at, s.destination_note
               FROM orders o LEFT JOIN order_shipping s ON s.order_id = o.id WHERE o.id = :o'
        );
        $stmt->execute(['o' => $orderId]);
        $r = $stmt->fetch();
        if ($r === false || empty($r['bl_discharge_country'])) {
            return null;
        }
        $quoted = (string) ($r['country_of_destination'] ?? '');
        $bl = (string) $r['bl_discharge_country'];
        $consignee = (string) ($r['bl_consignee_country'] ?? '');
        $matches = $quoted !== '' && mb_strtolower($quoted) === mb_strtolower($bl) && ($consignee === '' || mb_strtolower($consignee) === mb_strtolower($quoted));
        return ['quoted' => $quoted !== '' ? $quoted : '—', 'bl' => $bl . ($consignee !== '' && $consignee !== $bl ? ' (consignee in ' . $consignee . ')' : ''),
            'matches' => $matches, 'quoted_market' => DestinationMarkets::forCountry($quoted), 'bl_market' => DestinationMarkets::forCountry($bl),
            'kept' => !empty($r['destination_kept_at']), 'kept_note' => $r['destination_note'] !== null ? (string) $r['destination_note'] : null];
    }

    /** The MD / ED keep the quoted price (optional). Null on success. */
    public static function keep(int $orderId, int $userId, string $note): ?string
    {
        $note = trim($note);
        // QA R11-N04: only an open order whose Bill of Lading shows another destination.
        $order = OrderRepository::find($orderId);
        $st = self::status($orderId);
        if ($order === null || (string) ($order['status'] ?? '') !== 'active' || $st === null || $st['matches']) {
            return 'There is nothing to keep: the order is closed, or its Bill of Lading shows the quoted destination.';
        }
        if (mb_strlen($note) > 300) {
            return 'Keep the note under 300 characters.';
        }
        Database::connection()->prepare('UPDATE order_shipping SET destination_kept_by = :u, destination_kept_at = NOW(), destination_note = :n WHERE order_id = :o')
            ->execute(['u' => $userId, 'n' => $note !== '' ? $note : null, 'o' => $orderId]);
        AuditLogRepository::log($userId, 'BL_DESTINATION_KEPT', 'orders', $orderId, null, null, 'Quoted price kept', $note !== '' ? $note : null);
        return null;
    }
}
