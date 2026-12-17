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
        $merged = array_merge(self::get($listId), $prefs);
        $merged['id'] = $listId;
        $merged['updated_at'] = now()->toIso8601String();

        app(LocalStore::class)->put(self::ENTITY, $merged);
    }

    public static function forget(string $listId): void
    {
        app(LocalStore::class)->remove(self::ENTITY, $listId);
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
