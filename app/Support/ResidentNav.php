<?php

declare(strict_types=1);

namespace App\Support;

use App\Gdpr\ParkingGate;
use App\Models\Building;

/**
 * The resident bottom bar (DESIGN-SYSTEM §4) and what does not fit in it.
 *
 * The bar never holds more than four items: Sākums, two module slots, Vairāk. Five labels clip at 320–360 px in RU
 * (and in LV with 200 % text), so the module slots are filled in a fixed priority — Stāvvieta, then Ziņas, then
 * Siltums, then Māja — and every switched-on module that did not get a slot is listed on the Vairāk page instead
 * (owner, 2026-12-10: parking first, then news; the rest in Vairāk).
 */
final class ResidentNav
{
    /** Module slots between Sākums and Vairāk. */
    public const SLOTS = 2;

    /**
     * @return array{bar: list<array{key: string, href: string, icon: string, label: string, active: bool}>, overflow: list<array{key: string, href: string, icon: string, label: string, active: bool}>, more_active: bool}
     */
    public static function for(Building $building, string $active = ''): array
    {
        $modules = self::modules($building, $active);
        $bar = array_slice($modules, 0, self::SLOTS);
        $overflow = array_slice($modules, self::SLOTS);

        $moreActive = request()->routeIs('building.me', 'building.elder');
        foreach ($overflow as $item) {
            $moreActive = $moreActive || $item['active'];
        }

        return ['bar' => $bar, 'overflow' => $overflow, 'more_active' => $moreActive];
    }

    /**
     * Every switched-on module page of the house, in bar priority.
     *
     * @return list<array{key: string, href: string, icon: string, label: string, active: bool}>
     */
    private static function modules(Building $building, string $active): array
    {
        $settings = $building->settings;
        $items = [];

        if (ParkingGate::residentEnabled($building)) {
            $items[] = [
                'key' => 'parking',
                'href' => route('building.parking', $building),
                'icon' => 'car',
                'label' => __('nav.parking'),
                'active' => $active === 'parking' || request()->routeIs('building.parking*'),
            ];
        }

        $commsRoute = match (true) {
            $settings->moduleEnabled('announcements') => 'building.info',
            $settings->moduleEnabled('calendar') => 'building.calendar',
            $settings->moduleEnabled('polls') => 'building.polls',
            default => null,
        };
        if ($commsRoute !== null) {
            $items[] = [
                'key' => 'comms',
                'href' => route($commsRoute, $building),
                'icon' => 'megaphone',
                'label' => __('comms.nav'),
                'active' => $active === 'comms' || request()->routeIs('building.info*', 'building.calendar', 'building.polls*', 'building.notifications'),
            ];
        }

        if ($settings->moduleEnabled('heating') || $settings->moduleEnabled('outages')) {
            $items[] = [
                'key' => 'heating',
                'href' => $settings->moduleEnabled('heating') ? route('building.heating', $building) : route('building.water', $building),
                'icon' => 'thermometer',
                'label' => __('nav.heating'),
                'active' => $active === 'heating' || request()->routeIs('building.heating', 'building.water', 'building.incident'),
            ];
        }

        if ($settings->moduleEnabled('requests') || $settings->moduleEnabled('stairwell_log') || $settings->moduleEnabled('water')) {
            $items[] = [
                'key' => 'house',
                'href' => route('building.house', $building),
                'icon' => 'clipboard-list',
                'label' => __('house.nav'),
                'active' => request()->routeIs('building.house', 'building.requests', 'building.request', 'building.log', 'building.water-loss'),
            ];
        }

        return $items;
    }
}
