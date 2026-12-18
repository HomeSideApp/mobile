<?php

namespace Tests\Feature;

use App\NativeComponents\ListDetail;
use App\Services\Offline\ApiPath;
use App\Services\Offline\LocalStore;
use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

final class VerifierRisk3ProbeTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $compiled = sys_get_temp_dir().'/verifier-mobile-views';
        if (! is_dir($compiled)) { mkdir($compiled, 0777, true); }
        config(['view.compiled' => $compiled]);
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', []);
        config()->set('homeside-ui.pilot.list_detail', true);
    }

    /** @param array<int,array<string,mixed>> $items @param array<int,array<string,mixed>> $recent @param array<int,array<string,mixed>> $categories */
    private function fakeScreen(array $items = [], array $recent = [], array $categories = [], array $icons = [], array $stores = []): void
    {
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/lists/list-1' => Http::response(['data' => [
                'id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null, 'items' => $items,
            ]]),
            '*/api/v1/categories*' => Http::response(['data' => $categories]),
            '*/api/v1/products/recent*' => Http::response(['data' => $recent]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => []]),
            '*/api/v1/icons*' => Http::response(['data' => $icons]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => 'household-1'])]),
            '*/api/v1/households/household-1/stores*' => Http::response(['data' => $stores]),
            '*/api/v1/lists/list-1/items/quick-create' => Http::response(['data' => ['id' => 'item-new']], 201),
            '*/api/v1/lists/list-1/items' => Http::response(['data' => ['id' => 'item-new']], 201),
            '*/api/v1/products/search*' => Http::response(['data' => []]),
        ]);
    }

    private function item(string $id, ?string $productId, ?string $customName, bool $checked = false, array $product = []): array
    {
        return [
            'id' => $id, 'list_id' => 'list-1', 'product_id' => $productId, 'custom_name' => $customName, 'quantity' => 1,
            'unit' => null, 'is_checked' => $checked, 'notes' => null, 'icon' => null,
            'image_url' => null, 'store_id' => null, 'category_id' => null,
            'product' => $productId === null ? null : array_merge([
                'id' => $productId, 'name' => $customName ?? 'Producto '.$productId, 'icon' => null,
                'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5'],
            ], $product),
            'category' => null, 'updated_at' => '2026-11-12T10:00:00Z',
        ];
    }

    private function product(string $id, string $name, ?string $icon = null, ?string $category = 'Lácteos'): array
    {
        return [
            'id' => $id, 'name' => $name, 'icon' => $icon,
            'category' => $category === null ? null : ['id' => 'cat-1', 'name' => $category, 'color' => '#42A5F5'],
        ];
    }

    /** @param array<int,array<string,mixed>> $items */
    private function seedMirror(array $items): void
    {
        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, [
            'id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null,
            'updated_at' => '2026-11-12T10:00:00Z',
        ]);
        foreach ($items as $item) {
            $store->put(LocalStore::LIST_ITEMS, $item);
        }
    }

    private function nodes(array $node, string $type, array &$out): void
    {
        if (($node['type'] ?? null) === $type) { $out[] = $node; }
        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) { $this->nodes($child, $type, $out); }
        }
    }

    private function refs(array $node, string $prefix = ''): array
    {
        $out = [];
        $ref = $node['props']['ref'] ?? $node['ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, $prefix)) { $out[] = $ref; }
        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) { $out = array_merge($out, $this->refs($child, $prefix)); }
        }
        return $out;
    }

    private function texts(array $node, array &$out): void
    {
        foreach (['text', 'content', 'label', 'title', 'body', 'placeholder', 'alt', 'value'] as $k) {
            if (isset($node['props'][$k]) && is_string($node['props'][$k])) { $out[] = $node['props'][$k]; }
        }
        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) { $this->texts($child, $out); }
        }
    }

    public function test_config_tab_icon_picker_renders_api_webp_icons(): void
    {
        $this->connect();
        $this->fakeScreen(
            items: [$this->item('item-1', 'product-1', 'Leche', product: ['icon' => 'milk.webp'])],
            icons: [
                ['name' => 'milk.webp', 'url' => 'https://homeside.cloud/icons/webp/milk.webp'],
                ['name' => 'bread.webp', 'url' => 'https://homeside.cloud/icons/webp/bread.webp'],
            ],
        );

        $screen = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('setItemTab', 'config')
            ->assertSet('itemTab', 'config');

        $pickerRefs = $this->refs($screen->tree(), 'icon-');
        self::assertNotEmpty($pickerRefs, 'pilot Configuración icon picker must render API icon entries; none rendered');
    }

    public function test_duplicate_product_and_custom_name_guard_is_silent_and_only_unchecked(): void
    {
        $this->connect();
        $this->fakeScreen(
            items: [
                $this->item('item-1', 'product-1', 'Leche', product: ['icon' => 'milk.webp']),
                $this->item('item-2', 'product-2', 'Pan', true, ['icon' => 'bread.webp']),
                $this->item('item-3', null, 'Servilletas'),
            ],
            recent: [
                $this->product('product-1', 'Leche', 'milk.webp'),
                $this->product('product-2', 'Pan', 'bread.webp'),
                $this->product('product-3', 'Yogur', null),
            ],
            categories: [['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
        );

        $this->seedMirror([
            $this->item('item-1', 'product-1', 'Leche', product: ['icon' => 'milk.webp']),
            $this->item('item-2', 'product-2', 'Pan', true, ['icon' => 'bread.webp']),
            $this->item('item-3', null, 'Servilletas'),
        ]);
        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        $beforePending = $screen->get('pending');
        $screen->call('addProduct', 'product-1', 'Leche', 'milk.webp');
        self::assertSame(0, OutboxEntry::query()->count(), 'duplicate pending product must not enqueue');
        self::assertSame($beforePending, $screen->get('pending'), 'duplicate pending product must not change state');
        self::assertNull($screen->get('error'));
        self::assertNull($screen->get('itemError'));
        self::assertNull($screen->get('pilotToast'));

        $screen->set('search', ' servilletas ')->call('createAndAdd');
        self::assertSame('', $screen->get('search'), 'duplicate custom add clears search silently');
        self::assertSame(0, OutboxEntry::query()->count(), 'duplicate custom add must not enqueue');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/quick-create'));

        // Checked product can be re-added, with a client id, and second tap blocked.
        $screen->call('addProduct', 'product-2', 'Pan', 'bread.webp');
        $entries = OutboxEntry::query()->where('op', 'post')->get();
        self::assertCount(1, $entries, 'checked product must be re-addable');
        self::assertNotEmpty($entries[0]->body()['id'] ?? null, 'client sends its own id');
        self::assertSame('product-2', $entries[0]->body()['product_id'] ?? null);
        $screen->call('addProduct', 'product-2', 'Pan', 'bread.webp');
        self::assertSame(1, OutboxEntry::query()->where('op', 'post')->count(), 'second add of now-pending product discarded');

        // Checked custom item can be re-created.
        $screen->call('toggle', 'item-3');
        $screen->set('search', 'Servilletas')->call('createAndAdd');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/quick-create'));
    }

    public function test_visible_recent_only_excludes_unchecked_products_and_empty_state_stays(): void
    {
        $this->connect();
        $this->fakeScreen(
            items: [
                $this->item('item-1', 'product-1', 'Leche'),
                $this->item('item-2', 'product-2', 'Pan', true),
                $this->item('item-3', null, 'Servilletas'),
            ],
            recent: [
                $this->product('product-1', 'Leche', 'milk.webp'),
                $this->product('product-2', 'Pan', 'bread.webp'),
                $this->product('product-3', 'Yogur', null),
            ],
        );

        $this->seedMirror([
            $this->item('item-1', 'product-1', 'Leche'),
            $this->item('item-2', 'product-2', 'Pan', true),
            $this->item('item-3', null, 'Servilletas'),
        ]);
        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        $refs = $this->refs($screen->tree());
        self::assertNotContains('product-1', $refs);
        self::assertContains('product-2', $refs);
        self::assertContains('product-3', $refs);

        // Empty pending state is unaffected.
        app(LocalStore::class)->clear();
        $this->fakeHttp($this->emptyPendingFakes());
        $empty = Native::test(ListDetail::class, ['list' => 'list-1']);
        $empty->assertSee(__('app.list_detail.nothing_pending'));
        self::assertContains('product-2', $this->refs($empty->tree()));
    }

    private function emptyPendingFakes(): array
    {
        return [
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/lists/list-1' => Http::response(['data' => [
                'id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null,
                'items' => [$this->item('item-2', 'product-2', 'Pan', true)],
            ]]),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => [$this->product('product-2', 'Pan', 'bread.webp')]]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => []]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => 'household-1'])]),
            '*/api/v1/households/household-1/stores*' => Http::response(['data' => []]),
        ];
    }

    public function test_item_modal_bindings_tab_reset_and_scroll_structure(): void
    {
        $methods = ['closeItem', 'pickPhoto', 'setItemTab', 'setDraftCategory', 'setDraftStore', 'setIconSearch', 'selectIcon', 'setDraftQuantity', 'setDraftUnit', 'setDraftNotes', 'saveItem', 'deleteItem'];
        foreach ($methods as $method) {
            self::assertTrue(method_exists(ListDetail::class, $method), 'missing ListDetail::'.$method);
        }

        $this->connect();
        $this->fakeScreen(
            items: [$this->item('item-1', 'product-1', 'Leche', product: ['icon' => 'milk.webp'])],
            categories: [['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
            stores: [['id' => 'store-1', 'name' => 'Mercado']],
        );

        $screen = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('setItemTab', 'config')
            ->call('setDraftCategory', 'Lácteos')
            ->call('setDraftStore', 'Mercado')
            ->call('setDraftQuantity', '2.5')
            ->call('setDraftUnit', 'kg')
            ->call('setDraftNotes', 'Sin sal')
            ->call('setIconSearch', 'mil')
            ->call('selectIcon', 'milk')
            ->assertSet('draftCategoryId', 'cat-1')
            ->assertSet('draftStoreId', 'store-1')
            ->assertSet('draftQuantity', '2.5')
            ->assertSet('draftUnit', 'kg')
            ->assertSet('draftNotes', 'Sin sal')
            ->assertSet('draftIcon', 'milk');

        // Footer actions live outside the scrollable content inside the bottom sheet.
        $sheets = [];
        $this->nodes($screen->tree(), 'bottom_sheet', $sheets);
        self::assertCount(1, $sheets);
        self::assertTrue((bool) ($sheets[0]['props']['visible'] ?? false));
        $sheet = $sheets[0];
        $scrolls = [];
        $this->nodes($sheet, 'scroll_view', $scrolls);
        self::assertCount(1, $scrolls, 'modal has one scroll container');
        self::assertEquals(400, $scrolls[0]['layout']['height'] ?? null, 'scroll container bounded height keeps footer visible');
        $sheetTexts = [];
        $this->texts($sheet, $sheetTexts);
        self::assertContains('Guardar', $sheetTexts);
        self::assertContains('Quitar de la lista', $sheetTexts);

        $screen->call('closeItem')->call('openItem', 'item-1')->assertSet('itemTab', 'compra');
    }

    public function test_item_modal_quantity_keyboard_is_decimal(): void
    {
        $this->connect();
        $this->fakeScreen(items: [$this->item('item-1', 'product-1', 'Leche')]);
        $screen = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('setDraftQuantity', '2.5')
            ->call('setItemTab', 'compra');

        $fields = [];
        $this->nodes($screen->tree(), 'outlined_text_input', $fields);
        $qty = array_values(array_filter($fields, fn ($n) => ($n['props']['value'] ?? null) === '2.5'));
        self::assertNotEmpty($qty, 'quantity field rendered');
        self::assertSame('decimal', $qty[0]['props']['keyboard'] ?? null, 'quantity field keyboard');
    }

    public function test_api_fetched_pending_items_are_respected_by_duplicate_and_recents(): void
    {
        $this->connect();
        $this->fakeScreen(
            items: [$this->item('item-1', 'product-1', 'Leche', product: ['icon' => 'milk.webp'])],
            recent: [$this->product('product-1', 'Leche', 'milk.webp')],
        );

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        self::assertNotNull(collect($screen->get('pending'))->firstWhere('id', 'item-1'), 'pending item is visible');
        self::assertNotContains('product-1', $this->refs($screen->tree()), 'pending product hidden from recents');
        $screen->call('addProduct', 'product-1', 'Leche', 'milk.webp');
        self::assertSame(0, OutboxEntry::query()->count(), 'pending product duplicate is blocked');
    }

    public function test_item_modal_close_resets_tab_state(): void
    {
        $this->connect();
        $this->fakeScreen(items: [$this->item('item-1', 'product-1', 'Leche')]);
        $screen = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('setItemTab', 'config')
            ->call('closeItem');
        self::assertSame('compra', $screen->get('itemTab'), 'closeItem should reset tab state');
    }

    public function test_toast_auto_dismiss_dismissed_candidate_and_new_candidate(): void
    {
        $this->connect();
        $this->fakeScreen(items: [$this->item('item-1', 'product-1', 'Leche')]);

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        app(Outbox::class)->enqueue(
            'put', ApiPath::forPush('/lists/list-1/items/item-1'), ['is_checked' => true],
            entity: LocalStore::LIST_ITEMS, entityId: 'item-1',
        );
        $screen->set('pendingSince', now()->subSeconds(10)->getTimestamp())
            ->assertSet('pilotToast', 'pending');

        $this->travel(2)->seconds();
        $screen->call('tickPilotToast')->assertSet('pilotToast', 'pending');
        $this->travel(2)->seconds();
        $screen->call('tickPilotToast')->assertSet('pilotToast', null)->assertSet('pilotToastDismissed', 'pending');

        // Same candidate must stay hidden across renders.
        $screen->set('pendingCount', 2)->call('tickPilotToast')->assertSet('pilotToast', null);

        // A new candidate (failed item) re-shows.
        $screen->set('pending', [[
            'id' => 'item-1', 'failed' => true, 'checked' => false, 'name' => 'Leche', 'quantity' => 1,
            'unit' => null, 'icon_url' => null, 'image_url' => null, 'category_id' => null,
            'color' => '#B42318', 'color_text' => '#FFFFFF', 'updated_at' => null,
        ]]);
        $screen->call('tickPilotToast')->assertSet('pilotToast', 'failed:item-1');

        // Toast is only in the bottom block: failed hint outside scroll content, not inside it.
        $hint = __('app.list_detail.failed_hint');
        $all = [];
        $this->texts($screen->tree(), $all);
        self::assertContains($hint, $all, 'failed toast is rendered outside the scroll content');
        $scrolls = [];
        $this->nodes($screen->tree(), 'scroll_view', $scrolls);
        foreach ($scrolls as $scroll) {
            $scrollTexts = [];
            $this->texts($scroll, $scrollTexts);
            self::assertNotContains($hint, $scrollTexts, 'toast must not be inline inside scroll content');
        }

        $screen->call('dismissPilotToast')->assertSet('pilotToast', null)->assertSet('pilotToastDismissed', 'failed:item-1');
        $screen->call('tickPilotToast')->assertSet('pilotToast', null);
    }

    public function test_search_cards_and_quick_add_are_interactive(): void
    {
        config()->set('homeside-ui.pilot.list_detail', true);
        $this->connect();
        $this->fakeHttp(array_merge($this->emptyPendingFakes(), [
            '*/api/v1/products/search*' => Http::sequence()
                ->push(['data' => [$this->product('product-9', 'Piñones', null, 'Panadería')]])
                ->push(['data' => [$this->product('product-9', 'Piñones', null, 'Panadería')]])
                ->push(['data' => []])
                ->push(['data' => []]),
        ]));

        $screen = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->set('search', 'pi')->call('onSearch', 'pi')
            ->assertSee('Piñones')->assertSee('Panadería');
        $screen->tap('Piñones');
        self::assertSame(1, OutboxEntry::query()->where('op', 'post')->where('entity', LocalStore::LIST_ITEMS)->count());
        self::assertSame('product-9', OutboxEntry::query()->where('op', 'post')->firstOrFail()->body()['product_id'] ?? null);

        $screen->set('search', 'zz')->call('onSearch', 'zz')->assertSee(__('app.picker.create_and_add', ['query' => 'zz']));
        $screen->call('createAndAdd');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/quick-create')
            && ($request['product']['name'] ?? null) === 'zz');
    }

    public function test_legacy_view_stays_default_and_poll_is_noop_when_pilot_disabled(): void
    {
        config()->set('homeside-ui.pilot.list_detail', false);
        $this->connect();
        $this->fakeScreen(items: [$this->item('item-1', 'product-1', 'Leche')]);

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        $screen->assertSee(__('app.list_detail.actions'));
        $toasts = [];
        $this->nodes($screen->tree(), 'hs_toast', $toasts);
        self::assertSame([], $toasts);

        // Poll is still declared on legacy screens, but mutates nothing when pilot is off.
        $screen->set('pilotToast', 'pending');
        $screen->firePoll('tickPilotToast')->assertSet('pilotToast', 'pending');
    }
}
