<?php

namespace App\Services\Offline;

use App\Exceptions\HomesideException;
use App\Services\Homeside\Session;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Support\Facades\File;

/**
 * La subida multipart de una foto encolada, sin decidir nada más.
 *
 * Es la lógica que antes vivía en el closure que recibía `PhotoUploader`: lee
 * la copia local y la manda con la clave de idempotencia de la entrada, así un
 * reintento después de un corte no duplica la imagen.
 *
 * No borra el archivo local ni toca la fila: eso lo decide quien llama, porque
 * el archivo es la única copia que queda si la subida no se confirmó.
 */
final class PhotoSender
{
    public function __construct(
        private readonly Session $session = new Session,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws HomesideException
     */
    public function __invoke(OutboxEntry $entry, string $path, array $payload): array
    {
        return $this->session->client()->uploadFile(
            // La base del cliente ya lleva `/api/v1`: la ruta guardada en la
            // cola está en la forma del push y no se puede mandar tal cual.
            ApiPath::forClient((string) $entry->path),
            'image',
            (string) File::get($path),
            basename($path),
            [],
            (string) $entry->idempotency_key,
        );
    }
}
