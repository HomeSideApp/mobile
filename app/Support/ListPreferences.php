<?php

namespace App\Support;

use App\Services\Media\GalleryPicker;
use App\Services\Offline\LocalStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Local presentation preferences for shopping lists (icon + optional cover
 * photo). The API does not expose these fields yet, so they live in the
 * device mirror keyed by list id until the backend adds them.
 */
final class ListPreferences
{
    public const string ENTITY = 'list_prefs';

    /** @var list<string> */
    public const array ICONS = ['shopping-basket', 'home', 'tent-tree', 'lock', 'utensils', 'sparkles'];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $prefs = [];

        foreach (app(LocalStore::class)->all(self::ENTITY) as $row) {
            if (is_array($row) && isset($row['id'])) {
                $prefs[(string) $row['id']] = $row;
            }
        }

        return $prefs;
    }

    /** @return array<string, mixed> */
    public static function get(string $listId): array
    {
        return self::all()[$listId] ?? [];
    }

    /** @param array<string, mixed> $prefs */
    public static function put(string $listId, array $prefs): void
    {
        $current = self::get($listId);
        $merged = array_merge($current, $prefs);
        $merged['id'] = $listId;
        $merged['updated_at'] = now()->toIso8601String();

        $oldCover = is_string($current['cover'] ?? null) ? $current['cover'] : '';
        $newCover = is_string($merged['cover'] ?? null) ? $merged['cover'] : '';

        if ($oldCover !== $newCover) {
            self::pruneCover($oldCover);
        }

        app(LocalStore::class)->put(self::ENTITY, $merged);
    }

    public static function forget(string $listId): void
    {
        $current = self::get($listId);

        if (is_string($current['cover'] ?? null)) {
            self::pruneCover($current['cover']);
        }

        app(LocalStore::class)->remove(self::ENTITY, $listId);
    }

    private static function pruneCover(string $cover): void
    {
        if (! str_starts_with($cover, 'file://')) {
            return;
        }

        // Contención real: se resuelven `..` y symlinks antes de comparar y el
        // archivo tiene que estar dentro de list-covers (nunca un hermano con
        // prefijo parecido ni un directorio padre).
        $dir = realpath(storage_path('app/list-covers'));
        $real = realpath(substr($cover, 7));

        if ($dir === false || $real === false || ! is_file($real)) {
            return;
        }

        if ($real !== $dir && ! str_starts_with($real, $dir.DIRECTORY_SEPARATOR)) {
            return;
        }

        @unlink($real);
    }

    /** @param array<string, mixed> $list */
    public static function icon(string $listId, array $list): string
    {
        $icon = self::get($listId)['icon'] ?? null;

        if (is_string($icon) && in_array($icon, self::ICONS, true)) {
            return $icon;
        }

        return ($list['household_id'] ?? null) !== null ? 'home' : 'shopping-basket';
    }

    public static function cover(string $listId): string
    {
        $cover = self::get($listId)['cover'] ?? null;

        return is_string($cover) ? $cover : '';
    }

    public static function serverCoverPath(string $listId): string
    {
        return storage_path('app/list-covers/server-'.$listId.'.webp');
    }

    public static function writeServerCover(string $listId, string $bytes): string
    {
        $path = self::serverCoverPath($listId);

        try {
            File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, $bytes);
        } catch (\Throwable) {
            return '';
        }

        return 'file://'.$path;
    }

    public static function pickCover(): bool
    {
        return (new GalleryPicker)->pickImage();
    }

    /** @param array<int, mixed> $files */
    public static function storeCover(array $files): ?string
    {
        $first = $files[0] ?? null;
        $path = is_array($first) ? ($first['path'] ?? null) : $first;
        $extension = is_array($first) && is_string($first['extension'] ?? null) ? $first['extension'] : 'jpg';

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        $dir = storage_path('app/list-covers');

        try {
            File::ensureDirectoryExists($dir);
        } catch (\Throwable) {
            return 'file://'.$path;
        }

        $dest = $dir.'/'.Str::uuid()->toString().'.'.$extension;

        return @copy($path, $dest) ? 'file://'.$dest : 'file://'.$path;
    }
}
