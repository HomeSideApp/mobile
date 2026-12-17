<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\AppUpdateChecker;
use App\Services\Homeside\HouseholdsService;
use App\Services\Homeside\ListsService;
use App\Services\Homeside\Session;
use App\Services\Offline\LocalStore;
use App\Services\Offline\SyncEngine;
use App\Services\Settings\LocaleService;
use App\Support\Concerns\HasHouseholdSwitcher;
use App\Support\ListPreferences;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Gallery\MediaSelected;

/**
 * Listas de la compra del usuario: las personales y las del hogar activo.
 *
 * Nota de alcance: la API todavía no devuelve contadores por lista (el web los
 * arma con `withCount`), así que acá se muestra el nombre y el ámbito. Cuando
 * entre `GET /v1/lists` unificado (T-90) esta pantalla suma pendientes.
 */
final class Lists extends NativeComponent
{
    use HasHouseholdSwitcher;

    /** @var array<int, array<string, mixed>> */
    public array $personal = [];

    /** @var array<int, array<string, mixed>> */
    public array $householdLists = [];

    /** @var array<int, array<string, mixed>> */
    public array $households = [];

    public ?string $activeHouseholdId = null;

    public ?string $activeHouseholdName = null;

    public string $search = '';

    /** Filtro de "Mis listas": all | home | personal */
    public string $listFilter = 'all';

    public string $menuListIcon = 'shopping-basket';

    public string $menuListCover = '';

    public string $menuCoverFile = '';

    public bool $menuRemoveCover = false;

    public bool $loading = true;

    public bool $offline = false;

    public int $pendingCount = 0;

    public bool $needsLogin = false;

    public ?string $error = null;

    public bool $updateAvailable = false;

    public ?string $updateVersion = null;

    public ?string $updateUrl = null;

    public function mount(): void
    {
        (new LocaleService)->apply();

        $this->load();
    }

    public function onResume(): void
    {
        $this->load();
    }

    public function refresh(): void
    {
        $this->load();
    }

    public function navTitle(): string
    {
        return __('app.lists.title');
    }

    public function onSearch(?string $value = null): void
    {
        if (is_string($value)) {
            $this->search = $value;
        }

        $this->load();
    }

    public function openList(string $listId): void
    {
        $this->navigate('/lists/'.$listId);
    }

    public function openHouseholdList(string $listId): void
    {
        if ($this->activeHouseholdId === null) {
            return;
        }

        $this->navigate('/households/'.$this->activeHouseholdId.'/lists/'.$listId);
    }

    public function createList(): void
    {
        $this->navigate('/lists/create');
    }

    // ── Ajustes de la lista (menú de la tarjeta) ─────────────────────────

    public ?string $menuListId = null;

    public string $menuListName = '';

    public ?string $menuHouseholdId = null;

    public bool $listMenuOpen = false;

    public string $renameDraft = '';

    public bool $confirmDelete = false;

    public ?string $menuError = null;

    public function openListMenu(string $listId): void
    {
        $this->menuError = null;
        $this->confirmDelete = false;

        $found = null;

        foreach ($this->personal as $list) {
            if ((string) ($list['id'] ?? '') === $listId) {
                $found = ['name' => (string) ($list['name'] ?? ''), 'household' => null];

                break;
            }
        }

        if ($found === null) {
            foreach ($this->householdLists as $list) {
                if ((string) ($list['id'] ?? '') === $listId) {
                    $found = ['name' => (string) ($list['name'] ?? ''), 'household' => $this->activeHouseholdId];

                    break;
                }
            }
        }

        if ($found === null) {
            return;
        }

        $this->menuListId = $listId;
        $this->menuListName = $found['name'];
        $this->menuHouseholdId = $found['household'];
        $this->renameDraft = $found['name'];
        $list = collect($this->householdLists)->firstWhere('id', $listId)
            ?? collect($this->personal)->firstWhere('id', $listId)
            ?? [];
        $this->menuListIcon = is_array($list) && is_string($list['icon'] ?? null)
            ? $list['icon']
            : ListPreferences::icon($listId, ['household_id' => $found['household']]);
        $this->menuListCover = is_array($list) && is_string($list['cover'] ?? null)
            ? $list['cover']
            : ListPreferences::cover($listId);
        $this->menuCoverFile = '';
        $this->menuRemoveCover = false;
        $this->listMenuOpen = true;
    }

    public function closeListMenu(): void
    {
        $this->listMenuOpen = false;
        $this->confirmDelete = false;
        $this->menuError = null;
    }

    public function setListFilter(?string $value = null): void
    {
        $this->listFilter = in_array($value, ['all', 'home', 'personal'], true) ? (string) $value : 'all';
    }

    public function openPilotList(string $listId): void
    {
        foreach ($this->householdLists as $list) {
            if ((string) ($list['id'] ?? '') === $listId) {
                $this->openHouseholdList($listId);

                return;
            }
        }

        $this->openList($listId);
    }

    public function setMenuIcon(string $icon): void
    {
        if (in_array($icon, ListPreferences::ICONS, true)) {
            $this->menuListIcon = $icon;
        }
    }

    public function pickListCover(): void
    {
        if ($this->menuListId === null) {
            return;
        }

        $this->menuError = null;

        if (! ListPreferences::pickCover()) {
            $this->menuError = __('app.list_detail.photo_unavailable');
        }
    }

    public function removeListCover(): void
    {
        $this->menuListCover = '';
        $this->menuCoverFile = '';

        if ($this->menuListId !== null) {
            $this->menuRemoveCover = true;
        }
    }

    /** @param array<int, mixed> $files */
    #[On(MediaSelected::class)]
    public function onMediaSelected(bool $success = false, array $files = []): void
    {
        if (! $success || $files === [] || $this->menuListId === null) {
            return;
        }

        $cover = ListPreferences::storeCover($files);

        if ($cover === null) {
            $this->menuError = __('app.list_detail.photo_failed');

            return;
        }

        $this->menuListCover = $cover;
        $this->menuCoverFile = $cover;
        $this->menuRemoveCover = false;
    }

    public function askDeleteList(string $listId): void
    {
        $this->menuError = null;
        $this->confirmDelete = false;

        $found = null;

        foreach ($this->personal as $list) {
            if ((string) ($list['id'] ?? '') === $listId) {
                $found = ['name' => (string) ($list['name'] ?? ''), 'household' => null];

                break;
            }
        }

        if ($found === null) {
            foreach ($this->householdLists as $list) {
                if ((string) ($list['id'] ?? '') === $listId) {
                    $found = ['name' => (string) ($list['name'] ?? ''), 'household' => $this->activeHouseholdId];

                    break;
                }
            }
        }

        if ($found === null) {
            return;
        }

        $this->menuListId = $listId;
        $this->menuListName = $found['name'];
        $this->menuHouseholdId = $found['household'];
        $this->listMenuOpen = false;
        $this->menuRemoveCover = false;
        $this->menuCoverFile = '';
        $this->confirmDelete = true;
    }

    /** @return array<int, array<string, mixed>> */
    public function visibleLists(): array
    {
        $all = [];

        foreach ($this->householdLists as $list) {
            $all[] = $list + ['is_household' => true];
        }

        foreach ($this->personal as $list) {
            $all[] = $list + ['is_household' => false];
        }

        if ($this->listFilter === 'home') {
            $all = array_values(array_filter($all, static fn (array $l): bool => (bool) $l['is_household']));
        } elseif ($this->listFilter === 'personal') {
            $all = array_values(array_filter($all, static fn (array $l): bool => ! $l['is_household']));
        }

        return array_values($all);
    }

    /** @param array<string, mixed> $list */
    public function listScopeLabel(array $list): string
    {
        if ((bool) ($list['is_household'] ?? false)) {
            $name = (string) ($list['household_name'] ?? '');

            return $name !== '' ? $name : __('app.lists.scope_home');
        }

        return __('app.lists.personal');
    }

    /** @param array<string, mixed> $list */
    public function listPendingLabel(array $list): string
    {
        $count = (int) ($list['pending_count'] ?? 0);

        return $count > 0
            ? trans_choice('app.lists.pending_count', $count, ['count' => $count])
            : '';
    }

    /** @param array<string, mixed> $list */
    public function listSubtitle(array $list): string
    {
        $pending = $this->listPendingLabel($list);

        if (($list['cover'] ?? '') !== '') {
            $parts = [$this->listScopeLabel($list)];

            if (is_string($list['creator_name'] ?? null) && $list['creator_name'] !== '') {
                $parts[] = $list['creator_name'];
            }

            $relative = $this->relativeDate($list['updated_at'] ?? null);
            if ($relative !== '') {
                $parts[] = $relative;
            }

            return implode(' · ', $parts);
        }

        $base = is_string($list['description'] ?? null) && $list['description'] !== ''
            ? $list['description']
            : ((bool) ($list['is_household'] ?? false) ? $this->listScopeLabel($list) : __('app.lists.only_you'));

        return $base.' · '.($pending !== '' ? $pending : __('app.lists.no_pending'));
    }

    private function relativeDate(?string $iso): string
    {
        if (! is_string($iso) || $iso === '') {
            return '';
        }

        try {
            $date = \Illuminate\Support\Carbon::parse($iso);
        } catch (\Throwable) {
            return '';
        }

        if ($date->isToday()) {
            return __('app.lists.today');
        }

        if ($date->isYesterday()) {
            return __('app.lists.yesterday');
        }

        return $date->format('d/m');
    }

    public function setRenameDraft(?string $value = null): void
    {
        $this->renameDraft = (string) $value;
    }

    public function renameList(): void
    {
        if ($this->menuListId === null || trim($this->renameDraft) === '') {
            return;
        }

        $this->menuError = null;
        $name = trim($this->renameDraft);
        $payload = ['name' => $name, 'icon' => $this->menuListIcon];

        if ($this->menuRemoveCover) {
            $payload['remove_cover'] = true;
        }

        $service = new ListsService;

        try {
            $updated = $service->updateList($this->menuListId, $payload, $this->menuHouseholdId);
        } catch (HomesideException $exception) {
            $this->needsLogin = $this->needsLogin || $exception->requiresLogin();
            $this->menuError = $exception->getMessage();

            return;
        }

        if ($this->menuCoverFile !== '') {
            $path = str_starts_with($this->menuCoverFile, 'file://')
                ? substr($this->menuCoverFile, 7)
                : $this->menuCoverFile;

            if (is_file($path)) {
                try {
                    $updated = $service->uploadListCover(
                        $this->menuListId,
                        (string) file_get_contents($path),
                        'cover.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg'),
                        $name,
                        $this->menuHouseholdId,
                    );
                } catch (HomesideException $exception) {
                    $this->menuError = $exception->getMessage();

                    return;
                }
            }
        }

        if ($this->menuRemoveCover) {
            $cached = ListPreferences::serverCoverPath($this->menuListId);
            if (is_file($cached)) {
                @unlink($cached);
            }
        }

        if ($this->menuRemoveCover || $this->menuCoverFile !== '') {
            // La portada local vieja deja de mostrarse: manda el servidor (o
            // queda sin portada). ListPreferences::put poda el archivo local.
            ListPreferences::put($this->menuListId, ['cover' => '']);
        }

        if (is_array($updated)) {
            $existing = app(LocalStore::class)->find(LocalStore::LISTS, $this->menuListId) ?? ['id' => $this->menuListId];
            $merged = $existing;
            $merged['id'] = $this->menuListId;

            foreach (['name', 'description', 'icon', 'cover_image_url', 'updated_at'] as $key) {
                if (array_key_exists($key, $updated)) {
                    $merged[$key] = $updated[$key];
                }
            }

            $merged['name'] = $updated['name'] ?? $name;
            $merged['icon'] = $updated['icon'] ?? $this->menuListIcon;
            $merged['updated_at'] = $updated['updated_at'] ?? now()->toIso8601String();

            if ($this->menuRemoveCover && ! array_key_exists('cover_image_url', $updated)) {
                $merged['cover_image_url'] = null;
            }

            app(LocalStore::class)->put(LocalStore::LISTS, $merged);
        }

        ListPreferences::put($this->menuListId, ['icon' => $this->menuListIcon]);

        $this->menuListName = $name;
        $this->listMenuOpen = false;
        $this->confirmDelete = false;
        $this->load();
    }

    public function requestDeleteList(): void
    {
        $this->menuError = null;
        $this->confirmDelete = true;
    }

    public function cancelDeleteList(): void
    {
        $this->menuError = null;
        $this->confirmDelete = false;
    }

    public function deleteList(): void
    {
        if ($this->menuListId === null) {
            return;
        }

        $this->menuError = null;

        try {
            (new ListsService)->delete($this->menuListId, $this->menuHouseholdId);
        } catch (HomesideException $exception) {
            $this->needsLogin = $this->needsLogin || $exception->requiresLogin();
            $this->menuError = $exception->getMessage();

            return;
        }

        $serverCover = ListPreferences::serverCoverPath($this->menuListId);
        if (is_file($serverCover)) {
            @unlink($serverCover);
        }

        ListPreferences::forget($this->menuListId);
        app(LocalStore::class)->forget(LocalStore::LISTS, $this->menuListId);
        $this->listMenuOpen = false;
        $this->confirmDelete = false;
        $this->load();
    }

    public function goToLogin(): void
    {
        $this->navigate('/login');
    }

    /**
     * La descarga y el instalador viven en Perfil: desde acá sólo se navega.
     */
    public function openUpdate(): void
    {
        $this->navigate('/profile');
    }

    /**
     * Sólo lee el último chequeo: acá no se sale a la red.
     */
    private function loadUpdateBanner(): void
    {
        $checker = new AppUpdateChecker;
        $status = $checker->lastKnownStatus();

        $this->updateAvailable = $checker->hasUpdate($status);
        $this->updateVersion = is_string($status['latest_version'] ?? null) ? $status['latest_version'] : null;
        $this->updateUrl = $this->updateAvailable && is_string($status['apk_url'] ?? null)
            ? $status['apk_url']
            : null;
    }

    public function goToServerSetup(): void
    {
        $this->navigate('/server-setup');
    }

    private function load(): void
    {
        $this->loading = true;
        $this->error = null;

        $this->loadUpdateBanner();

        if (! (new Session)->isAuthenticated()) {
            $this->needsLogin = true;
            $this->loading = false;

            return;
        }

        $this->needsLogin = false;

        // Pintar el espejo primero: entrar a Listas no puede depender de la red.
        // El hogar activo es el de la carga anterior, que es lo que el usuario
        // ya estaba viendo.
        $mirror = app(LocalStore::class)->all(LocalStore::LISTS);

        if ($mirror !== []) {
            $this->syncCovers($mirror);
            $this->assignVisible($mirror);
            $this->loading = false;
        }

        $filters = ['perPage' => 100];

        if (trim($this->search) !== '') {
            $filters['search'] = trim($this->search);
        }

        try {
            // Best effort: si no hay red, el espejo local ya tiene lo último que
            // se vio y la pantalla no se queda sin datos.
            $sync = app(SyncEngine::class);
            $result = $sync->run();

            $this->pendingCount = $result['pending'];
            $this->offline = $result['offline'];

            $store = app(LocalStore::class);
            $households = app(HouseholdsService::class);

            // El selector de hogares es accesorio para esta pantalla. Antes, sin
            // red, `all()` lanzaba y el `catch` general cortaba la carga antes
            // de leer el espejo: la lista existía en el teléfono y la pantalla
            // igual decía "todavía no hay listas".
            try {
                $this->households = $store->all(LocalStore::HOUSEHOLDS);

                if ($this->households === []) {
                    $this->households = $households->all();
                }

                $this->activeHouseholdId = $households->activeId();
                $this->activeHouseholdName = $households->name($this->activeHouseholdId);
            } catch (HomesideException $exception) {
                $this->needsLogin = $this->needsLogin || $exception->requiresLogin();
            }

            $all = $store->all(LocalStore::LISTS);

            if ($all === []) {
                // Primer arranque: todavía no hay espejo.
                $lists = new ListsService;
                $all = [
                    ...$lists->personal($filters),
                    ...($this->activeHouseholdId !== null ? $lists->household($this->activeHouseholdId, $filters) : []),
                ];
            }

            $this->syncCovers($all);
            $this->assignVisible($all);
        } catch (HomesideException $exception) {
            $this->needsLogin = $exception->requiresLogin();
            $this->error = $exception->getMessage();
        } finally {
            $this->loading = false;
        }
    }

    /**
     * Aplica la búsqueda y reparte las listas entre personales y del hogar.
     *
     * @param  array<int, array<string, mixed>>  $all
     */
    /**
     * Descarga (y cachea localmente) la portada del servidor cuando cambió.
     *
     * @param  array<int, array<string, mixed>>  $lists
     */
    private function syncCovers(array $lists): void
    {
        $service = null;

        foreach ($lists as $list) {
            $id = (string) ($list['id'] ?? '');
            $url = $list['cover_image_url'] ?? null;

            if ($id === '' || ! is_string($url) || $url === '') {
                continue;
            }

            $updatedAt = is_string($list['updated_at'] ?? null) ? $list['updated_at'] : '';
            $prefs = ListPreferences::get($id);
            $path = ListPreferences::serverCoverPath($id);

            if (is_file($path) && ($prefs['server_cover_updated_at'] ?? null) === $updatedAt) {
                continue;
            }

            try {
                $service ??= new ListsService;
                $householdId = is_string($list['household_id'] ?? null) ? $list['household_id'] : null;
                $local = ListPreferences::writeServerCover($id, $service->downloadListCover($id, $householdId));

                if ($local !== '') {
                    ListPreferences::put($id, ['server_cover_updated_at' => $updatedAt]);
                }
            } catch (\Throwable) {
                // Sin red: se conserva la portada cacheada (si había).
            }
        }
    }

    private function assignVisible(array $all): void
    {
        $search = mb_strtolower(trim($this->search));

        $visible = array_values(array_filter($all, function (array $list) use ($search): bool {
            if ($search === '') {
                return true;
            }

            return str_contains(mb_strtolower((string) ($list['name'] ?? '')), $search);
        }));

        $this->personal = $this->normalizeLists(array_values(array_filter(
            $visible,
            fn (array $list): bool => ($list['household_id'] ?? null) === null,
        )));

        $this->householdLists = $this->activeHouseholdId !== null
            ? $this->normalizeLists(array_values(array_filter(
                $visible,
                fn (array $list): bool => ($list['household_id'] ?? null) === $this->activeHouseholdId,
            )))
            : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lists
     * @return array<int, array<string, mixed>>
     */
    private function normalizeLists(array $lists): array
    {
        return array_map(function (array $list): array {
            $household = is_array($list['household'] ?? null) ? $list['household'] : null;

            $id = (string) ($list['id'] ?? '');

            $pending = 0;

            foreach (app(LocalStore::class)->itemsOf($id) as $item) {
                if (! ($item['is_checked'] ?? false)) {
                    $pending++;
                }
            }

            $serverIcon = is_string($list['icon'] ?? null) && in_array($list['icon'], ListPreferences::ICONS, true)
                ? $list['icon']
                : null;
            $serverCoverPath = ListPreferences::serverCoverPath($id);
            $hasServerCoverUrl = is_string($list['cover_image_url'] ?? null) && $list['cover_image_url'] !== '';
            $cover = $hasServerCoverUrl && is_file($serverCoverPath)
                ? 'file://'.$serverCoverPath
                : (! $hasServerCoverUrl ? ListPreferences::cover($id) : '');

            return [
                'id' => $id,
                'name' => (string) ($list['name'] ?? 'Lista'),
                'description' => is_string($list['description'] ?? null) && trim($list['description']) !== '' ? trim($list['description']) : null,
                'household_id' => is_string($list['household_id'] ?? null) ? $list['household_id'] : null,
                'household_name' => is_string($household['name'] ?? null) ? $household['name'] : null,
                'creator_name' => is_string($list['creator_name'] ?? null)
                    ? $list['creator_name']
                    : (is_array($list['creator'] ?? null) && is_string($list['creator']['name'] ?? null) ? $list['creator']['name'] : null),
                'updated_at' => is_string($list['updated_at'] ?? null) ? $list['updated_at'] : null,
                'icon' => $serverIcon ?? ListPreferences::icon($id, $list),
                'cover' => $cover,
                'pending_count' => isset($list['pending_items_count']) ? (int) $list['pending_items_count'] : $pending,
                'has_server_cover' => $hasServerCoverUrl,
            ];
        }, $lists);
    }

    public function render(): View
    {
        if (\App\Support\UiPilot::enabled('lists')) {
            return view('native.lists-pilot');
        }

        return view('native.lists');
    }
}
