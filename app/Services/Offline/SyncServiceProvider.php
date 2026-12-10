<?php

namespace App\Services\Offline;

use App\Services\Offline\Listeners\ApplyEntryToMirror;
use App\Services\Offline\Listeners\ForgetUploadedPhoto;
use HomeSide\Outbox\Events\EntryApplied;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;

/**
 * Una sola instancia de cada pieza por request: el motor, el outbox y el espejo
 * comparten estado y no tiene sentido construir dos.
 *
 * La cola en sí (`HomeSide\Outbox\Outbox`, el flusher, su configuración y sus
 * migraciones) la registra el paquete, que Laravel descubre solo. Acá queda
 * sólo lo que es de la app: el espejo local y los listeners que traducen un
 * resultado aplicado a estado de la UI.
 */
final class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LocalStore::class);
        $this->app->singleton(SyncState::class);
        $this->app->singleton(SyncEngine::class);
        $this->app->singleton(WriteThrough::class);
    }

    public function boot(): void
    {
        $events = $this->app->make(Dispatcher::class);

        // La fila todavía existe cuando corre el listener: es lo que permite
        // aplicar la respuesta al espejo y soltar la foto ya subida.
        $events->listen(EntryApplied::class, ApplyEntryToMirror::class);
        $events->listen(EntryApplied::class, ForgetUploadedPhoto::class);
    }
}
