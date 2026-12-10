<?php

namespace App\Services\Offline;

use App\Exceptions\HomesideException;
use HomeSide\Outbox\OutboxEntry;

/**
 * Sube las fotos encoladas, con reintento decidido por el motivo del fallo.
 *
 * Las fotos no viajan por `/sync/push`: ese contrato es JSON y una foto es
 * multipart. Por eso viven en la misma cola (para tener `attempts`, estado y
 * reintento manual como todo lo demás) y las sube el canal `photo` del flusher
 * (`MultipartUploadTransport`), que comparte estas mismas reglas.
 *
 * Regla que no se negocia: **el archivo local no se borra ante un error**. Es
 * la única copia que queda si el original del picker ya no existe.
 */
final class PhotoUploader
{
    public function __construct(
        private readonly PhotoStore $photos,
        private readonly \Closure $send,
    ) {}

    /**
     * @return array{uploaded: int, retried: int, failed: int}
     */
    public function run(): array
    {
        $counts = ['uploaded' => 0, 'retried' => 0, 'failed' => 0];

        $entries = OutboxEntry::query()
            ->where('entity', 'recipe_photo')
            ->where('state', 'pending')
            ->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $result = $this->upload($entry);
            $counts[$result]++;
        }

        return $counts;
    }

    /** @return 'uploaded'|'retried'|'failed' */
    private function upload(OutboxEntry $entry): string
    {
        $payload = $entry->body();
        $photoId = (string) ($payload['photo_id'] ?? '');
        $path = $this->photos->path($photoId);

        if ($path === null) {
            // El archivo local no está: no hay nada que reintentar y tampoco se
            // puede culpar al servidor.
            $entry->update([
                'state' => 'failed',
                'last_error' => 'missing_local_file',
            ]);

            return 'failed';
        }

        try {
            ($this->send)($entry, $path, $payload);
        } catch (HomesideException $exception) {
            return $this->handleFailure($entry, $exception);
        }

        // Subida confirmada: recién ahora la copia local deja de hacer falta.
        $this->photos->forget($photoId);
        $entry->delete();

        return 'uploaded';
    }

    /**
     * La clasificación no se inventa acá: `HomesideException::isRetryable()` ya
     * decide si reintentar tiene sentido (red, límite de tasa, 5xx). Un 422 es
     * un rechazo del contenido, y reintentarlo para siempre es peor que decirle
     * al usuario qué pasó.
     */
    private function handleFailure(OutboxEntry $entry, HomesideException $exception): string
    {
        $terminal = ! $exception->isRetryable();

        $entry->update([
            'attempts' => $entry->attempts + 1,
            'last_error' => mb_substr($exception->reason, 0, 1000),
            'state' => $terminal ? 'failed' : 'pending',
        ]);

        return $terminal ? 'failed' : 'retried';
    }

    /**
     * Vuelve a poner en cola una foto fallida. Lo usa la pantalla cuando el
     * usuario arregla lo que el servidor rechazó (por ejemplo, una imagen
     * demasiado grande) o cuando pide reintentar a mano.
     */
    public function retry(string $photoId): bool
    {
        $updated = OutboxEntry::query()
            ->where('entity', 'recipe_photo')
            ->where('entity_id', $photoId)
            ->update([
                'state' => 'pending',
                'attempts' => 0,
                'last_error' => null,
            ]);

        return $updated > 0;
    }
}
