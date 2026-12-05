<?php

declare(strict_types=1);

namespace App\Services;

/**
 * App audit (owner "approve all and fix all bugs too", 5 Dec 2026; mockup docs/mockups/2026-12-05-app-audit a03):
 * the staff order page below "At a glance" sits in the sitewide tab bar (D-472). The Steps tab keeps every step
 * card in its order (D-473: "only changing the layout … with step, sequentially"); the other tabs hold the panels
 * used from any step. Layout and words only — nothing here gates or saves anything. Node twin:
 * services/orderTabsView.js.
 */
final class OrderTabsView
{
    /** Tab id => label, in the order shown. */
    public const TABS = [
        'order-tab-steps' => 'Steps',
        'order-tab-products' => 'Products',
        'order-tab-payments' => 'Payments',
        'order-tab-documents' => 'Documents',
        'order-tab-communication' => 'Communication',
        'order-tab-admin' => 'Admin',
    ];

    private const WORDS = [
        'draft' => 'Draft', 'in_review' => 'In review', 'approved' => 'Approved', 'sent' => 'Sent',
        'superseded' => 'Superseded', 'pending' => 'Waiting', 'rejected' => 'Rejected',
    ];

    private const BADGES = [
        'draft' => 'badge-muted', 'in_review' => 'badge-warning', 'approved' => 'badge-success', 'sent' => 'badge-success',
        'superseded' => 'badge-danger', 'pending' => 'badge-warning', 'rejected' => 'badge-danger',
    ];

    /** A document or review status in plain words ("in_review" → "In review"). */
    public static function statusWord(string $status): string
    {
        return self::WORDS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /** The status as a badge in words, e.g. <span class="badge badge-success">Approved</span>. */
    public static function statusBadge(string $status): string
    {
        return '<span class="badge ' . (self::BADGES[$status] ?? 'badge-muted') . '">' . htmlspecialchars(self::statusWord($status)) . '</span>';
    }

    /** A person in a pick list: "Name (Role)", or just "Name" when the role is empty or already in the name ("MM Executive Director"). */
    public static function personLabel(string $name, ?string $role): string
    {
        $role = trim((string) $role);
        return $role === '' || stripos($name, $role) !== false ? $name : $name . ' (' . $role . ')';
    }

    /**
     * The tabs this viewer gets, with a count where something waits (Products: lines below the lowest price;
     * Documents: documents waiting for action). Admin only for those who may override (same check as its cards).
     *
     * @return list<array{id:string,label:string,count:int}>
     */
    public static function tabs(bool $showAdmin, int $linesBelowLowest, int $docsWaiting): array
    {
        $out = [];
        foreach (self::TABS as $id => $label) {
            if ($id === 'order-tab-admin' && !$showAdmin) {
                continue;
            }
            $count = $id === 'order-tab-products' ? $linesBelowLowest : ($id === 'order-tab-documents' ? $docsWaiting : 0);
            $out[] = ['id' => $id, 'label' => $label, 'count' => max(0, $count)];
        }
        return $out;
    }
}
