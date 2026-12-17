<?php

namespace Tests\Feature;

use App\NativeComponents\ListDetail;
use App\Services\Offline\ApiPath;
use App\Services\Offline\LocalStore;
use HomeSide\Network\Events\NetworkStatusChanged;
use HomeSide\Outbox\Outbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\AsyncTask;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * Enfriamiento del drenado que dispara la conexión.
 *
 * Pasar a background y volver, o cambiar de red, puede mandar varios eventos de
 * "volvió la conexión" seguidos. Sin enfriamiento cada uno re-lanzaba un push
 * completo contra la API para no cambiar nada.
 */
class ListDetailDrainCooldownTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /**
     * Lotes que llegaron a `/sync/push`, en orden.
     *
     * El outbox se vacía en el viaje de ida, así que esto es la prueba más
     * directa de que el push corrió de verdad.
     *
     * @var list<array<int, array<string, mixed>>>
     */
    private array $pushes = [];

    protected function tearDown(): void
    {
        // El fake del carril asíncrono es estático: sin limpiarlo, el resto de la
        // suite correría las tareas inline.
        AsyncTask::clearFake();

        parent::tearDown();
    }

    /**
     * Un solo fake con bandera para todo el escenario: `Http::fake()` acumula
     * stubs y una segunda llamada no reemplaza la primera.
     */
    private function fakeApi(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/sync/push')) {
                $operations = $request->data()['operations'] ?? [];
                $this->pushes[] = $operations;

                return Http::response(['data' => ['results' => array_map(
                    static fn (array $operation): array => [
                        'op_id' => $operation['op_id'],
                        'status' => 'applied',
                        'status_code' => 200,
                        'body' => [],
                    ],
                    $operations,
                )]]);
            }

            if (str_contains($request->url(), '/sync/changes')) {
                return Http::response(['data' => [
                    'cursor' => 'c1',
                    'has_more' => false,
                    'changes' => [],
                    'deleted' => [],
                ]]);
            }

            return Http::response(['data' => []]);
        });
    }

    private function seedMirror(): void
    {
        $store = app(LocalStore::class);

        $store->put(LocalStore::LISTS, [
            'id' => 'list-1',
            'name' => 'Compra semanal',
            'household_id' => null,
            'updated_at' => '2026-11-20T10:00:00Z',
        ]);

        $store->put(LocalStore::LIST_ITEMS, [
            'id' => 'item-1',
            'list_id' => 'list-1',
            'product_id' => 'product-1',
            'custom_name' => null,
            'quantity' => 2,
            'unit' => 'un',
            'is_checked' => false,
            'notes' => null,
            'icon' => 'milk',
            'image_url' => null,
            'store_id' => null,
            'category_id' => null,
            'updated_at' => '2026-11-20T10:00:00Z',
            'product' => ['id' => 'product-1', 'name' => 'Leche', 'icon' => 'milk'],
        ]);
    }

    /**
     * Algo encolado que el push tiene que encontrar si corre.
     */
    private function queueItemUpdate(string $itemId = 'item-1'): void
    {
        app(Outbox::class)->enqueue(
            'put',
            ApiPath::forPush('/lists/list-1/items/'.$itemId),
            ['is_checked' => true],
            entity: LocalStore::LIST_ITEMS,
            entityId: $itemId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function online(): array
    {
        return ['online' => true, 'type' => 'wifi', 'metered' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private function offline(): array
    {
        return ['online' => false, 'type' => 'none', 'metered' => false];
    }

    public function test_the_first_online_event_drains_the_queue(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        AsyncTask::fake();

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);

        // El montaje sincroniza, pero con la cola vacía no hay push que mandar.
        $this->assertSame([], $this->pushes);

        $this->queueItemUpdate();
        $this->assertSame(1, app(Outbox::class)->pending());

        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes, 'El drenado de la conexión tiene que empujar la cola.');
        $this->assertSame(0, app(Outbox::class)->pending());
        $screen->assertSet('offline', false);
    }

    public function test_a_second_online_event_inside_the_cooldown_does_not_drain_again(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        $fake = AsyncTask::fake();

        config(['offline.drain_cooldown_seconds' => 30]);

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);

        $this->queueItemUpdate('item-1');
        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes);
        $this->assertSame(0, app(Outbox::class)->pending());
        $this->assertSame(1, $fake->count(), 'El primer evento encola un solo drenado.');

        // Un pendiente nuevo: si el push volviera a correr, la cola se vaciaría.
        $this->queueItemUpdate('item-2');

        $this->travel(10)->seconds();
        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes, 'Dentro del enfriamiento no se vuelve a empujar.');
        $this->assertSame(1, app(Outbox::class)->pending(), 'El pendiente sigue ahí: el push no corrió.');
        $this->assertSame(1, $fake->count(), 'Dentro del enfriamiento no se encola otro drenado.');
        $screen->assertSet('offline', false);
    }

    public function test_it_drains_again_once_the_cooldown_has_passed(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        AsyncTask::fake();

        config(['offline.drain_cooldown_seconds' => 30]);

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);

        $this->queueItemUpdate('item-1');
        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes);

        $this->queueItemUpdate('item-2');

        $this->travel(31)->seconds();
        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(2, $this->pushes, 'Pasado el enfriamiento el evento vuelve a drenar.');
        $this->assertSame(0, app(Outbox::class)->pending());
    }

    public function test_an_offline_event_never_drains(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        $fake = AsyncTask::fake();

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);

        $this->queueItemUpdate();
        $screen->emitNative(NetworkStatusChanged::class, $this->offline());

        $this->assertSame([], $this->pushes, 'Sin red no hay push que mandar.');
        $this->assertSame(1, app(Outbox::class)->pending());
        $this->assertSame(0, $fake->count(), 'Sin red no se encola un drenado.');
        $screen->assertSet('offline', true);
    }

    /**
     * El enfriamiento es sólo del drenado que dispara la conexión: los gestos que
     * encolan (tildar, agregar) tienen que vaciar la cola igual.
     */
    public function test_a_manual_drain_is_not_throttled_by_the_cooldown(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        AsyncTask::fake();

        config(['offline.drain_cooldown_seconds' => 30]);

        $screen = Native::test(ListDetail::class, ['list' => 'list-1']);

        $this->queueItemUpdate('item-1');
        $screen->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes);

        // Dentro del enfriamiento, un gesto del usuario drena igual.
        // Otro producto (product-1 ya está pendiente y los duplicados se descartan).
        $screen->call('addProduct', 'product-2', 'Pan', 'bread');

        $this->assertCount(2, $this->pushes, 'El drenado del gesto no se frena por el enfriamiento.');
        $this->assertSame(0, app(Outbox::class)->pending());
    }

    /**
     * El enfriamiento tiene que sobrevivir al evento: en el dispositivo cada
     * evento nativo llega en su propio request y la instancia del componente es
     * otra. Si la marca viviera en una propiedad, acá empezaría de cero.
     */
    public function test_the_cooldown_survives_a_fresh_component_instance(): void
    {
        $this->connect();
        $this->seedMirror();
        $this->fakeApi();
        AsyncTask::fake();

        config(['offline.drain_cooldown_seconds' => 30]);

        $first = Native::test(ListDetail::class, ['list' => 'list-1']);
        $this->queueItemUpdate('item-1');
        $first->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes);

        // Otra instancia, como el request siguiente del mismo evento nativo.
        $second = Native::test(ListDetail::class, ['list' => 'list-1']);
        $this->queueItemUpdate('item-2');
        $this->travel(5)->seconds();
        $second->emitNative(NetworkStatusChanged::class, $this->online());

        $this->assertCount(1, $this->pushes, 'Una instancia nueva sigue viendo el enfriamiento.');
        $this->assertSame(1, app(Outbox::class)->pending());
    }
}
