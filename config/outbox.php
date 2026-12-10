<?php

declare(strict_types=1);
use App\Services\Offline\Transports\MultipartUploadTransport;
use App\Services\Offline\Transports\SyncPushTransport;

return [

    /*
    |--------------------------------------------------------------------------
    | Tamaño de lote
    |--------------------------------------------------------------------------
    |
    | Cuántas entradas pendientes se entregan por lote a cada canal en cada
    | pasada del flusher. Lotes chicos mantienen los reintentos baratos; lotes
    | grandes amortizan el costo de red. El transporte decide qué hacer con el
    | lote completo, así que no conviene agrandarlo sin medir.
    |
    */

    'batch_size' => env('OUTBOX_BATCH_SIZE', 50),

    /*
    |--------------------------------------------------------------------------
    | Canales
    |--------------------------------------------------------------------------
    |
    | Mapa canal => Transport::class o el nombre del servicio en el contenedor.
    | Cada entrada guarda su canal en `sender` y sólo la procesa el transporte
    | de ese canal.
    |
    | `null` significa "este canal sólo es alcanzable si la app lo registra en
    | código": así el paquete no elige un transporte HTTP por vos ni inventa un
    | contrato de servidor que no conoce. HomeSide registra los dos suyos acá:
    | `sync` habla `/sync/push` y `photo` sube multipart.
    |
    */

    'channels' => [
        // El lote JSON de `/sync/push`, con el contrato del servidor de HomeSide.
        'sync' => SyncPushTransport::class,
        // Las fotos de receta: multipart, una por request, fuera de ese lote.
        'photo' => MultipartUploadTransport::class,
        // Las recetas: las sube `RecipeUploader` desde su pantalla. Sin
        // transporte, el flusher saltea el canal y no se gastan intentos; el
        // punto es que no entren en el corte del lote de `sync`.
        'recipe' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Log de sincronización
    |--------------------------------------------------------------------------
    |
    | Observabilidad barata: una fila por resultado del flusher, con snapshots
    | del push y de la respuesta. El TTL es corto por defecto (el log es
    | diagnóstico, no historia) y `max_bytes` limita cada snapshot para que un
    | payload enorme no se lleve la tabla. Se puede desactivar del todo: apagado
    | no escribe nada y la tabla no hace falta. El host programa la poda con
    | `Outbox::pruneSyncLog()`; el paquete no programa nada.
    |
    */

    'sync_log' => [
        'enabled' => env('OUTBOX_SYNC_LOG_ENABLED', true),
        'ttl_days' => env('OUTBOX_SYNC_LOG_TTL_DAYS', 7),
        'max_bytes' => env('OUTBOX_SYNC_LOG_MAX_BYTES', 10240),
    ],

];
