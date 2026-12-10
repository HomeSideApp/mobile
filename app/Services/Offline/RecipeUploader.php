<?php

namespace App\Services\Offline;

use App\Exceptions\HomesideException;
use App\Services\Homeside\RecipesService;
use HomeSide\Outbox\OutboxEntry;

/**
 * Sube las recetas escritas sin conexión.
 *
 * No pueden viajar por `/sync/push`: ese lote tiene una lista blanca de
 * operaciones y crear una receta no está en ella (el servidor responde
 * `sync_operation_not_allowed`). El payload queda en la cola igual —para no
 * perderlo— y lo manda este servicio cuando hay red, con la misma clave de
 * idempotencia, así que un alta que llegó al servidor antes del corte no se
 * duplica.
 */
final class RecipeUploader
{
    public function __construct(private readonly RecipesService $recipes) {}

    /**
     * @return array{uploaded: int, retried: int, failed: int}
     */
    public function run(): array
    {
        $counts = ['uploaded' => 0, 'retried' => 0, 'failed' => 0];

        $entries = OutboxEntry::query()
            ->where('entity', 'recipe')
            ->where('state', 'pending')
            ->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $counts[$this->upload($entry)]++;
        }

        return $counts;
    }

    /** @return 'uploaded'|'retried'|'failed' */
    private function upload(OutboxEntry $entry): string
    {
        try {
            $this->recipes->create($entry->body(), (string) $entry->idempotency_key);
        } catch (HomesideException $exception) {
            $terminal = ! $exception->isRetryable();

            $entry->update([
                'attempts' => $entry->attempts + 1,
                'last_error' => mb_substr($exception->reason, 0, 1000),
                'state' => $terminal ? 'failed' : 'pending',
            ]);

            return $terminal ? 'failed' : 'retried';
        }

        $entry->delete();

        return 'uploaded';
    }

    /**
     * Reintento manual de una receta que el servidor rechazó. La entrada nunca
     * se borra por un rechazo: el contenido es lo único que queda.
     */
    public function retry(string $entityId): bool
    {
        return OutboxEntry::query()
            ->where('entity', 'recipe')
            ->where('entity_id', $entityId)
            ->update(['state' => 'pending', 'attempts' => 0, 'last_error' => null]) > 0;
    }
}
