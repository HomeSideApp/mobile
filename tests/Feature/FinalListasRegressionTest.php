<?php

namespace Tests\Feature;

use App\NativeComponents\Lists;
use App\Services\Offline\LocalStore;
use App\Support\ListPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

final class FinalListasRegressionTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /** @param array<string, mixed> $node
     *  @param list<string> $out */
    private function texts(array $node, array &$out): void
    {
        foreach (['text', 'label', 'title', 'subtitle', 'message', 'body'] as $key) {
            if (isset($node['props'][$key]) && is_string($node['props'][$key])) {
                $out[] = $node['props'][$key];
            }
        }

        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) {
                $this->texts($child, $out);
            }
        }
    }

    public function test_cover_card_renders_pending_label_once(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => []]),
        ]);

        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, ['id' => 'list-1', 'name' => 'Compra', 'household_id' => null]);
        $store->put(LocalStore::LIST_ITEMS, ['id' => 'i1', 'list_id' => 'list-1', 'is_checked' => false, 'product_id' => 'p1']);
        ListPreferences::put('list-1', ['cover' => 'file:///tmp/c.jpg']);

        $screen = Native::test(Lists::class);
        $texts = [];
        $this->texts($screen->tree(), $texts);
        $pending = array_values(array_filter($texts, fn (string $t): bool => str_contains($t, '1 pendiente')));

        self::assertCount(1, $pending, 'pending text duplicated: '.json_encode($pending));
    }

    public function test_prefs_entity_is_separate_and_forgotten(): void
    {
        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, ['id' => 'l1', 'name' => 'X', 'household_id' => null]);
        ListPreferences::put('l1', ['icon' => 'tent-tree', 'cover' => 'file:///x.jpg']);

        self::assertSame('tent-tree', ListPreferences::icon('l1', []));
        self::assertCount(1, $store->all(ListPreferences::ENTITY));

        ListPreferences::forget('l1');

        self::assertSame([], ListPreferences::all());
        self::assertSame('home', ListPreferences::icon('l1', ['household_id' => 'h1']));
    }
}
