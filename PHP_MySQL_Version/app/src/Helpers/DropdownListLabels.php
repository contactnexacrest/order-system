<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Settings audit s4 (owner "approve all", 5 Dec 2026): Settings › Lists › Dropdown lists shows
 * every list by a plain name (as D-332 did for settings); the technical list_key stays only
 * as small grey text for support. A key not listed falls back to a readable form of its
 * name. The example is the placeholder of the list's "Add an option" box. Same wording in
 * the Node stack (src/helpers/dropdownListLabels.js) — the parity test compares the two.
 */
final class DropdownListLabels
{
    /** list_key => [plain name, example for "Add an option"] */
    public const LISTS = [
        'agreement_type' => ['Agreement type', 'Distribution Agreement'],
        'container_type' => ['Container type', '20ft Flat Rack'],
        'coo_type' => ['Certificate of origin type', 'GSP Form A'],
        'dimensional_tolerance' => ['Dimensional tolerance', '±1.5 mm'],
        'dispute_status' => ['Dispute status', 'Awaiting buyer reply'],
        'export_benefit_scheme' => ['Export benefit scheme', 'Advance Authorisation'],
        'gst_rate' => ['GST rate (%)', '3'],
        'package_type' => ['Packing type', 'Steel-strapped bundle'],
        'rbi_purpose_code' => ['RBI purpose code', 'P0101'],
        'received_from' => ['File received from', 'Surveyor'],
        'supplier_type' => ['Supplier type', 'Stone Yard'],
        'surface_finish' => ['Surface finish', 'Antique — added at no price change'],
        'unit' => ['Unit of measure', 'Running metre'],
    ];

    public static function humanise(string $key): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', str_replace('_', ' ', $key)));
        return ucfirst($t);
    }

    public static function name(string $key): string
    {
        return self::LISTS[$key][0] ?? self::humanise($key);
    }

    /** The placeholder of the list's "Add an option" box. */
    public static function addPlaceholder(string $key): string
    {
        return 'Add an option, e.g. ' . (self::LISTS[$key][1] ?? 'New option name');
    }

    /**
     * The lists in the order of their plain names (A to Z).
     *
     * @param array<string,array<int,array<string,mixed>>> $grouped
     * @return array<string,array<int,array<string,mixed>>>
     */
    public static function sortLists(array $grouped): array
    {
        uksort($grouped, static fn (string $a, string $b): int => strcmp(strtolower(self::name($a)), strtolower(self::name($b))));
        return $grouped;
    }
}
