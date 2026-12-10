<?php

namespace App\Services\Offline;

/**
 * Traducción entre las dos formas de ruta que usa la app.
 *
 * Las pantallas encolan rutas relativas al cliente HTTP (`.../api/v1` +
 * path), pero `/sync/push` espera `/v1/...` y el servidor le antepone `/api`
 * cuando ve ese prefijo. El cliente multipart, en cambio, ya lleva `/api/v1` en
 * su base, así que sus rutas van sin prefijo.
 *
 * El paquete de la cola no conoce este contrato —sólo normaliza a una barra
 * inicial—, así que la traducción vive acá y todo encolado pasa por acá.
 */
final class ApiPath
{
    /**
     * Ruta como la espera el lote de `/sync/push`: `/v1/...`.
     */
    public static function forPush(string $path): string
    {
        $normalized = '/'.ltrim($path, '/');

        return str_starts_with($normalized, '/v1/') || $normalized === '/v1'
            ? $normalized
            : '/v1'.$normalized;
    }

    /**
     * Ruta relativa a la base del cliente (`.../api/v1`), sin el prefijo de
     * versión que el cliente ya agrega. Es la inversa de {@see forPush()}.
     */
    public static function forClient(string $path): string
    {
        $normalized = '/'.ltrim($path, '/');

        if ($normalized === '/v1') {
            return '/';
        }

        return str_starts_with($normalized, '/v1/')
            ? substr($normalized, 3)
            : $normalized;
    }
}
