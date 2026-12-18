<?php

namespace Tests\Feature;

use App\NativeComponents\ListDetail;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Events\Gallery\MediaSelected;
use Native\Mobile\System;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

class ListDetailTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function listPayload(): array
    {
        return [
            'data' => [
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
                        'notes' => 'Sin sal',
                        'icon' => null,
                        'image_url' => null,
                        'store_id' => null,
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
                        'notes' => null,
                        'icon' => null,
                        'image_url' => null,
                        'store_id' => null,
                        'category_id' => null,
                        'product' => null,
                        'category' => null,
                        'updated_at' => '2026-11-12T10:00:00Z',
                    ],
                ],
            ],
        ];
    }

    /**
     * El delta de sincronización: la pantalla lo pide al abrir.
     *
     * @return array<string, mixed>
     */
    private function deltaPayload(): array
    {
        return ['data' => [
            'cursor' => 'c1',
            'has_more' => false,
            'changes' => ['lists' => [], 'list_items' => []],
            'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
        ]];
    }

    private function fakeScreen(): void
    {
        Http::fake([
            // La pantalla sincroniza al abrir, así que el delta también se stubea.
            '*/api/v1/sync/changes*' => Http::response($this->deltaPayload()),
            '*/api/v1/lists/list-1' => Http::response($this->listPayload()),
            '*/api/v1/categories*' => Http::response(['data' => [
                ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5'],
                ['id' => 'cat-2', 'name' => 'Verdulería', 'color' => '#7CCBA2'],
            ]]),
            '*/api/v1/products/recent*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería', 'color' => '#7CCBA2']],
            ]]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);
    }

    public function test_it_loads_the_list_the_way_the_web_screen_does(): void
    {
        $this->connect();
        $this->fakeScreen();

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->assertSet('name', 'Compra semanal')
            ->assertSee('Leche')
            ->assertSet('categories.0.name', 'Lácteos')
            ->assertSee('Manzana')
            ->assertSee('Lácteos');
    }

    public function test_checked_items_are_not_shown_like_the_web(): void
    {
        $this->connect();
        $this->fakeScreen();

        $component = Native::test(ListDetail::class, ['list' => 'list-1']);

        $pending = $component->get('pending');

        $this->assertCount(1, $pending);
        $this->assertSame('item-1', $pending[0]['id']);
    }

    public function test_pending_cards_keep_the_web_colour(): void
    {
        $this->connect();
        $this->fakeScreen();

        $pending = Native::test(ListDetail::class, ['list' => 'list-1'])->get('pending');

        $this->assertSame('#B42318', $pending[0]['color']);
        $this->assertSame('#FFFFFF', $pending[0]['color_text']);
        $this->assertSame('https://homeside.cloud/icons/webp/milk.webp', $pending[0]['icon_url']);
    }

    public function test_a_photo_over_the_api_limit_is_rejected_before_uploading(): void
    {
        $this->connect();
        $this->fakeScreen();

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, str_repeat('x', 13 * 1024 * 1024));

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);
        $screen->call('openItem', 'item-1');

        // El guardado del ítem es lo único que podría llegar al servidor.
        Http::fake(['*' => Http::response(['data' => ['id' => 'item-1']])]);

        $screen->call('onMediaSelected', true, [['path' => $path, 'extension' => 'jpg']]);

        $this->assertStringContainsString('12 MB', (string) $screen->get('itemError'));
        $this->assertSame('failed', $screen->get('uploadState'));

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/items/item-1'));
    }

    public function test_toggling_an_item_flips_it_on_the_server(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1/items/item-1' => Http::response(['data' => ['id' => 'item-1']])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])->call('toggle', 'item-1');

        // El gesto ya no espera al servidor: deja la escritura en la cola y el
        // push la manda (ver OfflineSyncTest para el camino de subida).
        $entry = OutboxEntry::query()->where('entity', 'list_items')->firstOrFail();

        $this->assertSame('put', $entry->op);
        $this->assertSame('/v1/lists/list-1/items/item-1', $entry->path);
        $this->assertTrue($entry->body()['is_checked']);
    }

    public function test_pressing_a_rendered_card_toggles_it(): void
    {
        if (\App\Support\UiPilot::enabled('list_detail')) {
            $this->markTestSkipped('legacy callback id; the pilot registers component bindings');
        }

        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1/items/item-1' => Http::response(['data' => ['id' => 'item-1']])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->press('toggle("item-1")');

        $entry = OutboxEntry::query()->where('entity', 'list_items')->firstOrFail();

        $this->assertTrue($entry->body()['is_checked']);
    }

    public function test_searching_the_catalog_returns_coloured_results(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/products/search*' => Http::response(['data' => [
            ['id' => 'product-3', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
        ]])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->set('search', 'queso')
            ->call('onSearch')
            ->assertSet('searchDone', true)
            ->assertSee('Queso')
            ->assertSet('results.0.color', '#42A5F5');
    }

    public function test_adding_a_product_from_the_results(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1/items' => Http::response(['data' => ['id' => 'item-8']], 201)]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('addProduct', 'product-3');

        $entry = OutboxEntry::query()->where('entity', 'list_items')->firstOrFail();

        $this->assertSame('post', $entry->op);
        $this->assertSame('/v1/lists/list-1/items', $entry->path);
        $this->assertSame('product-3', $entry->body()['product_id']);
    }

    public function test_creating_a_missing_product_from_the_search(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1/items/quick-create' => Http::response(['data' => ['id' => 'item-9']], 201)]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->set('search', 'papel film')
            ->call('createAndAdd');

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/items/quick-create')
            && $request['product']['name'] === 'papel film');
    }

    public function test_expanding_a_category_loads_only_its_products(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/products?*category_id=cat-1*' => Http::response(['data' => [
            ['id' => 'product-1', 'name' => 'Leche', 'icon' => 'milk.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos', 'color' => '#42A5F5']],
        ]])]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('toggleCategory', 'cat-1')
            ->assertSet('categories.0.open', true)
            ->assertSet('categories.0.loaded', true);

        $this->assertSame('Leche', $component->get('categories.0.products.0.name'));
    }

    public function test_renaming_the_list_puts_the_name(): void
    {
        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/lists/list-1' => Http::response(['data' => ['id' => 'list-1', 'name' => 'Súper']])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->set('renameDraft', 'Súper')
            ->call('rename')
            ->assertSet('name', 'Súper');
    }

    public function test_the_photo_button_says_so_when_the_picker_is_unavailable(): void
    {
        $this->connect();
        $this->fakeScreen();

        // Sin el plugin de cámara, `Camera.PickMedia` no tiene implementación
        // nativa y `start()` devuelve false: la app tiene que explicarlo, no
        // quedarse muda.
        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('pickPhoto')
            ->assertSet('itemError', 'No pudimos abrir la galería del dispositivo.');
    }

    public function test_the_photo_button_opens_the_picker_when_it_is_available(): void
    {
        $this->connect();
        $this->fakeScreen();

        // Lo que devuelve el plugin de verdad: un mapa vacío. El resultado llega
        // después como evento, y `PendingMediaPicker::start()` leería esto como
        // fracaso.
        Native::fakeBridge()->respondTo('Camera.PickMedia', '{}');

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->call('pickPhoto')
            ->assertSet('itemError', null);

        Native::fakeBridge()->assertCalled('Camera.PickMedia', static fn (array $params): bool => ($params['mediaType'] ?? null) === 'image'
            && ($params['multiple'] ?? null) === false);
    }

    public function test_a_picked_photo_is_uploaded_to_the_item(): void
    {
        $this->connect();

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, "\xFF\xD8\xFF".str_repeat('a', 32));

        $withImage = $this->listPayload();
        $withImage['data']['items'][0]['image_url'] = 'https://homeside.cloud/api/v1/lists/list-1/items/item-1/image';

        Http::fake([
            '*/api/v1/lists/list-1/items/item-1/image' => Http::response("\xFF\xD8\xFF".str_repeat('a', 32)),
            '*/api/v1/lists/list-1/items/item-1' => Http::response(['data' => ['id' => 'item-1']]),
            '*/api/v1/lists/list-1' => Http::sequence()->push($this->listPayload())->push($withImage),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            // El listener recibe los campos del evento por nombre, y cada archivo
            // es un objeto de metadata (path, mimeType, extension, type).
            ->emitNative(MediaSelected::class, [
                'success' => true,
                'count' => 1,
                'files' => [[
                    'path' => $path,
                    'mimeType' => 'image/jpeg',
                    'extension' => 'jpg',
                    'type' => 'image',
                ]],
            ]);

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/lists/list-1/items/item-1')
            && $request->hasFile('image_url'));

        // El plugin no borra los archivos que deja en storage privado: se descartan
        // cuando el servidor ya devolvió la foto.
        $this->assertFileDoesNotExist($path);
    }

    public function test_the_picked_photo_is_previewed_and_the_state_reported(): void
    {
        $this->connect();

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, "\xFF\xD8\xFF".str_repeat('a', 32));

        $withImage = $this->listPayload();
        $withImage['data']['items'][0]['image_url'] = 'https://homeside.cloud/api/v1/lists/list-1/items/item-1/image';

        Http::fake([
            '*/api/v1/lists/list-1/items/item-1/image' => Http::response("\xFF\xD8\xFF".str_repeat('a', 32)),
            '*/api/v1/lists/list-1/items/item-1' => Http::response(['data' => ['id' => 'item-1']]),
            '*/api/v1/lists/list-1' => Http::sequence()->push($this->listPayload())->push($withImage),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->emitNative(MediaSelected::class, [
                'success' => true,
                'count' => 1,
                'files' => [['path' => $path, 'mimeType' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image']],
            ])
            ->assertSet('uploadState', 'done')
            ->assertSet('itemNotice', 'Foto actualizada.');

        // El preview apunta al archivo elegido: el usuario ve qué seleccionó.
        $this->assertStringStartsWith('file://', (string) $component->get('draftImageUrl'));
    }

    public function test_opening_an_item_with_a_photo_shows_it(): void
    {
        $this->connect();

        $payload = $this->listPayload();
        $payload['data']['items'][0]['image_url'] = 'https://homeside.cloud/api/v1/lists/list-1/items/item-1/image';

        Http::fake([
            '*/api/v1/lists/list-1/items/item-1/image' => Http::response("\xFF\xD8\xFF".str_repeat('a', 32)),
            '*/api/v1/lists/list-1' => Http::response($payload),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1');

        $this->assertStringStartsWith('file://', (string) $component->get('draftImageUrl'));
        // La card usa el mismo valor que la hoja.
        $this->assertStringStartsWith('file://', (string) $component->get('pending.0.image_url'));
    }

    public function test_a_failed_upload_rolls_the_preview_back(): void
    {
        $this->connect();

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, "\xFF\xD8\xFF".str_repeat('a', 32));

        Http::fake([
            '*/api/v1/lists/list-1/items/item-1' => Http::response(['message' => 'Server error'], 500),
            '*/api/v1/lists/list-1' => Http::response($this->listPayload()),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->emitNative(MediaSelected::class, [
                'success' => true,
                'count' => 1,
                'files' => [['path' => $path, 'mimeType' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image']],
            ])
            ->assertSet('uploadState', 'failed');

        // El ítem no tenía foto: el preview vuelve a "sin foto", no queda
        // mostrando un archivo que el servidor rechazó.
        $this->assertNull($component->get('draftImageUrl'));
        $this->assertNotNull($component->get('itemError'));
    }

    public function test_a_failed_upload_recovers_the_image_from_the_server(): void
    {
        $this->connect();

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, "\xFF\xD8\xFF".str_repeat('a', 32));

        // El ítem ya tenía una foto en el servidor y la subida va a fallar.
        $withImage = $this->listPayload();
        $withImage['data']['items'][0]['image_url'] = 'https://homeside.cloud/api/v1/lists/list-1/items/item-1/image';

        Http::fake([
            '*/api/v1/lists/list-1/items/item-1/image' => Http::response("\xFF\xD8\xFF".str_repeat('b', 32)),
            '*/api/v1/lists/list-1/items/item-1' => Http::response(['message' => 'Server error'], 500),
            '*/api/v1/lists/list-1' => Http::response($withImage),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        $component = Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->emitNative(MediaSelected::class, [
                'success' => true,
                'count' => 1,
                'files' => [['path' => $path, 'mimeType' => 'image/jpeg', 'extension' => 'jpg', 'type' => 'image']],
            ])
            ->assertSet('uploadState', 'failed');

        // La foto mostrada es la del servidor, no el archivo rechazado.
        $draft = (string) $component->get('draftImageUrl');
        $this->assertStringStartsWith('file://', $draft);
        $this->assertStringNotContainsString($path, $draft);

        // Se volvió a pedir la imagen: una al abrir, otra al recuperar.
        $images = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/items/item-1/image'))
            ->count();

        $this->assertSame(2, $images);

        @unlink($path);
    }

    public function test_the_sheet_shows_the_item_name_and_its_note(): void
    {
        $this->connect();
        $this->fakeScreen();

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            // El encabezado es el ítem, no un "Editar ítem" genérico.
            ->assertSet('openItemName', 'Leche')
            ->assertSee('Leche')
            // La nota llega precargada: es la variedad, el detalle que se
            // necesita ver antes de tocar la cantidad.
            ->assertSet('draftNotes', 'Sin sal');
    }

    public function test_the_catalog_icons_are_tinted_in_dark_mode(): void
    {
        $this->connect();
        $this->fakeScreen();

        System::rememberAppearance('dark');
        $dark = Native::test(ListDetail::class, ['list' => 'list-1']);

        System::rememberAppearance('light');
        $light = Native::test(ListDetail::class, ['list' => 'list-1']);

        // Los WebP del catálogo son a color: en oscuro se tiñen al texto, en
        // claro se dejan como están.
        $this->assertSame('#F4F1E8', $dark->get('iconTint'));
        $this->assertNull($light->get('iconTint'));

        System::rememberAppearance('light');
    }

    public function test_the_icon_picker_replaces_the_form_and_comes_back(): void
    {
        if (\App\Support\UiPilot::enabled('list_detail')) {
            $this->markTestSkipped('legacy sheet toggles the picker full screen; the pilot edits icons in the Configuración tab');
        }

        $this->connect();
        $this->fakeScreen();
        Http::fake(['*/api/v1/icons' => Http::response(['data' => [
            ['name' => 'apple.webp', 'url' => 'https://homeside.cloud/icons/webp/apple.webp'],
            ['name' => 'bread.webp', 'url' => 'https://homeside.cloud/icons/webp/bread.webp'],
        ]])]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->assertSee('Cantidad')
            // El selector ocupa la hoja entera: el formulario no se apila debajo.
            ->call('toggleIconPicker')
            ->assertSet('iconPickerOpen', true)
            ->assertSee('Buscar ícono…')
            ->assertDontSee('Cantidad')
            ->set('iconSearch', 'bread')
            ->call('toggleIconPicker')
            ->assertSet('iconPickerOpen', false)
            ->assertSee('Cantidad');
    }

    public function test_a_cancelled_pick_uploads_nothing(): void
    {
        $this->connect();
        $this->fakeScreen();

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('openItem', 'item-1')
            ->emitNative(MediaSelected::class, ['success' => false, 'cancelled' => true, 'files' => []]);

        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/items/item-1'));
    }

    public function test_the_household_route_uses_the_household_prefix(): void
    {
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response($this->deltaPayload()),
            '*/api/v1/households/household-1/lists/list-1' => Http::response($this->listPayload()),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/households/household-1/stores*' => Http::response(['data' => []]),
        ]);

        Native::test(ListDetail::class, ['household' => 'household-1', 'list' => 'list-1'])
            ->assertSet('name', 'Compra semanal')
            ->assertSee('Leche');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://homeside.cloud/api/v1/households/household-1/lists/list-1');
    }

    public function test_it_reports_an_expired_session(): void
    {
        $this->connect();
        Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->assertSet('needsLogin', true);
    }

    public function test_deleting_a_list_goes_back(): void
    {
        $this->connect();
        Http::fake([
            '*/api/v1/lists/list-1' => Http::sequence()->push($this->listPayload())->push([], 204),
            '*/api/v1/categories*' => Http::response(['data' => []]),
            '*/api/v1/products/recent*' => Http::response(['data' => []]),
            '*/api/v1/products?perPage=200*' => Http::response(['data' => [
                ['id' => 'product-9', 'name' => 'Manzana', 'icon' => 'apple.webp', 'category' => ['id' => 'cat-2', 'name' => 'Verdulería']],
                ['id' => 'product-10', 'name' => 'Queso', 'icon' => 'cheese.webp', 'category' => ['id' => 'cat-1', 'name' => 'Lácteos']],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
        ]);

        Native::test(ListDetail::class, ['list' => 'list-1'])
            ->call('deleteList')
            ->assertWentBack();
    }
}
