<?php

namespace App\Services\Offline\Transports;

use App\Exceptions\HomesideException;
use App\Services\Offline\PhotoSender;
use App\Services\Offline\PhotoStore;
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use HomeSide\Outbox\Transport\TransportUnavailable;

/**
 * Canal `photo`: sube las fotos de receta, una por request multipart.
 *
 * No comparte el lote de `/sync/push` porque ese contrato es JSON. La fila vive
 * en la misma tabla que todo lo demás —para tener intentos, estado y reintento
 * manual— y el flusher la trata como cualquier otra: `applied` la borra,
 * `rejected` la deja fallada y `retry_later` la reintenta después.
 *
 * Regla que no se negocia: **el archivo local no se borra ante un error**. La
 * copia se descarta recién cuando la subida se aplicó, y de eso se encarga un
 * listener de `EntryApplied`.
 */
final class MultipartUploadTransport implements Transport
{
    public function __construct(
        private readonly PhotoStore $photos = new PhotoStore,
        private readonly PhotoSender $sender = new PhotoSender,
    ) {}

    /**
     * @param  iterable<int, OutboxEntry>  $entries
     * @return list<EntryOutcome>
     *
     * @throws TransportUnavailable
     */
    public function send(iterable $entries): iterable
    {
        $outcomes = [];

        foreach ($entries as $entry) {
            // Cualquier otra entidad no es de este canal.
            if ((string) $entry->entity !== 'recipe_photo') {
                continue;
            }

            $payload = $entry->body();
            $photoId = (string) ($payload['photo_id'] ?? '');
            $path = $photoId !== '' ? $this->photos->path($photoId) : null;

            if ($path === null) {
                // El archivo local no está: no hay nada que reintentar y tampoco
                // se puede culpar al servidor.
                $outcomes[] = EntryOutcome::rejected($entry->idempotency_key, 'missing_local_file');

                continue;
            }

            try {
                $response = ($this->sender)($entry, $path, $payload);
            } catch (HomesideException $exception) {
                // Falla de red: no llegó nada, así que no se gasta un intento y
                // la foto sigue en disco como estaba.
                if ($exception->reason === HomesideException::NETWORK) {
                    throw new TransportUnavailable($exception->getMessage(), 0, $exception);
                }

                // `isRetryable()` ya decide si reintentar tiene sentido (límite
                // de tasa, 5xx). Un 422 es del contenido, no de la red.
                $outcomes[] = $exception->isRetryable()
                    ? EntryOutcome::retryLater($entry->idempotency_key, $this->reasonFor($exception))
                    : EntryOutcome::rejected($entry->idempotency_key, $this->reasonFor($exception));

                continue;
            }

            $outcomes[] = EntryOutcome::applied($entry->idempotency_key, $response);
        }

        return $outcomes;
    }

    private function reasonFor(HomesideException $exception): string
    {
        return mb_substr($exception->reason, 0, 1000);
    }
}
