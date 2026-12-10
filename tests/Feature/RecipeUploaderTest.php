<?php

namespace Tests\Feature;

use App\Services\Homeside\RecipesService;
use App\Services\Offline\RecipeUploader;
use App\Services\Offline\SyncEngine;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * `/sync/push` no acepta crear recetas (`sync_operation_not_allowed`), así que
 * las que se escriben sin conexión las sube este servicio. Lo que está en juego
 * es que el texto que escribió el usuario no se pierda: ante un rechazo la
 * entrada queda, no se borra.
 */
class RecipeUploaderTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private function enqueue(): OutboxEntry
    {
        return OutboxEntry::query()->create([
            'op' => 'post',
            'path' => '/v1/recipes',
            'payload' => json_encode(['name' => 'Tortilla sin red', 'ingredients' => [], 'steps' => []]),
            'idempotency_key' => (string) Str::uuid(),
            'entity' => 'recipe',
            'entity_id' => 'offline-1',
            'attempts' => 0,
            'state' => 'pending',
            'created_at' => now()->toIso8601String(),
        ]);
    }

    private function uploader(): RecipeUploader
    {
        $this->connect();

        return new RecipeUploader(new RecipesService);
    }

    public function test_a_queued_recipe_uploads_and_leaves_the_queue(): void
    {
        $entry = $this->enqueue();
        $this->fakeHttp(['*/api/v1/recipes' => Http::response(['data' => ['id' => 'recipe-1']], 201)]);

        $counts = $this->uploader()->run();

        $this->assertSame(['uploaded' => 1, 'retried' => 0, 'failed' => 0], $counts);
        $this->assertNull(OutboxEntry::query()->find($entry->id));
    }

    public function test_a_network_failure_keeps_the_recipe_queued(): void
    {
        $entry = $this->enqueue();
        $this->fakeHttp(['*/api/v1/recipes' => fn () => throw new ConnectionException('sin red')]);

        $counts = $this->uploader()->run();

        $this->assertSame(['uploaded' => 0, 'retried' => 1, 'failed' => 0], $counts);

        $entry->refresh();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(1, $entry->attempts);
    }

    public function test_a_rejected_recipe_stays_with_its_content_and_can_be_retried(): void
    {
        $entry = $this->enqueue();
        $this->fakeHttp(['*/api/v1/recipes' => Http::response(['code' => 'validation_failed', 'message' => 'Nombre inválido'], 422)]);

        $uploader = $this->uploader();
        $counts = $uploader->run();

        $this->assertSame(['uploaded' => 0, 'retried' => 0, 'failed' => 1], $counts);

        $entry->refresh();
        $this->assertSame('failed', $entry->state);
        $this->assertSame('Tortilla sin red', $entry->body()['name'], 'El contenido no se pierde por un rechazo.');

        $this->assertTrue($uploader->retry('offline-1'));
        $entry->refresh();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(0, $entry->attempts);
    }

    public function test_the_sync_batch_does_not_try_to_create_recipes(): void
    {
        $this->enqueue();
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => ['results' => []]])]);

        app(SyncEngine::class)->push();

        $sent = array_filter(
            Http::recorded()->all(),
            static fn (array $pair): bool => str_contains($pair[0]->url(), '/sync/push'),
        );

        $this->assertSame([], array_values($sent), 'La receta la sube su propio servicio, no el lote.');
    }
}
