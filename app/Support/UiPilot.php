<?php

namespace App\Support;

/**
 * Feature flags for the HomeSide UI pilot views (UI-007).
 *
 * `homeside-ui.pilot.all` turns every pilot screen on at once (device
 * validation builds); `homeside-ui.pilot.screens` lists individual screens.
 * Legacy views stay untouched and remain the default.
 */
final class UiPilot
{
    public static function enabled(string $screen): bool
    {
        if ((bool) config('homeside-ui.pilot.all', false)) {
            return true;
        }

        if ($screen === 'list_detail' && (bool) config('homeside-ui.pilot.list_detail', false)) {
            return true;
        }

        $screens = config('homeside-ui.pilot.screens', []);

        if (is_string($screens)) {
            $screens = array_map('trim', explode(',', $screens));
        }

        return in_array($screen, (array) $screens, true);
    }
}
