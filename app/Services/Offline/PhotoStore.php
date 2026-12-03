<?php

namespace App\Services\Offline;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Copia local de una foto elegida por el usuario, mientras espera subir.
 *
 * El picker devuelve una ruta que el sistema puede borrar cuando le convenga
 * (caché, limpieza de almacenamiento). Si la subida falla y guardáramos esa
 * ruta, el reintento se encontraría con un archivo ausente y la foto se
 * perdería sin que nadie se entere.
 *
 * Por eso al elegir se copia acá, con un id estable, y la cola referencia
 * siempre la copia. El archivo local sólo se borra cuando la subida terminó
 * bien, o cuando el usuario descarta la receta.
 */
final class PhotoStore
{
    public function __construct(private readonly ?string $directory = null) {}

    /**
     * Guarda una copia y devuelve lo que la cola necesita para subirla.
     *
     * @return array{id: string, path: string, mime: string, bytes: int}
     */
    public function keep(string $sourcePath): array
    {
        if (! File::exists($sourcePath)) {
            throw new \RuntimeException("La foto elegida ya no está en {$sourcePath}");
        }

        File::ensureDirectoryExists($this->directory());

        $id = (string) Str::uuid();
        $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'jpg');
        $path = $this->directory().'/'.$id.'.'.$extension;

        if (! File::copy($sourcePath, $path)) {
            throw new \RuntimeException("No se pudo guardar la copia local de la foto en {$path}");
        }

        return [
            'id' => $id,
            'path' => $path,
            'mime' => $this->mime($path),
            'bytes' => (int) File::size($path),
        ];
    }

    /** Ruta del archivo local, o null si ya no está. */
    public function path(string $photoId): ?string
    {
        foreach (File::glob($this->directory().'/'.$photoId.'.*') ?: [] as $candidate) {
            return $candidate;
        }

        return null;
    }

    /**
     * Se llama sólo cuando la subida terminó bien o el usuario descartó la
     * foto. Nunca ante un error: el archivo es la única copia que queda.
     */
    public function forget(string $photoId): void
    {
        $path = $this->path($photoId);

        if ($path !== null) {
            File::delete($path);
        }
    }

    /**
     * El mime se detecta por contenido, pero sólo se confía en el resultado si
     * es una imagen: un archivo con bytes raros se detecta como texto y el
     * servidor lo rechazaría con 415. En ese caso manda la extensión, que es lo
     * que el picker ya validó.
     */
    private function mime(string $path): string
    {
        $detected = File::mimeType($path);

        if (is_string($detected) && str_starts_with($detected, 'image/')) {
            return $detected;
        }

        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    private function directory(): string
    {
        return $this->directory ?? storage_path('app/pending-photos');
    }
}
