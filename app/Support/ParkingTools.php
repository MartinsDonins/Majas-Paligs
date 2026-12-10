<?php

declare(strict_types=1);

namespace App\Support;

use App\Gdpr\ParkingGate;
use App\Models\Building;

/**
 * The round 5 neighbour parking tools a resident can open in this house (PARK-020…022, PARK-024): "Viesa caurlaide",
 * "Paziņot īpašniekam", "Ziņot par pārkāpumu". Each is a house toggle (settings.parking_features, OFF by default) and
 * lives only while resident parking itself is live (gate L2 + modules.parking) — the same condition the pages check,
 * so a link here never leads to a 404.
 *
 * They are NOT bottom-bar items (the bar stays Sākums · two module slots · Vairāk, App\Support\ResidentNav): the
 * "Stāvvieta" tab hosts them on its own page, Home and Vairāk list them as one card (DESIGN-SYSTEM §4).
 */
final class ParkingTools
{
    /** Order on every surface (owner, 2026-12-10): Atrodi caurlaidi → Viesa caurlaide → Paziņot → Ziņot. */
    private const TOOLS = [
        'guest_passes' => ['key' => 'pass', 'route' => 'building.parking.guest-passes', 'icon' => 'ticket'],
        'owner_notice' => ['key' => 'notify', 'route' => 'building.parking.notify', 'icon' => 'bell-ring'],
        'problem_reports' => ['key' => 'report', 'route' => 'building.parking.report', 'icon' => 'triangle-alert'],
    ];

    /**
     * @return list<array{key: string, feature: string, href: string, icon: string, label: string, hint: string}>
     */
    public static function for(Building $building): array
    {
        if (! ParkingGate::residentEnabled($building)) {
            return [];
        }

        $tools = [];
        foreach (self::TOOLS as $feature => $tool) {
            if (! $building->settings->parkingFeature($feature)) {
                continue;
            }

            $tools[] = [
                'key' => $tool['key'],
                'feature' => $feature,
                'href' => route($tool['route'], $building),
                'icon' => $tool['icon'],
                'label' => __('neighbours.tools.'.$tool['key']),
                'hint' => __('neighbours.tools.'.$tool['key'].'_hint'),
            ];
        }

        return $tools;
    }

    public static function enabled(Building $building, string $feature): bool
    {
        return ParkingGate::residentEnabled($building) && $building->settings->parkingFeature($feature);
    }
}
