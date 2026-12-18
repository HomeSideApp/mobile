<?php

namespace Tests\Feature;

use App\NativeComponents\ListDetail;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * UI-007 pilot: with the flag on, ListDetail renders the same state/methods
 * through homeside/nativephp-ui components; the legacy view stays default.
 */
class ListDetailPilotViewTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private function fakeScreen(): void
    {
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1',
                'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/lists/list-1' => Http::response(['data' => [
                'id' => 'list-1',
                'name' => 'Compra semanal',
                'household_id' => null,
                'items' => [
                    [
                        'id' => 'item-1',
                        'list_id' => 'list-1',
                        'custom_name' => null,
                        'quantity' => 2,
                        'unit' => 'un',
                        'is_checked' => false,
                        'category_id' => 'cat-1',
                        'product' => [
                            'id' => 'product-1',
                            'name' => 'Leche',
                            'icon' => 'milk.webp',
                            'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5'],
                        ],
                        'category' => null,
                        'updated_at' => '2026-11-12T10:00:00Z',
                    ],
                    [
                        'id' => 'item-2',
                        'list_id' => 'list-1',
                        'custom_name' => 'Servilletas',
                        'quantity' => 1,
                        'unit' => null,
                        'is_checked' => true,
                        'category_id' => null,
                        'product' => null,
                        'category' => null,
                        'updated_at' => '2026-11-12T10:00:00Z',
                    ],
                ],
            ]]),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => []]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);
    }

    public function test_the_legacy_view_stays_the_default_when_the_flag_is_off(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.list_detail', false);
        config()->set('homeside-ui.pilot.screens', []);

        $this->connect();
        $this->fakeScreen();

        self::assertFalse((bool) config('homeside-ui.pilot.list_detail'));

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->assertSee('Leche')
            ->assertSee(__('app.list_detail.actions'))
            ->assertMissingElement('hs_product_tile');
    }

    public function test_the_pilot_view_renders_the_list_with_ui_components(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        $this->fakeScreen();

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->assertSee('Leche')
            ->assertSee('2 un')
            ->assertDontSee(__('app.list_detail.actions'))
            ->assertElement('pressable', fn (array $n): bool => ($n['props']['ref'] ?? null) === 'item-1');
    }

    public function test_tapping_a_pilot_tile_toggles_through_the_existing_outbox_path(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1/items/item-1' => Http::response(['data' => ['id' => 'item-1']])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->tap('item-1');

        $entry = OutboxEntry::query()->where('entity', 'list_items')->firstOrFail();

        self::assertSame('put', $entry->op);
        self::assertSame('/v1/lists/list-1/items/item-1', $entry->path);
        self::assertTrue($entry->body()['is_checked']);
    }

    public function test_long_press_opens_the_item_sheet_without_toggling(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        $this->fakeScreen();

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->longPress('item-1')
            ->assertSet('openItemId', 'item-1');

        self::assertSame(0, OutboxEntry::query()->count(), 'long press must not toggle');
    }

    public function test_tapping_a_pilot_recent_chip_adds_the_product(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/lists/list-1' => Http::response(['data' => [
                'id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null, 'items' => [],
            ]]),
            '*/api/v1/products/recent*' => Http::response(['data' => [
                ['id' => 'product-1', 'name' => 'Leche', 'icon' => 'milk.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
            ]]),
            '*/api/v1/categories*' => Http::response(['data' => [
                ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5'],
            ]]),
            '*/api/v1/products?perPage=100*' => Http::response(['data' => []]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->tap('product-1');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/v1/products/recent')
            && str_contains($request->url(), 'exclude_list_id=list-1'));

        $entry = OutboxEntry::query()->where('entity', 'list_items')->where('op', 'post')->first();
        self::assertNotNull($entry, 'tapping a recent chip must enqueue a POST for the new item');
        self::assertSame('/v1/lists/list-1/items', $entry->path);
        self::assertSame('product-1', $entry->body()['product_id']);
    }

    /** @return array<string, mixed> */
    private function catalogFakes(): array
    {
        return [
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/lists/list-1' => Http::response(['data' => [
                'id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null, 'items' => [],
            ]]),
            '*/api/v1/products/recent*' => Http::response(['data' => [
                ['id' => 'product-1', 'name' => 'Leche', 'icon' => null, 'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
            ]]),
            '*/api/v1/categories*' => Http::response(['data' => [
                ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5'],
            ]]),
            '*/api/v1/products?perPage=100*' => Http::response(['data' => []]),
            '*/api/v1/icons*' => Http::response(['data' => []]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ];
    }

    public function test_adding_the_same_product_twice_is_discarded_silently(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake($this->catalogFakes());

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);
        $component->call('addProductById', 'product-1');
        $component->call('addProductById', 'product-1');

        self::assertSame(1, OutboxEntry::query()->where('entity', 'list_items')->where('op', 'post')->count());
        $component->assertSee('Leche');
        $component->assertSet('itemError', null);
        $component->assertSet('error', null);
    }

    public function test_a_product_already_pending_is_not_offered_in_recents(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake($this->catalogFakes());

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);
        self::assertTrue($this->hasPressableRef($component->tree(), 'product-1'));

        $component->call('addProductById', 'product-1');

        self::assertFalse($this->hasPressableRef($component->tree(), 'product-1'));
        $component->assertSee('Leche');
    }

    public function test_search_results_render_as_cards_and_empty_search_offers_quick_add(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake(array_merge($this->catalogFakes(), [
            '*/api/v1/products/search*' => Http::sequence()
                ->push(['data' => [
                    ['id' => 'product-9', 'name' => 'Piñones', 'icon' => null, 'category' => ['id' => 'cat-1', 'name' => 'Panadería', 'color' => '#FFA726']],
                ]])
                ->push(['data' => [
                    ['id' => 'product-9', 'name' => 'Piñones', 'icon' => null, 'category' => ['id' => 'cat-1', 'name' => 'Panadería', 'color' => '#FFA726']],
                ]])
                ->push(['data' => []])
                ->push(['data' => []]),
        ]));

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);
        $component->set('search', 'pi');
        $component->call('onSearch', 'pi');
        $component->assertSee('Piñones');
        $component->assertSee('Panadería');

        $component->set('search', 'zz');
        $component->call('onSearch', 'zz');
        $component->assertSee(__('app.picker.create_and_add', ['query' => 'zz']));
    }

    public function test_item_modal_has_tabs_and_config_panel(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake($this->catalogFakes());

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);
        $component->call('openItem', 'item-1');
        $component->assertSee('Editar producto');
        $component->assertSee('Compra');
        $component->assertSee('Configuración');

        $component->assertSee('Producto');
        $component->assertSee('Cantidad');

        $component->call('setItemTab', 'config');
        $component->assertSet('itemTab', 'config');
        $component->assertSee(__('app.list_detail.category'));
        $component->assertSee(__('app.list_detail.no_category'));
        $component->assertSee(__('app.lists.icon'));
        $component->assertSee(__('app.list_detail.icon_search'));
    }

    public function test_pilot_toast_dismisses_after_three_seconds_or_on_close(): void
    {
        config()->set('homeside-ui.pilot.all', true);

        $component = new ListDetail;
        $component->pilotToast = 'pending';
        $component->pilotToastUntil = now()->getTimestamp() - 1;
        $component->tickPilotToast();
        self::assertNull($component->pilotToast);
        self::assertSame('pending', $component->pilotToastDismissed);

        $component = new ListDetail;
        $component->pilotToast = 'pending';
        $component->pilotToastUntil = now()->getTimestamp() + 3;
        $component->dismissPilotToast();
        self::assertNull($component->pilotToast);
        self::assertSame('pending', $component->pilotToastDismissed);
    }

    /** @param array<string, mixed> $node */
    private function hasPressableRef(array $node, string $ref): bool
    {
        if (($node['props']['ref'] ?? null) === $ref) {
            return true;
        }

        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child) && $this->hasPressableRef($child, $ref)) {
                return true;
            }
        }

        return false;
    }

    public function test_view_mode_switch_and_combined_quantity_field(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        Http::fake($this->catalogFakes());

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);
        $component->call('setViewMode', 'list');
        $component->assertSet('viewMode', 'list');

        $component->call('openItem', 'item-1');
        $component->call('setQuantityText', '6 ud');
        $component->assertSet('draftQuantity', '6');
        $component->assertSet('draftUnit', 'ud');
        $component->call('setQuantityText', '1,5');
        $component->assertSet('draftQuantity', '1.5');
        $component->assertSet('draftUnit', '');
    }
}
