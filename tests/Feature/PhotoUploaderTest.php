<?php

namespace Tests\Feature;

use App\Exceptions\HomesideException;
use App\Services\Offline\PhotoStore;
use App\Services\Offline\PhotoUploader;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Una foto encolada nunca puede perderse por un fallo de subida: el archivo
 * local es la única copia que queda cuando el picker ya limpió la suya. Y el
 * reintento tiene que decidirse por el motivo, no por el código crudo: un 422
 * reintentado para siempre es tan malo como un archivo perdido.
 */
class PhotoUploaderTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = storage_path('app/pending-photos-test-'.uniqid());
        File::ensureDirectoryExists($this->tmp);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    private function pickedPhoto(): string
    {
        // Bytes de cabecera JPEG reales: el store detecta el mime por
        // contenido, así que un texto cualquiera no ejercita el camino real.
        $source = $this->tmp.'/picked.jpg';
        File::put($source, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");

        return $source;
    }

    private function enqueue(PhotoStore $photos, string $source): array
    {
        $photo = $photos->keep($source);

        OutboxEntry::query()->create([
            'op' => 'post',
            'path' => '/recipes/recipe-1/image',
            'payload' => json_encode([
                'photo_id' => $photo['id'],
                'target' => 'cover',
            ]),
            'idempotency_key' => (string) Str::uuid(),
            'entity' => 'recipe_photo',
            'entity_id' => $photo['id'],
            'attempts' => 0,
            'state' => 'pending',
            'created_at' => now()->toIso8601String(),
        ]);

        return $photo;
    }

    private function uploader(PhotoStore $photos, \Closure $send): PhotoUploader
    {
        return new PhotoUploader($photos, $send);
    }

    public function test_a_picked_photo_is_copied_so_the_queue_never_points_at_the_picker(): void
    {
        $photos = new PhotoStore($this->tmp);
        $source = $this->pickedPhoto();

        $photo = $photos->keep($source);
        File::delete($source);

        $this->assertNotNull($photos->path($photo['id']));
        $this->assertSame('image/jpeg', $photo['mime']);
    }

    public function test_a_network_failure_keeps_the_file_and_the_entry_pending(): void
    {
        $photos = new PhotoStore($this->tmp);
        $photo = $this->enqueue($photos, $this->pickedPhoto());

        $counts = $this->uploader($photos, function (): void {
            throw HomesideException::network('sin red');
        })->run();

        $this->assertSame(['uploaded' => 0, 'retried' => 1, 'failed' => 0], $counts);
        $this->assertNotNull($photos->path($photo['id']), 'El archivo local no se borra ante un error.');

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(1, $entry->attempts);
        $this->assertSame(HomesideException::NETWORK, $entry->last_error);
    }

    public function test_a_rejected_payload_is_terminal_and_still_keeps_the_file(): void
    {
        $photos = new PhotoStore($this->tmp);
        $photo = $this->enqueue($photos, $this->pickedPhoto());

        $counts = $this->uploader($photos, function (): void {
            throw HomesideException::validation(['image' => ['La imagen es demasiado grande.']], 422);
        })->run();

        $this->assertSame(['uploaded' => 0, 'retried' => 0, 'failed' => 1], $counts);
        $this->assertNotNull($photos->path($photo['id']));

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('failed', $entry->state);
        $this->assertSame(HomesideException::VALIDATION, $entry->last_error);
    }

    public function test_a_successful_upload_drops_the_entry_and_the_local_copy(): void
    {
        $photos = new PhotoStore($this->tmp);
        $photo = $this->enqueue($photos, $this->pickedPhoto());

        $counts = $this->uploader($photos, function (OutboxEntry $entry, string $path, array $payload): void {
            $this->assertFileExists($path);
            $this->assertSame('cover', $payload['target']);
        })->run();

        $this->assertSame(['uploaded' => 1, 'retried' => 0, 'failed' => 0], $counts);
        $this->assertSame(0, OutboxEntry::query()->where('entity', 'recipe_photo')->count());
        $this->assertNull($photos->path($photo['id']), 'Con la subida confirmada la copia ya no hace falta.');
    }

    public function test_an_entry_whose_file_disappeared_fails_without_blaming_the_server(): void
    {
        $photos = new PhotoStore($this->tmp);
        $photo = $this->enqueue($photos, $this->pickedPhoto());
        $photos->forget($photo['id']);

        $counts = $this->uploader($photos, function (): void {
            $this->fail('No debería intentar subir un archivo que no está.');
        })->run();

        $this->assertSame(['uploaded' => 0, 'retried' => 0, 'failed' => 1], $counts);

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('failed', $entry->state);
        $this->assertSame('missing_local_file', $entry->last_error);
    }

    public function test_a_failed_photo_can_be_retried_after_the_user_fixes_it(): void
    {
        $photos = new PhotoStore($this->tmp);
        $photo = $this->enqueue($photos, $this->pickedPhoto());

        $uploader = $this->uploader($photos, function (): void {
            throw HomesideException::validation(['image' => ['Formato no soportado.']], 422);
        });

        $uploader->run();
        $this->assertSame(1, OutboxEntry::query()->where('state', 'failed')->count());

        $this->assertTrue($uploader->retry($photo['id']));

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('pending', $entry->state);
        $this->assertSame(0, $entry->attempts);
        $this->assertNull($entry->last_error);
    }
}
