<?php

namespace Tests\Feature;

use App\Support\UiPilot;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * UI-007: every pilot screen view compiles with Blade and composes the
 * HomeSide UI components; the flag helper stays off by default.
 */
class PilotViewsTest extends TestCase
{
    /** @return list<string> */
    private function pilotViews(): array
    {
        return array_map(
            static fn (string $file): string => basename($file),
            glob(resource_path('views/native/*-pilot.blade.php')) ?: [],
        );
    }

    public function test_all_expected_pilot_views_exist(): void
    {
        $expected = [
            'lists-pilot.blade.php',
            'list-detail-pilot.blade.php',
            'recipes-pilot.blade.php',
            'recipe-detail-pilot.blade.php',
            'recipe-cook-pilot.blade.php',
            'recipe-form-pilot.blade.php',
            'expenses-pilot.blade.php',
            'expense-form-pilot.blade.php',
            'households-pilot.blade.php',
            'house-pilot.blade.php',
            'profile-pilot.blade.php',
        ];

        self::assertSame([], array_values(array_diff($expected, $this->pilotViews())));
    }

    public function test_every_pilot_view_compiles_and_uses_package_components(): void
    {
        foreach ($this->pilotViews() as $name) {
            $source = (string) file_get_contents(resource_path('views/native/'.$name));

            $compiled = Blade::compileString($source);

            self::assertIsString($compiled, $name.' failed to compile');
            self::assertStringContainsString('<native:hs-', $source, $name.' must compose HomeSide UI components');
            self::assertStringNotContainsString('webview', strtolower($source), $name.' must not use a WebView');
        }
    }

    public function test_pilot_flag_is_off_by_default_and_all_switches_every_screen(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.list_detail', false);
        config()->set('homeside-ui.pilot.screens', []);

        self::assertFalse(UiPilot::enabled('lists'));

        config()->set('homeside-ui.pilot.all', true);

        self::assertTrue(UiPilot::enabled('lists'));
        self::assertTrue(UiPilot::enabled('recipe-form'));
        self::assertTrue(UiPilot::enabled('anything-else'));
    }

    public function test_pilot_screens_can_be_enabled_individually(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['expenses']);

        self::assertTrue(UiPilot::enabled('expenses'));
        self::assertFalse(UiPilot::enabled('lists'));
    }
}
