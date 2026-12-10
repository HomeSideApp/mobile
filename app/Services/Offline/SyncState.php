<?php

namespace App\Services\Offline;

use Illuminate\Support\Facades\DB;

/**
 * Cursores y marcas del motor de sincronización.
 */
final class SyncState
{
    public const string CURSOR = 'sync.cursor';

    private const string CATALOG_AT = 'sync.catalog_at';

    public const string LAST_SYNC = 'sync.last_at';

    private const string DRAINED_AT = 'sync.drained_at';

    /**
     * Cuándo corrió el último drenado disparado por la conexión.
     *
     * Vive en la base y no en una propiedad del componente porque cada evento
     * nativo llega en su propio request: una propiedad se reiniciaría y el
     * enfriamiento anti-parpadeo quedaría inerte en el dispositivo.
     *
     * El sistema puede mandar varios "volvió la conexión" seguidos (pasar a
     * background y volver, cambiar de red): sin esto cada uno re-lanzaba un push
     * completo contra la API para no cambiar nada.
     */
    public function drainedAt(): ?int
    {
        $value = $this->get(self::DRAINED_AT);

        return is_string($value) && $value !== '' ? (int) $value : null;
    }

    public function setDrainedAt(int $timestamp): void
    {
        $this->put(self::DRAINED_AT, (string) $timestamp);
    }

    /**
     * Cuándo se bajó el catálogo por última vez.
     */
    public function catalogSyncedAt(): ?string
    {
        $value = $this->get(self::CATALOG_AT);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function setCatalogSyncedAt(string $moment): void
    {
        $this->put(self::CATALOG_AT, $moment);
    }

    public function cursor(): ?string
    {
        $value = $this->get(self::CURSOR);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function setCursor(?string $cursor): void
    {
        if ($cursor === null || $cursor === '') {
            return;
        }

        $this->put(self::CURSOR, $cursor);
    }

    public function markSynced(): void
    {
        $this->put(self::LAST_SYNC, now()->toIso8601String());
    }

    public function lastSyncedAt(): ?string
    {
        $value = $this->get(self::LAST_SYNC);

        return is_string($value) ? $value : null;
    }

    public function reset(): void
    {
        DB::table('sync_state')->delete();
    }

    private function get(string $key): ?string
    {
        $row = DB::table('sync_state')->where('key', $key)->first();

        return $row !== null && is_string($row->value ?? null) ? $row->value : null;
    }

    private function put(string $key, string $value): void
    {
        DB::table('sync_state')->updateOrInsert(['key' => $key], ['value' => $value]);
    }
}
