<?php

namespace Tests\Feature;

use App\Exceptions\HomesideException;
use App\Services\Offline\ApiPath;
use App\Services\Offline\LocalStore;
use App\Services\Offline\PhotoStore;
use App\Services\Offline\SyncEngine;
use App\Services\Offline\Transports\MultipartUploadTransport;
use App\Services\Offline\Transports\SyncPushTransport;
use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\OutboxFlusher;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\TransportUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * La cola del paquete `homeside/laravel-outbox` con los transportes de la app.
 *
 * Lo que se prueba acá es la costura: que el transporte de `sync` hable el
 * contrato de `/sync/push`, que la foto viaje por multipart sin tocar ese lote,
 * y que el reporte del flusher conserve la forma que esperan `run()` y la UI.
 */
class OutboxPackageTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/homeside-outbox-photo-'.uniqid('', true);
        File::ensureDirectoryExists($this->tmp);
        $this->app->instance(PhotoStore::class, new PhotoStore($this->tmp));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    private function enqueue(string $op, string $path, array $payload = [], ?string $entity = null, ?string $entityId = null, string $sender = 'sync'): OutboxEntry
    {
        return app(Outbox::class)->enqueue($op, ApiPath::forPush($path), $payload, sender: $sender, entity: $entity, entityId: $entityId);
    }

    /**
     * @return list<OutboxEntry>
     */
    private function entries(): array
    {
        return OutboxEntry::query()->orderBy('id')->get()->all();
    }

    private function pickedPhoto(): array
    {
        $source = $this->tmp.'/picked.jpg';
        File::put($source, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");

        return app(PhotoStore::class)->keep($source);
    }

    public function test_the_channels_resolve_to_the_app_transports(): void
    {
        $this->assertSame(SyncPushTransport::class, config('outbox.channels.sync'));
        $this->assertSame(MultipartUploadTransport::class, config('outbox.channels.photo'));
    }

    public function test_the_sync_transport_speaks_the_push_contract(): void
    {
        $this->connect();

        $first = $this->enqueue('put', '/lists/list-1/items/item-1', ['is_checked' => true], LocalStore::LIST_ITEMS, 'item-1');
        $second = $this->enqueue('delete', '/lists/list-1/items/item-2', [], LocalStore::LIST_ITEMS, 'item-2');

        Http::fake(['*/api/v1/sync/push' => Http::response(['data' => ['results' => [
            ['op_id' => $first->idempotency_key, 'status' => 'applied', 'status_code' => 200, 'body' => ['data' => ['id' => 'item-1']]],
            ['op_id' => $second->idempotency_key, 'status' => 'applied', 'status_code' => 204, 'body' => []],
        ]]])]);

        $outcomes = $this->collect(app(SyncPushTransport::class)->send($this->entries()));

        Http::assertSent(function ($request): bool {
            $operations = $request['operations'] ?? [];

            return str_contains($request->url(), '/sync/push')
                && count($operations) === 2
                && Str::isUuid((string) ($operations[0]['op_id'] ?? ''))
                && $operations[0]['method'] === 'PUT'
                && $operations[0]['path'] === '/v1/lists/list-1/items/item-1'
                && $operations[0]['body'] === ['is_checked' => true]
                && $operations[1]['method'] === 'DELETE';
        });

        $this->assertCount(2, $outcomes);
        $this->assertSame(EntryOutcome::APPLIED, $outcomes[0]->kind());
        $this->assertSame($first->idempotency_key, $outcomes[0]->key());
        $this->assertSame(['data' => ['id' => 'item-1']], $outcomes[0]->response()['body']);
    }

    public function test_a_server_side_failure_retries_later_and_a_rejection_is_terminal(): void
    {
        $this->connect();

        $retry = $this->enqueue('put', '/lists/l/items/i1', [], LocalStore::LIST_ITEMS, 'i1');
        $terminal = $this->enqueue('put', '/lists/l/items/i2', [], LocalStore::LIST_ITEMS, 'i2');

        Http::fake(['*/api/v1/sync/push' => Http::response(['data' => ['results' => [
            ['op_id' => $retry->idempotency_key, 'status' => 'failed', 'status_code' => 503, 'body' => ['message' => 'caído']],
            ['op_id' => $terminal->idempotency_key, 'status' => 'conflict', 'status_code' => 409, 'body' => ['message' => 'viejo']],
        ]]])]);

        $outcomes = $this->collect(app(SyncPushTransport::class)->send($this->entries()));

        $this->assertSame(EntryOutcome::RETRY_LATER, $outcomes[0]->kind());
        $this->assertSame(EntryOutcome::REJECTED, $outcomes[1]->kind());
        $this->assertSame(['message' => 'caído'], json_decode((string) $outcomes[0]->error(), true));
        $this->assertSame(['message' => 'viejo'], json_decode((string) $outcomes[1]->error(), true));
    }

    public function test_the_sync_transport_leaves_photos_and_recipes_to_their_own_channels(): void
    {
        $this->connect();

        $this->enqueue('post', '/recipes/r1/image', ['photo_id' => 'p1', 'target' => 'cover'], 'recipe_photo', 'p1');
        $this->enqueue('post', '/recipes', ['name' => 'Tortilla'], 'recipe', 'offline-1');

        $outcomes = $this->collect(app(SyncPushTransport::class)->send($this->entries()));

        $this->assertSame([], $outcomes);
        Http::assertNothingSent();
        $this->assertSame(2, app(Outbox::class)->pending(), 'Ninguna fila se toca sin haber intentado nada.');
    }

    /**
     * Una receta pendiente no puede tapar un ítem.
     *
     * El lote de `sync` se corta antes de que el transporte filtre: si las
     * recetas compartieran el canal, un puñado de ellas llenaría el corte y el
     * push de ítems quedaría esperando a que se suban (y no se suben por acá).
     */
    public function test_a_pending_recipe_does_not_fill_the_sync_batch(): void
    {
        $this->connect();

        config(['outbox.batch_size' => 2]);

        // Primero las recetas, que es el orden que las pondría delante del ítem.
        $this->enqueue('post', '/recipes', ['name' => 'Tortilla'], 'recipe', 'offline-1', 'recipe');
        $this->enqueue('post', '/recipes', ['name' => 'Paella'], 'recipe', 'offline-2', 'recipe');
        $this->enqueue('put', '/lists/l1/items/i1', ['checked' => true], 'list_item', 'i1');

        Http::fake(['*/sync/push' => Http::response(['results' => [
            ['op_id' => app(OutboxEntry::class)->query()->where('entity', 'list_item')->value('idempotency_key'), 'status' => 'applied', 'body' => ['data' => ['id' => 'i1']]],
        ]], 200)]);

        $report = app(OutboxFlusher::class)->flush();

        $this->assertSame(1, $report->applied, 'El ítem viajó aunque hubiera recetas delante.');
        $this->assertSame(2, app(Outbox::class)->pending(), 'Las recetas siguen esperando a su propio uploader.');
        $this->assertSame('recipe', (string) OutboxEntry::query()->where('entity', 'recipe')->value('sender'));
    }

    public function test_the_push_report_keeps_the_shape_the_engine_returns(): void
    {
        $this->connect();

        $applied = $this->enqueue('put', '/lists/l/items/i1', [], LocalStore::LIST_ITEMS, 'i1');
        $rejected = $this->enqueue('put', '/lists/l/items/i2', [], LocalStore::LIST_ITEMS, 'i2');
        $retried = $this->enqueue('put', '/lists/l/items/i3', [], LocalStore::LIST_ITEMS, 'i3');

        Http::fake(['*/api/v1/sync/push' => Http::response(['data' => ['results' => [
            ['op_id' => $applied->idempotency_key, 'status' => 'applied', 'status_code' => 200, 'body' => []],
            ['op_id' => $rejected->idempotency_key, 'status' => 'rejected', 'status_code' => 422, 'body' => []],
            ['op_id' => $retried->idempotency_key, 'status' => 'failed', 'status_code' => 500, 'body' => []],
        ]]])]);

        $result = app(SyncEngine::class)->push();

        // La forma pública sigue siendo la de siempre: `applied` + `failed`.
        $this->assertSame(1, $result['applied']);
        $this->assertSame(2, $result['failed'], 'Un rechazo y un 5xx cuentan como fallo del push.');

        $this->assertSame('failed', OutboxEntry::query()->where('entity_id', 'i2')->firstOrFail()->state);
        $this->assertSame('pending', OutboxEntry::query()->where('entity_id', 'i3')->firstOrFail()->state);
    }

    public function test_a_network_failure_is_a_network_failure_and_spends_no_attempts(): void
    {
        $this->connect();

        $entry = $this->enqueue('put', '/lists/l/items/i1', [], LocalStore::LIST_ITEMS, 'i1');

        Http::fake(fn () => throw new ConnectionException('sin red'));

        try {
            app(SyncEngine::class)->push();
            $this->fail('Sin red, el push tiene que avisar que falló el transporte.');
        } catch (HomesideException $exception) {
            $this->assertSame(HomesideException::NETWORK, $exception->reason);
        }

        $entry->refresh();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(0, $entry->attempts, 'No llegó al servidor: no puede gastar un intento.');
    }

    public function test_an_applied_entry_updates_the_mirror_and_a_delete_removes_it(): void
    {
        $this->connect();

        $store = app(LocalStore::class);
        $store->put(LocalStore::LIST_ITEMS, ['id' => 'item-1', 'list_id' => 'list-1', 'is_checked' => false]);

        $update = $this->enqueue('put', '/lists/list-1/items/item-1', ['is_checked' => true], LocalStore::LIST_ITEMS, 'item-1');

        Http::fake(['*/api/v1/sync/push' => Http::response(['data' => ['results' => [
            ['op_id' => $update->idempotency_key, 'status' => 'applied', 'status_code' => 200, 'body' => [
                'data' => ['id' => 'item-1', 'list_id' => 'list-1', 'is_checked' => true],
            ]],
        ]]])]);

        app(SyncEngine::class)->push();

        $this->assertTrue((bool) ($store->find(LocalStore::LIST_ITEMS, 'item-1')['is_checked'] ?? false));

        $this->fakeHttp(['*/api/v1/sync/push' => Http::response(['data' => ['results' => []]])]);

        $delete = $this->enqueue('delete', '/lists/list-1/items/item-1', [], LocalStore::LIST_ITEMS, 'item-1');

        $this->fakeHttp(['*/api/v1/sync/push' => Http::response(['data' => ['results' => [
            ['op_id' => $delete->idempotency_key, 'status' => 'applied', 'status_code' => 200, 'body' => [
                'data' => ['id' => 'item-1'],
            ]],
        ]]])]);

        app(SyncEngine::class)->push();

        $this->assertNull($store->find(LocalStore::LIST_ITEMS, 'item-1'), 'La baja aplicada se refleja en el espejo.');
    }

    public function test_a_photo_travels_multipart_on_its_own_channel(): void
    {
        $this->connect();

        $photo = $this->pickedPhoto();

        $entry = app(Outbox::class)->enqueue(
            'post',
            ApiPath::forPush('/recipes/recipe-1/image'),
            ['photo_id' => $photo['id'], 'target' => 'cover'],
            sender: 'photo',
            entity: 'recipe_photo',
            entityId: $photo['id'],
        );

        Http::fake(['*/api/v1/recipes/recipe-1/image' => Http::response(['data' => ['id' => 'photo-1']])]);

        $report = app(OutboxFlusher::class)->flush();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/api/v1/recipes/recipe-1/image')
            && ! str_contains($request->url(), '/sync/push')
            && str_contains($request->body(), 'JFIF'));

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/sync/push'));

        $this->assertSame(1, $report->applied);
        $this->assertNull(OutboxEntry::query()->find($entry->id));
        $this->assertNull(app(PhotoStore::class)->path($photo['id']), 'Con la subida confirmada la copia ya no hace falta.');
    }

    public function test_a_photo_the_server_rejects_is_terminal_and_keeps_the_local_copy(): void
    {
        $this->connect();

        $photo = $this->pickedPhoto();

        app(Outbox::class)->enqueue(
            'post',
            ApiPath::forPush('/recipes/recipe-1/image'),
            ['photo_id' => $photo['id'], 'target' => 'cover'],
            sender: 'photo',
            entity: 'recipe_photo',
            entityId: $photo['id'],
        );

        Http::fake(['*/api/v1/recipes/recipe-1/image' => Http::response(['message' => 'La imagen es demasiado grande'], 422)]);

        $report = app(OutboxFlusher::class)->flush();

        $this->assertSame(1, $report->failed);

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('failed', $entry->state);
        $this->assertSame(HomesideException::VALIDATION, $entry->last_error);
        $this->assertNotNull(app(PhotoStore::class)->path($photo['id']), 'Un rechazo no borra la única copia que queda.');
    }

    public function test_a_network_failure_on_the_photo_channel_aborts_without_touching_the_row(): void
    {
        $this->connect();

        $photo = $this->pickedPhoto();

        app(Outbox::class)->enqueue(
            'post',
            ApiPath::forPush('/recipes/recipe-1/image'),
            ['photo_id' => $photo['id'], 'target' => 'cover'],
            sender: 'photo',
            entity: 'recipe_photo',
            entityId: $photo['id'],
        );

        Http::fake(fn () => throw new ConnectionException('sin red'));

        $report = app(OutboxFlusher::class)->flush();

        $this->assertTrue($report->unavailable);

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(0, $entry->attempts, 'Sin red no se gasta un intento ni se pierde la foto.');
        $this->assertNotNull(app(PhotoStore::class)->path($photo['id']));
    }

    /**
     * @param  iterable<int, EntryOutcome>  $outcomes
     * @return list<EntryOutcome>
     */
    private function collect(iterable $outcomes): array
    {
        return is_array($outcomes) ? array_values($outcomes) : array_values(iterator_to_array($outcomes));
    }

    public function test_the_transport_reports_an_unreachable_server_as_unavailable(): void
    {
        $this->connect();

        $this->enqueue('put', '/lists/l/items/i1', [], LocalStore::LIST_ITEMS, 'i1');

        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->expectException(TransportUnavailable::class);

        app(SyncPushTransport::class)->send($this->entries());
    }
}
