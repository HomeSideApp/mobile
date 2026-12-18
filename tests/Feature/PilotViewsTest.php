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

    public function test_pilot_views_only_use_allowlisted_icon_names(): void
    {
        $mapPath = base_path('vendor/homeside/nativephp-ui/design/icon-map.json');

        self::assertFileExists($mapPath);

        $map = json_decode((string) file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR);
        $allowed = array_merge(array_keys($map['aliases'] ?? []), array_keys($map['icons'] ?? []));

        $files = array_merge(
            glob(resource_path('views/native/*-pilot.blade.php')) ?: [],
            [resource_path('views/native/partials/list-detail-sheet.blade.php')],
        );

        $violations = [];

        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);

            preg_match_all('/\b(?:name|icon)="([^"]*)"/', $contents, $attrs);
            preg_match_all("/'icon' => '([a-z0-9-]+)'/", $contents, $arrays);

            $values = array_merge($attrs[1], $arrays[1]);

            foreach ($values as $value) {
                $names = preg_match('/^[a-z0-9-]+$/', $value) === 1
                    ? [$value]
                    : (preg_match_all("/(?<!\[)'([a-z0-9-]+)'/", $value, $literals) ? $literals[1] : []);

                foreach ($names as $name) {
                    if (! in_array($name, $allowed, true) && $name !== 'text') {
                        $violations[] = basename($file).': '.$name;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($violations)));
    }
}
