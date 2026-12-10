<?php

namespace App\Services\Offline\Listeners;

use App\Services\Offline\PhotoStore;
use HomeSide\Outbox\Events\EntryApplied;

/**
 * Suelta la copia local de una foto recién cuando el servidor la aceptó.
 *
 * El evento llega antes del borrado de la fila, así que la entrada todavía
 * tiene el `photo_id` del payload. Ante un rechazo o una caída de red el
 * listener no corre y el archivo sigue ahí: es la única copia que queda si el
 * picker ya borró la suya.
 */
final class ForgetUploadedPhoto
{
    public function __construct(
        private readonly PhotoStore $photos = new PhotoStore,
    ) {}

    public function handle(EntryApplied $event): void
    {
        if ((string) $event->entry->entity !== 'recipe_photo') {
            return;
        }

        $photoId = (string) ($event->entry->body()['photo_id'] ?? '');

        if ($photoId !== '') {
            $this->photos->forget($photoId);
        }
    }
}
