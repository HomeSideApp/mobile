<?php

namespace App\Services\Offline\Listeners;

use App\Services\Offline\LocalStore;
use HomeSide\Outbox\Events\EntryApplied;

/**
 * Refleja en el espejo lo que el servidor aceptó.
 *
 * Es la aplicación optimista que antes vivía en el motor: la UI ve su propio
 * cambio sin esperar al próximo delta. El evento llega **antes** de que el
 * flusher borre la fila, así que la entrada todavía sirve para saber qué se
 * aplicó.
 *
 * Las fotos no son entidades del espejo: su respuesta es la de un multipart y
 * escribe en el servidor, no en la copia local.
 */
final class ApplyEntryToMirror
{
    public function __construct(
        private readonly LocalStore $store = new LocalStore,
    ) {}

    public function handle(EntryApplied $event): void
    {
        $entity = (string) $event->entry->entity;

        if ($entity === '' || $entity === 'recipe_photo') {
            return;
        }

        $body = is_array($event->response['body'] ?? null) ? $event->response['body'] : [];

        if ($body === []) {
            return;
        }

        // La respuesta puede venir envuelta en `data` o ser el recurso pelado.
        $resource = is_array($body['data'] ?? null) ? $body['data'] : $body;

        if (($resource['id'] ?? null) === null) {
            return;
        }

        if (strtoupper((string) $event->entry->op) === 'DELETE') {
            $this->store->forget($entity, (string) $event->entry->entity_id);

            return;
        }

        $this->store->put($entity, $resource);
    }
}
