<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\AuthService;
use App\Services\Homeside\CatalogService;
use App\Services\Homeside\ListsService;
use App\Services\Homeside\Session;
use App\Services\Media\GalleryPicker;
use App\Services\Media\ItemImageCache;
use App\Services\Offline\ApiPath;
use App\Services\Offline\LocalStore;
use App\Services\Offline\SyncEngine;
use App\Services\Offline\SyncState;
use App\Services\Offline\WriteThrough;
use App\Services\Settings\LocaleService;
use App\Support\CardColor;
use App\Support\ProductIcon;
use HomeSide\Network\Events\NetworkStatusChanged;
use HomeSide\Outbox\Outbox;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Gallery\MediaSelected;

/**
 * Detalle de una lista, con el mismo repertorio que la web:
 *
 *   buscador → cards rojas de pendientes → recientes → acordeón por categoría
 *
 * y una hoja de detalle por ítem con foto, cantidad, unidad, nota, local,
 * categoría e ícono.
 *
 * Los datos llegan con las llamadas que ya existen (lista, categorías,
 * recientes, locales) y los productos de cada categoría se piden al abrir el
 * acordeón, para no traer el catálogo entero en el primer render.
 */
final class ListDetail extends NativeComponent
{
    public ?string $listId = null;

    public ?string $householdId = null;

    public string $name = '';

    /** @var array<int, array<string, mixed>> */
    public array $pending = [];

    /** @var array<int, array<string, mixed>> */
    public array $categories = [];

    /** @var array<int, array<string, mixed>> */
    public array $recent = [];

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    public bool $loading = true;

    public bool $needsLogin = false;

    public ?string $error = null;

    public bool $busy = false;

    // ── Buscador ─────────────────────────────────────────────────────────
    public string $search = '';

    /** @var array<int, array<string, mixed>> */
    public array $results = [];

    public bool $searching = false;

    public bool $searchDone = false;

    // ── Acciones de la lista ─────────────────────────────────────────────
    public bool $listActionsOpen = false;

    public string $renameDraft = '';

    public bool $renaming = false;

    public bool $confirmDelete = false;

    /** Error de la hoja de acciones, donde el usuario está mirando. */
    public ?string $listError = null;

    // ── Hoja de detalle ──────────────────────────────────────────────────
    public ?string $openItemId = null;

    /** Nombre del ítem abierto, para el encabezado de la hoja. */
    public string $openItemName = '';

    public string $draftQuantity = '';

    public string $draftUnit = '';

    public string $draftNotes = '';

    public string $draftStoreId = '';

    public string $draftCategoryId = '';

    public string $draftIcon = '';

    public string $iconSearch = '';

    public bool $iconPickerOpen = false;

    /**
     * Los íconos del catálogo son WebP a color: sobre una superficie oscura se
     * pierden. En modo oscuro se tiñen al color del texto; en claro se dejan
     * como están.
     */
    public ?string $iconTint = null;

    /** @var list<string> Nombres para el select de categoría. */
    public array $categoryOptions = [];

    public string $draftCategoryName = '';

    /** @var list<string> Nombres para el select de local. */
    public array $storeOptions = [];

    public string $draftStoreName = '';

    /** @var array<int, array{name: string, url: string}> */
    public array $icons = [];

    public ?string $itemError = null;

    public ?string $itemNotice = null;

    /** Foto que se muestra en la hoja: la guardada o la recién elegida. */
    public ?string $draftImageUrl = null;

    public bool $offline = false;

    /** @var list<string> Ítems cuya última escritura fue rechazada por el servidor. */
    public array $failedItemIds = [];

    public int $pendingCount = 0;

    /** idle | uploading | done | failed */
    public string $uploadState = 'idle';

    /** Foto guardada antes de la subida, para volver atrás si falla. */
    public ?string $previousImageUrl = null;

    public function mount(): void
    {
        (new LocaleService)->apply();

        $this->listId = $this->param('list');
        $this->householdId = $this->param('household');

        $this->load();
    }

    /**
     * Volvió la conexión: traer el delta y empujar lo que quedó encolado.
     *
     * Sin esto la pantalla se quedaba con el espejo viejo hasta que el usuario
     * saliera y volviera a entrar.
     */
    #[On(NetworkStatusChanged::class)]
    public function onNetworkStatusChanged(bool $online = false, string $type = 'none', bool $metered = false): void
    {
        if (! $online) {
            $this->offline = true;

            return;
        }

        $this->offline = false;

        // Enfriamiento anti-parpadeo: si el último drenado por conexión fue hace
        // menos que el enfriamiento, el evento sólo confirma que hay red. El
        // espejo se queda como está: el próximo evento o el resume lo refresca.
        if ($this->drainIsCoolingDown()) {
            return;
        }

        $this->load();
        $this->scheduleQueueDrain();

        // El enfriamiento es del drenado que dispara la conexión, no de los
        // gestos que encolan: por eso se marca en el handler y no dentro de
        // `scheduleQueueDrain()`. La marca vive en `sync_state` porque cada
        // evento nativo llega en su propio request y la propiedad de la clase
        // se reiniciaría en cada uno: el enfriamiento quedaría inerte justo en
        // el dispositivo, que es donde importa.
        app(SyncState::class)->setDrainedAt(now()->getTimestamp());
    }

    /**
     * ¿El drenado por conexión sigue en enfriamiento?
     *
     * La config se lee acá y no en el constructor: así los tests pueden
     * cambiarla y el enfriamiento no queda pegado al primer valor del proceso.
     */
    private function drainIsCoolingDown(): bool
    {
        $lastDrainAt = app(SyncState::class)->drainedAt();

        if ($lastDrainAt === null) {
            return false;
        }

        $cooldown = (int) config('offline.drain_cooldown_seconds', 30);

        if ($cooldown <= 0) {
            return false;
        }

        return now()->getTimestamp() - $lastDrainAt < $cooldown;
    }

    public function onResume(): void
    {
        $this->load();
    }

    public function navTitle(): string
    {
        return $this->name !== '' ? $this->name : __('app.list_detail.title');
    }

    // ── Carga ────────────────────────────────────────────────────────────

    public function load(): void
    {
        // La apariencia puede haber cambiado desde Perfil (o desde el sistema):
        // se recalcula en cada carga.
        $this->refreshIconTint();

        if ($this->listId === null || $this->listId === '') {
            $this->loading = false;
            $this->error = __('app.list_detail.not_found');

            return;
        }

        $this->loading = true;
        $this->error = null;

        $images = new ItemImageCache;
        $store = app(LocalStore::class);

        // Primero se pinta el espejo: la pantalla responde en el acto y el
        // usuario ve lo que ya tenía, en vez de esperar a la red para empezar a
        // ver algo. Sincronizar es lo segundo, y vuelve a pintar con lo que
        // llegue.
        $this->paintList($store->find(LocalStore::LISTS, $this->listId), $store->itemsOf($this->listId), $images);
        $this->loading = false;

        // Best effort: drena el outbox y trae el delta. Sin red sigue de largo
        // con lo que el espejo ya tenga.
        $result = app(SyncEngine::class)->run();
        $this->pendingCount = $result['pending'];
        $this->offline = $result['offline'];
        $this->needsLogin = $this->needsLogin || (bool) ($result['needsLogin'] ?? false);

        $this->failedItemIds = app(Outbox::class)->failedIds(LocalStore::LIST_ITEMS);

        $list = $store->find(LocalStore::LISTS, $this->listId);
        $items = $store->itemsOf($this->listId);

        if ($list === null && $items === []) {
            // Primer arranque, o una lista recién creada: todavía no hay espejo.
            try {
                $list = (new ListsService)->show($this->listId, $this->householdId);
            } catch (HomesideException $exception) {
                $this->needsLogin = $this->needsLogin || $exception->requiresLogin();
                $this->error = $exception->getMessage();

                return;
            }

            $items = is_array($list['items'] ?? null) ? $list['items'] : [];
        }

        $this->paintList($list, $items, $images);
        $this->loadCatalog();
    }

    /**
     * Vuelca al estado de la pantalla lo que hay en el espejo.
     *
     * @param  array<string, mixed>|null  $list
     * @param  array<int, array<string, mixed>>  $items
     */
    private function paintList(?array $list, array $items, ItemImageCache $images): void
    {
        $this->name = is_string($list['name'] ?? null) && $list['name'] !== ''
            ? $list['name']
            : __('app.list_detail.title');

        $this->pending = array_values(array_filter(
            array_map(fn (array $item): array => $this->normalizeItem($item, $images), $items),
            fn (array $item): bool => ! $item['checked'],
        ));
    }

    /**
     * Catálogo de categorías y recientes.
     *
     * Sin red no es imprescindible: la lista se sigue viendo y se puede tildar,
     * así que se conserva lo último cargado en vez de vaciar la pantalla.
     */
    private function loadCatalog(): void
    {
        $catalog = new CatalogService;
        $store = app(LocalStore::class);

        try {
            $categories = $catalog->categories();
            $recent = $catalog->recent(24, $this->householdId);

            // Se guarda lo que acabamos de ver: sin red, esto es lo único que
            // permite seguir agregando productos.
            foreach ($categories as $category) {
                if (is_array($category)) {
                    $store->put(LocalStore::CATEGORIES, $category);
                }
            }

            foreach ($recent as $product) {
                if (is_array($product)) {
                    $store->put(LocalStore::RECENT_PRODUCTS, $product);
                    $store->put(LocalStore::PRODUCTS, $product);
                }
            }

        } catch (HomesideException $exception) {
            $this->needsLogin = $this->needsLogin || $exception->requiresLogin();

            // Sin red: el catálogo conocido alcanza para seguir trabajando.
            $categories = $store->all(LocalStore::CATEGORIES);
            $recent = $store->all(LocalStore::RECENT_PRODUCTS);

            if ($categories === [] && $recent === []) {
                return;
            }
        }

        $this->categories = array_map(fn (array $category): array => [
            'id' => (string) ($category['id'] ?? ''),
            'name' => (string) ($category['name'] ?? ''),
            'color' => CardColor::normalize(is_string($category['color'] ?? null) ? $category['color'] : null),
            'tint' => CardColor::tint(is_string($category['color'] ?? null) ? $category['color'] : null),
            'open' => false,
            'loaded' => false,
            'products' => [],
        ], $categories);

        $this->recent = array_map(fn (array $product): array => $this->normalizeProduct($product), $recent);

        $this->loadStores();
    }

    private function refreshIconTint(): void
    {
        $this->iconTint = isDark() ? (string) theme('on-surface', '#F4F1E8') : null;
    }

    private function loadStores(): void
    {
        // El endpoint de locales valida pertenencia a un hogar y devuelve el
        // catálogo global: sin hogar activo no hay locales que ofrecer.
        $householdId = $this->householdId;

        if ($householdId === null) {
            try {
                $me = (new AuthService)->me();
                $householdId = is_string($me['active_household_id'] ?? null) ? $me['active_household_id'] : null;
            } catch (HomesideException) {
                $householdId = null;
            }
        }

        $this->stores = [];

        if ($householdId === null) {
            return;
        }

        try {
            $this->stores = array_map(fn (array $store): array => [
                'id' => (string) ($store['id'] ?? ''),
                'name' => (string) ($store['name'] ?? ''),
            ], (new ListsService)->stores($householdId));
        } catch (HomesideException) {
            // Sin locales el detalle sigue funcionando.
            $this->stores = [];
        }
    }

    // ── Buscador ─────────────────────────────────────────────────────────

    public function updatedSearch(?string $value = null): void
    {
        $this->onSearch($value);
    }

    public function onSearch(?string $value = null): void
    {
        if (is_string($value)) {
            $this->search = $value;
        }

        $term = trim($this->search);
        $this->results = [];
        $this->searchDone = false;

        if ($term === '') {
            $this->searching = false;

            return;
        }

        $this->searching = true;
        $store = app(LocalStore::class);

        try {
            $products = (new CatalogService)->search($term);

            foreach ($products as $product) {
                if (is_array($product)) {
                    $store->put(LocalStore::PRODUCTS, $product);
                }
            }
        } catch (HomesideException $exception) {
            if (! in_array($exception->reason, [HomesideException::NETWORK, HomesideException::NOT_CONFIGURED], true)) {
                $this->error = $exception->getMessage();
                $this->searching = false;

                return;
            }

            // Sin red se busca en el catálogo guardado: el usuario tiene que
            // poder encontrar y agregar lo que ya conocía.
            $needle = mb_strtolower($term);

            $products = array_values(array_filter(
                $store->all(LocalStore::PRODUCTS),
                fn (array $product): bool => str_contains(
                    mb_strtolower(is_string($product['name'] ?? null) ? $product['name'] : ''),
                    $needle,
                ),
            ));

            $this->offline = true;
        }

        $this->results = array_map(fn (array $product): array => $this->normalizeProduct($product), $products);
        $this->searching = false;
        $this->searchDone = true;
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->results = [];
        $this->searching = false;
        $this->searchDone = false;
    }

    /** @return array<int, array<string, mixed>> */
    private function listItems(): array
    {
        return $this->listId === null ? [] : app(LocalStore::class)->itemsOf($this->listId);
    }

    private function productAlreadyPending(string $productId): bool
    {
        if ($productId === '') {
            return false;
        }

        foreach ($this->listItems() as $item) {
            if ((string) ($item['product_id'] ?? '') === $productId && ! ($item['is_checked'] ?? false)) {
                return true;
            }
        }

        // Lista recién traída del servidor (sin espejo): los pendientes pintados
        // también cuentan para descartar duplicados.
        foreach ($this->pending as $item) {
            if ((string) ($item['product_id'] ?? '') === $productId && ! ($item['checked'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    private function customNameAlreadyPending(string $name): bool
    {
        $needle = mb_strtolower(trim($name));

        if ($needle === '') {
            return false;
        }

        foreach ($this->listItems() as $item) {
            if (! ($item['is_checked'] ?? false)
                && mb_strtolower(trim((string) ($item['custom_name'] ?? ''))) === $needle) {
                return true;
            }
        }

        foreach ($this->pending as $item) {
            $isCustom = ($item['product_id'] ?? null) === null || ($item['product_id'] ?? '') === '';

            if ($isCustom
                && ! ($item['checked'] ?? false)
                && mb_strtolower(trim((string) ($item['custom_name'] ?? $item['name'] ?? ''))) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recientes sin los productos que ya están pendientes en esta lista: un
     * producto no puede estar a la vez en la lista y en "Recientes".
     *
     * @return array<int, array<string, mixed>>
     */
    public function visibleRecent(): array
    {
        $pendingIds = [];

        foreach ($this->listItems() as $item) {
            if (! ($item['is_checked'] ?? false) && ! empty($item['product_id'])) {
                $pendingIds[(string) $item['product_id']] = true;
            }
        }

        // También los pendientes pintados desde la API (lista sin espejo).
        foreach ($this->pending as $item) {
            if (! ($item['checked'] ?? false) && ! empty($item['product_id'])) {
                $pendingIds[(string) $item['product_id']] = true;
            }
        }

        return array_values(array_filter(
            $this->recent,
            static fn (array $product): bool => ! isset($pendingIds[(string) ($product['id'] ?? '')]),
        ));
    }

    /**
     * El servidor devuelve íconos como archivos .webp; el selector del paquete
     * usa el catálogo cerrado de Lucide. Se mapea nombre Lucide => archivo del
     * servidor para no cambiar lo que se guarda.
     *
     * @return array<string, string>
     */
    public function pilotIconMap(): array
    {
        $term = mb_strtolower(trim($this->iconSearch));
        $map = [];

        foreach ($this->icons as $icon) {
            $server = (string) ($icon['name'] ?? '');

            if ($server === '') {
                continue;
            }

            $lucide = $this->lucideForIcon($server);

            if ($lucide === null || isset($map[$lucide])) {
                continue;
            }

            if ($term !== ''
                && ! str_contains($lucide, $term)
                && ! str_contains(strtolower($server), $term)) {
                continue;
            }

            $map[$lucide] = $server;
        }

        return $map;
    }

    private function lucideForIcon(string $server): ?string
    {
        $base = strtolower((string) pathinfo($server, PATHINFO_FILENAME));
        $base = str_replace(['_', ' '], '-', $base);

        $aliases = [
            'bread' => 'croissant',
            'basket' => 'shopping-basket',
            'spray' => 'spray-can',
        ];

        $candidate = $aliases[$base] ?? $base;

        return \HomeSide\NativeUi\Support\Icon\IconCatalog::has($candidate) ? $candidate : null;
    }

    /** @return list<string> */
    public function pilotIconNames(): array
    {
        return array_keys($this->pilotIconMap());
    }

    public function pilotSelectedIcon(): string
    {
        $lucide = $this->lucideForIcon($this->draftIcon);

        return $lucide !== null && isset($this->pilotIconMap()[$lucide]) ? $lucide : '';
    }

    public function selectPilotIcon(string $lucide): void
    {
        $server = $this->pilotIconMap()[$lucide] ?? null;

        if ($server === null) {
            return;
        }

        $this->draftIcon = $server;
        $this->iconPickerOpen = false;
    }

    public function selectedCategoryColor(): string
    {
        $category = collect($this->categories)->firstWhere('name', $this->draftCategoryName);

        return is_array($category) && is_string($category['color'] ?? null) ? $category['color'] : '';
    }

    public function setItemTab(?string $value = null): void
    {
        $this->itemTab = $value === 'config' ? 'config' : 'compra';
        $this->itemError = null;

        if ($this->itemTab === 'config' && $this->icons === []) {
            $this->loadIcons();
        }
    }

    public function setViewMode(?string $value = null): void
    {
        $this->viewMode = $value === 'list' ? 'list' : 'grid';
    }

    /** Nombre Lucide permitido para un icono del servidor ('' si no hay). */
    public function lucideNameForIcon(?string $icon): string
    {
        if (! is_string($icon) || $icon === '') {
            return '';
        }

        return $this->lucideForIcon($icon) ?? '';
    }

    public function scopeLabelText(): string
    {
        return $this->householdId !== null && $this->householdId !== ''
            ? __('app.list_detail.scope_home_label')
            : __('app.list_detail.scope_personal_label');
    }

    public function scopeIconName(): string
    {
        return $this->householdId !== null && $this->householdId !== '' ? 'home' : 'lock';
    }

    public function subtitleText(): string
    {
        return $this->scopeLabelText()
            .' · '.__('app.list_detail.to_buy', ['count' => count($this->pending)])
            .' · '.__('app.list_detail.hold_to_edit');
    }

    public function quantityDisplay(): string
    {
        return trim($this->draftQuantity.' '.$this->draftUnit);
    }

    /** La cantidad del diseño es un solo campo ("6 ud"): se separa número y unidad. */
    public function setQuantityText(?string $value = null): void
    {
        $text = trim((string) $value);

        if (preg_match('/^([0-9]+(?:[.,][0-9]+)?)\s*(.*)$/', $text, $m) === 1) {
            $this->draftQuantity = str_replace(',', '.', $m[1]);
            $this->draftUnit = trim($m[2]);

            return;
        }

        $this->draftQuantity = '';
        $this->draftUnit = $text;
    }

    public function setDraftQuantity(?string $value = null): void
    {
        $this->draftQuantity = (string) $value;
    }

    public function setDraftUnit(?string $value = null): void
    {
        $this->draftUnit = (string) $value;
    }

    public function setDraftNotes(?string $value = null): void
    {
        $this->draftNotes = (string) $value;
    }

    public function setIconSearch(?string $value = null): void
    {
        $this->iconSearch = (string) $value;
    }

    private function pilotToastCandidate(): ?string
    {
        $failed = array_values(array_filter(
            $this->pending,
            static fn (array $item): bool => (bool) ($item['failed'] ?? false),
        ));

        if ($failed !== []) {
            return 'failed:'.implode(',', array_map(static fn (array $item): string => (string) $item['id'], $failed));
        }

        if ($this->showPending && $this->pendingCount > 0) {
            return 'pending';
        }

        return null;
    }

    private function syncPilotToast(): void
    {
        $candidate = $this->pilotToastCandidate();

        if ($candidate === null) {
            $this->pilotToast = null;
            $this->pilotToastUntil = 0;
            $this->pilotToastDismissed = '';

            return;
        }

        if ($this->pilotToast === $candidate || $this->pilotToastDismissed === $candidate) {
            return;
        }

        $this->pilotToast = $candidate;
        $this->pilotToastUntil = now()->getTimestamp() + 3;
    }

    public function dismissPilotToast(): void
    {
        if ($this->pilotToast !== null) {
            $this->pilotToastDismissed = $this->pilotToast;
        }

        $this->pilotToast = null;
        $this->pilotToastUntil = 0;
    }

    /**
     * Oculta la notificación inferior a los 3 segundos si nadie la cerró.
     */
    #[Poll(1000)]
    public function tickPilotToast(): void
    {
        if (! \App\Support\UiPilot::enabled('list_detail')) {
            return;
        }

        $now = now()->getTimestamp();

        if ($this->pilotToast !== null && $this->pilotToastUntil > 0 && $now >= $this->pilotToastUntil) {
            $this->pilotToastDismissed = $this->pilotToast;
            $this->pilotToast = null;
            $this->pilotToastUntil = 0;

            return;
        }

        $candidate = $this->pilotToastCandidate();

        if ($candidate === null) {
            $this->pilotToast = null;
            $this->pilotToastDismissed = '';

            return;
        }

        if ($this->pilotToast === null && $this->pilotToastDismissed !== $candidate) {
            $this->pilotToast = $candidate;
            $this->pilotToastUntil = $now + 3;
        }
    }

    /**
     * Pilot helper: resolves a product from the recents/catalog lists and
     * delegates to addProduct() (UI-007).
     */
    public function addProductById(string $productId): void
    {
        foreach ($this->recent as $product) {
            if (($product['id'] ?? null) === $productId) {
                $this->addProduct($productId, (string) ($product['name'] ?? ''), isset($product['icon']) ? (string) $product['icon'] : null);

                return;
            }
        }

        foreach ($this->categories as $category) {
            foreach (($category['products'] ?? []) as $product) {
                if (($product['id'] ?? null) === $productId) {
                    $this->addProduct($productId, (string) ($product['name'] ?? ''), isset($product['icon']) ? (string) $product['icon'] : null);

                    return;
                }
            }
        }
    }

    public function addProduct(string $productId, string $name = '', ?string $icon = null): void
    {
        if ($this->listId === null || $this->busy) {
            return;
        }

        // Ya está pendiente en esta lista: se descarta en silencio (ni ítem
        // nuevo, ni mensaje). El servidor ya deduplica sus propios pedidos;
        // el cliente evita encolar la operación repetida.
        if ($productId !== '' && $this->productAlreadyPending($productId)) {
            return;
        }

        $this->busy = true;

        $lists = new ListsService;
        $product = $name !== '' ? ['name' => $name, 'icon' => $icon] : $this->knownProduct($productId);

        // Id propio: el ítem existe en el teléfono con su id final antes de
        // sincronizar, así el espejo no tiene que remapear nada después.
        $clientId = (string) Str::uuid();

        $payload = [
            'id' => $clientId,
            'product_id' => $productId,
            'quantity' => 1,
        ];

        // La fila entra al espejo y se pinta ANTES de hablar con el servidor: el
        // gesto no espera a la red. Si el POST sale bien, WriteThrough escribe la
        // fila del servidor encima; si no hay red, queda como pendiente, que es
        // exactamente el estado que ya sabía manejar.
        app(LocalStore::class)->put(LocalStore::LIST_ITEMS, [
            'id' => $clientId,
            'list_id' => $this->listId,
            'product_id' => $productId,
            'custom_name' => $product['name'] ?? null,
            'icon' => $product['icon'] ?? null,
            'quantity' => 1,
            'is_checked' => false,
            'updated_at' => now()->toIso8601String(),
        ]);

        $this->busy = false;
        $this->clearSearch();
        $this->refreshFromMirror();

        // Encolado: el POST lo manda el sync, no el gesto. El id ya es el final
        // (uuid propio), así que el push no tiene que remapear nada.
        app(Outbox::class)->enqueue(
            'post',
            ApiPath::forPush($this->itemsPath()),
            $payload,
            entity: LocalStore::LIST_ITEMS,
            entityId: $clientId,
        );

        $this->pendingCount = app(Outbox::class)->pending();
        $this->refreshFromMirror();
        $this->scheduleQueueDrain();
    }

    /**
     * Repinta desde el espejo, sin volver a sincronizar.
     *
     * Después de agregar un ítem la fila ya está en el espejo (aplicada por el
     * servidor o escrita como optimista): bajar un delta acá sólo le suma
     * latencia al gesto más frecuente de la pantalla.
     */
    /**
     * Empuja la cola **fuera** del gesto.
     *
     * La pantalla ya está pintada, así que esto no retrasa nada visible, y al
     * terminar se recalculan los avisos: antes el `push` sólo corría al volver a
     * entrar, y el cartel de "pendiente de sincronizar" se quedaba en pantalla
     * hasta salir y volver.
     */
    private function scheduleQueueDrain(): void
    {
        $this->async(static fn (): array => app(SyncEngine::class)->push())
            ->finished(function ($result): void {
                $this->pendingCount = app(Outbox::class)->pending();
                $this->offline = false;
            })
            ->failed(function (): void {
                $this->pendingCount = app(Outbox::class)->pending();
                $this->offline = true;
            });
    }

    private function refreshFromMirror(): void
    {
        $store = app(LocalStore::class);

        $this->paintList(
            $store->find(LocalStore::LISTS, $this->listId),
            $store->itemsOf($this->listId),
            new ItemImageCache,
        );
    }

    public function createAndAdd(): void
    {
        if ($this->listId === null || trim($this->search) === '' || $this->busy) {
            return;
        }

        // Un producto libre con el mismo nombre ya pendiente: se descarta.
        if ($this->customNameAlreadyPending($this->search)) {
            $this->clearSearch();

            return;
        }

        $this->busy = true;

        $lists = new ListsService;
        $product = ['name' => trim($this->search)];
        $item = ['quantity' => 1];

        // Id de la fila optimista: el vínculo con la operación encolada, para
        // poder decir en la tarjeta si el servidor la rechazó.
        $pendingId = 'pending-'.Str::uuid()->toString();

        try {
            // `quick-create` no acepta id de cliente (crea el producto y el ítem
            // juntos), así que sin red no hay fila optimista: el ítem aparece
            // cuando la operación se aplica y el delta lo trae.
            $created = null;

            $applied = app(WriteThrough::class)->run(
                'post',
                $this->itemsPath().'/quick-create',
                ['product' => $product, 'item' => $item],
                function () use ($lists, $product, $item, &$created) {
                    $created = $lists->quickCreateItem($this->listId, $product, $item, $this->householdId);

                    return $created;
                },
                LocalStore::LIST_ITEMS,
                $pendingId,
            );

            // El servidor puede haber reutilizado un producto que ya existía:
            // guardamos el que devolvió para que la próxima búsqueda lo tenga.
            if (is_array($created) && is_array($created['product'] ?? null)) {
                app(LocalStore::class)->put(LocalStore::PRODUCTS, $created['product']);
            }
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();
            $this->busy = false;

            return;
        }

        if (! $applied) {
            // Sin red: se muestra el ítem ya, marcado como pendiente. El id del
            // producto nace en el servidor, así que es una fila local que se
            // retira sola cuando el servidor devuelve la definitiva.
            app(LocalStore::class)->put(LocalStore::LIST_ITEMS, [
                'id' => $pendingId,
                'list_id' => $this->listId,
                'product_id' => null,
                'custom_name' => $product['name'],
                'quantity' => 1,
                'is_checked' => false,
                'pending_sync' => true,
                'updated_at' => now()->toIso8601String(),
            ]);

            $this->pendingCount = app(Outbox::class)->pending();
            $this->offline = true;
        }

        $this->busy = false;
        $this->clearSearch();
        $this->refreshFromMirror();
    }

    // ── Pendientes ───────────────────────────────────────────────────────

    public function toggle(string $itemId): void
    {
        if ($this->listId === null || $this->busy) {
            return;
        }

        $item = collect($this->pending)->firstWhere('id', $itemId);

        if ($item === null) {
            return;
        }

        $this->busy = true;
        $checked = ! $item['checked'];

        // La versión que se editó viaja en el cuerpo: si el ítem cambió en el
        // servidor mientras estábamos offline, la API responde `stale_write` en
        // vez de pisar el cambio del otro.
        $payload = ['is_checked' => $checked];

        if (is_string($item['updated_at'] ?? null) && $item['updated_at'] !== '') {
            $payload['updated_at'] = $item['updated_at'];
        }

        // El tildado se refleja en el espejo y se pinta ANTES de la red: es el
        // gesto más repetido de la pantalla y no puede esperar un round-trip.
        // El `updated_at` se deja como estaba a propósito: es la versión del
        // servidor sobre la que se basa esta edición, y el push la manda para
        // detectar escrituras viejas.
        $store = app(LocalStore::class);
        $cached = $store->find(LocalStore::LIST_ITEMS, $itemId);

        if ($cached !== null) {
            $store->put(LocalStore::LIST_ITEMS, [...$cached, 'is_checked' => $checked]);
        }

        $this->busy = false;
        $this->refreshFromMirror();

        // El PUT no corre en el gesto: se encola y lo manda el sync. La fila ya
        // está en el espejo, así que la pantalla no cambia cuando el servidor
        // conteste; el push reconcilia con la respuesta por el mismo camino que
        // cualquier escritura hecha sin conexión (incluido `stale_write`).
        app(Outbox::class)->enqueue(
            'put',
            ApiPath::forPush($this->itemPath($itemId)),
            $payload,
            entity: LocalStore::LIST_ITEMS,
            entityId: $itemId,
        );

        $this->pendingCount = app(Outbox::class)->pending();
        $this->refreshFromMirror();
        $this->scheduleQueueDrain();
    }

    // ── Acordeón de categorías ───────────────────────────────────────────

    /**
     * Ruta de la API para un ítem, según el ámbito de la lista.
     */
    private function itemsPath(): string
    {
        $base = $this->householdId !== null && $this->householdId !== ''
            ? '/households/'.$this->householdId.'/lists'
            : '/lists';

        return $base.'/'.$this->listId.'/items';
    }

    private function itemPath(string $itemId): string
    {
        return $this->itemsPath().'/'.$itemId;
    }

    /**
     * Producto ya visible en la pantalla, para poder pintar la fila optimista.
     *
     * @return array<string, mixed>
     */
    private function knownProduct(string $productId): array
    {
        $pool = [...$this->recent, ...$this->results];

        foreach ($this->categories as $category) {
            $pool = [...$pool, ...(is_array($category['products'] ?? null) ? $category['products'] : [])];
        }

        foreach ($pool as $product) {
            if (is_array($product) && ($product['id'] ?? null) === $productId) {
                return $product;
            }
        }

        return [];
    }

    /**
     * Reintenta las escrituras que el servidor rechazó.
     *
     * Un rechazo no es falta de red: no se reintenta solo, pero el usuario sí
     * puede pedirlo después de arreglar lo que corresponda.
     */
    public function retryFailed(): void
    {
        $ids = array_values(array_filter(
            array_map(fn (array $item): string => (string) ($item['id'] ?? ''), $this->pending),
            fn (string $id): bool => $id !== '' && in_array($id, $this->failedItemIds, true),
        ));

        if ($ids === []) {
            return;
        }

        $this->busy = true;

        app(Outbox::class)->retry(LocalStore::LIST_ITEMS, $ids);
        app(SyncEngine::class)->run();

        $this->busy = false;
        $this->load();
    }

    public function toggleCategory(string $categoryId): void
    {
        foreach ($this->categories as $index => $category) {
            if ($category['id'] !== $categoryId) {
                continue;
            }

            $open = ! $category['open'];
            $this->categories[$index]['open'] = $open;

            if ($open && ! $category['loaded']) {
                $this->loadCategoryProducts($categoryId);
            }

            return;
        }
    }

    private function loadCategoryProducts(string $categoryId): void
    {
        $store = app(LocalStore::class);

        $cached = array_values(array_filter(
            $store->all(LocalStore::PRODUCTS),
            fn (array $product): bool => ($product['category']['id'] ?? null) === $categoryId
                || ($product['category_id'] ?? null) === $categoryId,
        ));

        // Sin red conocida y con productos guardados se responde al instante: el
        // timeout del cliente son 15 s de spinner para mostrar lo que ya está en
        // el teléfono. Si no hay nada guardado, se intenta igual por si la
        // conexión volvió antes de que el motor la detecte.
        if ($this->offline && $cached !== []) {
            $products = $cached;
        } else {
            try {
                $products = (new CatalogService)->search('', $categoryId, 60);

                foreach ($products as $product) {
                    if (is_array($product)) {
                        $store->put(LocalStore::PRODUCTS, $product);
                    }
                }
            } catch (HomesideException $exception) {
                // Sin red se cae al catálogo guardado: el usuario no tiene por qué
                // quedarse sin productos.
                $products = $cached;

                if ($products === []) {
                    // Sin catálogo guardado no hay nada que mostrar, pero el
                    // spinner no puede quedarse girando: se marca como cargada
                    // (vacía) y se avisa.
                    $this->error = __('app.list_detail.category_offline_empty');

                    foreach ($this->categories as $index => $category) {
                        if ($category['id'] === $categoryId) {
                            $this->categories[$index]['loaded'] = true;

                            break;
                        }
                    }

                    return;
                }
            }
        }

        foreach ($this->categories as $index => $category) {
            if ($category['id'] !== $categoryId) {
                continue;
            }

            $this->categories[$index]['products'] = array_map(
                fn (array $product): array => $this->normalizeProduct($product),
                $products,
            );
            $this->categories[$index]['loaded'] = true;

            return;
        }
    }

    // ── Hoja de detalle ──────────────────────────────────────────────────

    public function openItem(string $itemId): void
    {
        $item = collect($this->pending)->firstWhere('id', $itemId);

        if ($item === null) {
            return;
        }

        $this->openItemId = $itemId;
        $this->openItemName = (string) ($item['name'] ?? '');
        $this->itemError = null;
        $this->itemNotice = null;
        $this->draftImageUrl = is_string($item['image_url'] ?? null) ? $item['image_url'] : null;
        $this->uploadState = 'idle';
        $this->iconPickerOpen = false;
        $this->iconSearch = '';
        $this->itemTab = 'compra';

        $this->draftQuantity = $item['quantity'] !== null ? (string) $item['quantity'] : '';
        $this->draftUnit = (string) ($item['unit'] ?? '');
        $this->draftNotes = (string) ($item['notes'] ?? '');
        $this->draftStoreId = (string) ($item['store_id'] ?? '');
        $this->draftCategoryId = (string) ($item['category_id'] ?? '');
        $this->draftIcon = (string) ($item['icon'] ?? '');
        $this->refreshDraftOptions();
    }

    /**
     * Los selects nativos sólo aceptan strings, así que las opciones son los
     * nombres y acá se vuelven a su id.
     */
    private function refreshDraftOptions(): void
    {
        $this->categoryOptions = array_values(array_map(
            static fn (array $category): string => (string) $category['name'],
            $this->categories,
        ));

        $current = collect($this->categories)->firstWhere('id', $this->draftCategoryId);
        $this->draftCategoryName = is_array($current) ? (string) $current['name'] : '';

        $this->storeOptions = array_values(array_map(
            static fn (array $store): string => (string) $store['name'],
            $this->stores,
        ));

        $store = collect($this->stores)->firstWhere('id', $this->draftStoreId);
        $this->draftStoreName = is_array($store) ? (string) $store['name'] : '';
    }

    public function setDraftCategory(?string $name = null): void
    {
        $name = $name ?? $this->draftCategoryName;

        foreach ($this->categories as $category) {
            if ($category['name'] === $name) {
                $this->draftCategoryId = (string) $category['id'];
                $this->draftCategoryName = (string) $category['name'];

                return;
            }
        }

        $this->draftCategoryId = '';
        $this->draftCategoryName = '';
    }

    public function setDraftStore(?string $name = null): void
    {
        $name = $name ?? $this->draftStoreName;

        if ($name === '' || $name === __('app.list_detail.no_store')) {
            $this->draftStoreId = '';
            $this->draftStoreName = '';

            return;
        }

        foreach ($this->stores as $store) {
            if ($store['name'] === $name) {
                $this->draftStoreId = (string) $store['id'];
                $this->draftStoreName = (string) $store['name'];

                return;
            }
        }
    }

    public function closeItem(): void
    {
        $this->openItemId = null;
        $this->openItemName = '';
        $this->itemTab = 'compra';
        $this->iconPickerOpen = false;
        $this->itemError = null;
        $this->itemNotice = null;
        $this->draftImageUrl = null;
        $this->previousImageUrl = null;
        $this->uploadState = 'idle';
    }

    public function saveItem(): void
    {
        if ($this->listId === null || $this->openItemId === null) {
            return;
        }

        $payload = [
            'unit' => trim($this->draftUnit) !== '' ? trim($this->draftUnit) : null,
            'notes' => trim($this->draftNotes) !== '' ? trim($this->draftNotes) : null,
            'store_id' => $this->draftStoreId !== '' ? $this->draftStoreId : null,
            'category_id' => $this->draftCategoryId !== '' ? $this->draftCategoryId : null,
            'icon' => $this->draftIcon !== '' ? $this->draftIcon : null,
        ];

        if (is_numeric($this->draftQuantity) && (float) $this->draftQuantity > 0) {
            $payload['quantity'] = (float) $this->draftQuantity;
        }

        try {
            (new ListsService)->updateItem($this->listId, $this->openItemId, $payload, $this->householdId);
        } catch (HomesideException $exception) {
            $this->itemError = $exception->getMessage();

            return;
        }

        $this->closeItem();
        $this->load();
    }

    public function deleteItem(): void
    {
        if ($this->listId === null || $this->openItemId === null) {
            return;
        }

        try {
            (new ListsService)->deleteItem($this->listId, $this->openItemId, $this->householdId);
        } catch (HomesideException $exception) {
            $this->itemError = $exception->getMessage();

            return;
        }

        (new ItemImageCache)->forget($this->listId, $this->openItemId);

        $this->closeItem();
        $this->load();
    }

    // ── Íconos ───────────────────────────────────────────────────────────

    public function toggleIconPicker(): void
    {
        $this->iconPickerOpen = ! $this->iconPickerOpen;

        if ($this->iconPickerOpen && $this->icons === []) {
            $this->loadIcons();
        }
    }

    private function loadIcons(): void
    {
        try {
            $payload = (new Session)->client()->get('/icons');
        } catch (HomesideException $exception) {
            $this->itemError = $exception->getMessage();

            return;
        }

        $icons = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $this->icons = array_values(array_map(
            fn (array $icon): array => [
                'name' => (string) ($icon['name'] ?? ''),
                'url' => ProductIcon::url(is_string($icon['name'] ?? null) ? $icon['name'] : null) ?? '',
            ],
            array_filter($icons, 'is_array'),
        ));
    }

    /**
     * Vuelve a la foto que tiene el servidor cuando la subida falla.
     *
     * El servidor es la verdad: puede que haya guardado la foto igual (un 500
     * de la respuesta no prueba lo contrario) o que la foto sea otra. Así que se
     * descarta el cache local, se vuelve a pedir la lista y se muestra lo que
     * haya. Si esa petición también falla, queda la última foto que veíamos.
     */
    private function rollbackImage(): void
    {
        $this->uploadState = 'failed';

        if ($this->listId === null || $this->openItemId === null) {
            $this->draftImageUrl = $this->previousImageUrl;

            return;
        }

        (new ItemImageCache)->forget($this->listId, $this->openItemId);

        $this->load();

        $fresh = collect($this->pending)->firstWhere('id', $this->openItemId);

        $this->draftImageUrl = is_array($fresh) && is_string($fresh['image_url'] ?? null)
            ? $fresh['image_url']
            : $this->previousImageUrl;
    }

    public function selectIcon(string $name): void
    {
        $this->draftIcon = $name;
        $this->iconPickerOpen = false;
        $this->iconSearch = '';
    }

    /**
     * @return array<int, array{name: string, url: string}>
     */
    public function filteredIcons(): array
    {
        $term = mb_strtolower(trim($this->iconSearch));

        if ($term === '') {
            return array_slice($this->icons, 0, 120);
        }

        return array_slice(array_values(array_filter(
            $this->icons,
            static fn (array $icon): bool => str_contains(mb_strtolower($icon['name']), $term),
        )), 0, 120);
    }

    // ── Foto del ítem ────────────────────────────────────────────────────

    public function pickPhoto(): void
    {
        if ($this->openItemId === null) {
            return;
        }

        $this->itemError = null;
        $this->itemNotice = null;

        // `GalleryPicker` consulta el bridge sin depender del bool de
        // `PendingMediaPicker::start()`, que siempre da false con este plugin.
        if (! (new GalleryPicker)->pickImage()) {
            $this->itemError = __('app.list_detail.photo_unavailable');
        }
    }

    /**
     * El listener de un evento nativo recibe los campos del payload por
     * nombre, no el objeto del evento: pedir `MediaSelected $event` hace que el
     * contenedor intente construirlo y falle con "unresolvable dependency".
     */
    #[On(MediaSelected::class)]
    public function onMediaSelected(bool $success = false, array $files = []): void
    {
        if (! $success || $files === [] || $this->listId === null || $this->openItemId === null) {
            return;
        }

        // El plugin manda cada archivo como objeto:
        //   { path, mimeType, extension, type, takenAt?, latitude?, longitude? }
        // Se acepta también un string suelto por si el contrato cambia.
        $first = $files[0] ?? null;
        $path = is_array($first) ? ($first['path'] ?? null) : $first;
        $extension = is_array($first) && is_string($first['extension'] ?? null)
            ? $first['extension']
            : 'jpg';

        if (! is_string($path) || $path === '') {
            $this->itemError = __('app.list_detail.photo_failed');
            $this->itemNotice = null;
            $this->uploadState = 'failed';

            return;
        }

        // Se previsualiza lo elegido antes de subirlo: el archivo ya está en el
        // dispositivo y el usuario necesita ver que la selección funcionó.
        $this->previousImageUrl = $this->draftImageUrl;
        $this->draftImageUrl = 'file://'.$path;
        $this->uploadState = 'uploading';

        // Fotos de móvil: 3-10 MB es normal y la API acepta hasta
        // `homeside.image_upload_max_kb`. Rechazar antes de leer y enviar
        // ahorra subir decenas de megas para nada.
        $limitKb = (int) config('homeside.image_upload_max_kb', 12288);
        $size = @filesize($path);

        if ($limitKb > 0 && is_int($size) && $size > $limitKb * 1024) {
            $this->draftImageUrl = $this->previousImageUrl;
            $this->uploadState = 'failed';
            $this->itemNotice = null;
            $this->itemError = __('app.list_detail.photo_too_large', [
                'mb' => round($limitKb / 1024),
            ]);

            return;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents) || $contents === '') {
            $this->itemError = __('app.list_detail.photo_failed');
            $this->rollbackImage();

            return;
        }

        $this->itemNotice = __('app.list_detail.uploading');

        try {
            (new ListsService)->uploadItemImage(
                $this->listId,
                $this->openItemId,
                $contents,
                'photo.'.$extension,
                $this->householdId,
            );
        } catch (HomesideException $exception) {
            $this->itemError = $exception->getMessage();
            $this->itemNotice = null;
            $this->rollbackImage();

            return;
        }

        (new ItemImageCache)->forget($this->listId, $this->openItemId);

        $this->itemNotice = __('app.list_detail.photo_uploaded');
        $this->uploadState = 'done';
        $this->previousImageUrl = null;

        $this->load();

        // Tras recargar, la foto que vale es la que devuelve el servidor. Si la
        // recarga no trae el ítem (red, error), se conserva el archivo local:
        // mejor mostrar la foto elegida que un hueco.
        $fresh = collect($this->pending)->firstWhere('id', $this->openItemId);

        if (is_array($fresh) && is_string($fresh['image_url'] ?? null)) {
            $this->draftImageUrl = $fresh['image_url'];
        }

        // El plugin de cámara deja los archivos elegidos en storage privado y no
        // los borra nunca: sólo se descartan cuando el servidor ya tiene la foto.
        if ($this->draftImageUrl !== 'file://'.$path && is_file($path)) {
            @unlink($path);
        }
    }

    // ── Acciones de la lista ─────────────────────────────────────────────

    public function toggleListActions(): void
    {
        $this->listActionsOpen = ! $this->listActionsOpen;
        $this->confirmDelete = false;

        if ($this->listActionsOpen) {
            $this->renameDraft = $this->name;
        }
    }

    public function startRenaming(): void
    {
        $this->renaming = true;
        $this->renameDraft = $this->name;
    }

    public function cancelRenaming(): void
    {
        $this->renaming = false;
    }

    /**
     * Handlers de vista: el valor llega como argumento del evento. La forma
     * `renameDraft = $event` no existe en el runtime y rompe en el dispositivo.
     */
    public function setRenameDraft(?string $value = null): void
    {
        $this->renameDraft = (string) $value;
    }

    public function rename(): void
    {
        if ($this->listId === null || trim($this->renameDraft) === '') {
            return;
        }

        try {
            (new ListsService)->rename($this->listId, $this->renameDraft, $this->householdId);
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->name = trim($this->renameDraft);
        $this->renaming = false;
        $this->listActionsOpen = false;
    }

    public function requestDelete(): void
    {
        $this->listError = null;
        $this->confirmDelete = true;
    }

    public function cancelDelete(): void
    {
        $this->listError = null;
        $this->confirmDelete = false;
    }

    public function deleteList(): void
    {
        if ($this->listId === null || $this->busy) {
            return;
        }

        $this->busy = true;
        $this->listError = null;

        $base = $this->householdId !== null && $this->householdId !== ''
            ? '/households/'.$this->householdId.'/lists'
            : '/lists';

        try {
            $applied = app(WriteThrough::class)->run(
                'delete',
                $base.'/'.$this->listId,
                [],
                fn () => (new ListsService)->delete((string) $this->listId, $this->householdId),
                LocalStore::LISTS,
                $this->listId,
            );
        } catch (HomesideException $exception) {
            // El aviso va en la hoja de acciones: el `error` de la pantalla vive
            // al final del scroll y desde acá no se veía, así que confirmar el
            // borrado parecía no hacer nada.
            $this->busy = false;
            $this->listError = $exception->getMessage();

            return;
        }

        if (! $applied) {
            // Sin red: se va del espejo ya y la baja queda encolada.
            app(LocalStore::class)->forget(LocalStore::LISTS, (string) $this->listId);
            $this->pendingCount = app(Outbox::class)->pending();
        }

        $this->busy = false;
        $this->back();
    }

    public function goToLogin(): void
    {
        $this->navigate('/login');
    }

    // ── Normalización ────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function normalizeItem(array $item, ItemImageCache $images): array
    {
        $product = is_array($item['product'] ?? null) ? $item['product'] : null;
        $category = is_array($item['category'] ?? null)
            ? $item['category']
            : (is_array($product['category'] ?? null) ? $product['category'] : null);

        $icon = is_string($item['icon'] ?? null) && $item['icon'] !== ''
            ? $item['icon']
            : (is_string($product['icon'] ?? null) ? $product['icon'] : null);

        $name = is_string($item['custom_name'] ?? null) && $item['custom_name'] !== ''
            ? $item['custom_name']
            : (is_string($product['name'] ?? null) ? $product['name'] : __('app.list_detail.title'));

        $checked = (bool) ($item['is_checked'] ?? false);
        $cardColor = (string) ($checked
            ? theme('success', CardColor::CHECKED)
            : theme('destructive', CardColor::PENDING));

        $id = (string) ($item['id'] ?? '');
        $hasImage = is_string($item['image_url'] ?? null) && $item['image_url'] !== '';

        return [
            'id' => $id,
            'name' => $name,
            'product_id' => is_string($item['product_id'] ?? null) && $item['product_id'] !== ''
                ? $item['product_id']
                : (is_array($product) && is_string($product['id'] ?? null) ? $product['id'] : null),
            'custom_name' => is_string($item['custom_name'] ?? null) && $item['custom_name'] !== ''
                ? $item['custom_name']
                : null,
            'icon_url' => ProductIcon::url($icon),
            'image_url' => $hasImage
                ? $images->url(
                    (string) $this->listId,
                    $id,
                    $this->householdId,
                    is_string($item['updated_at'] ?? null) ? $item['updated_at'] : null,
                )
                : null,
            'quantity' => is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : null,
            'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : null,
            'notes' => is_string($item['notes'] ?? null) ? $item['notes'] : null,
            'store_id' => is_string($item['store_id'] ?? null) ? $item['store_id'] : null,
            'category_id' => is_string($item['category_id'] ?? null)
                ? $item['category_id']
                : (is_string($category['id'] ?? null) ? $category['id'] : null),
            'icon' => $icon,
            'checked' => $checked,
            // Una escritura rechazada no se reintenta sola: la tarjeta lo dice
            // y la pantalla ofrece el reintento.
            'failed' => in_array($id, $this->failedItemIds, true),
            // La versión del servidor viaja en el cuerpo del PUT: sin ella la
            // API no puede responder `stale_write` cuando el ítem cambió en otro
            // dispositivo mientras estábamos sin red.
            'updated_at' => is_string($item['updated_at'] ?? null) ? $item['updated_at'] : null,
            'color' => $cardColor,
            'color_text' => CardColor::foreground($cardColor),
        ];
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function normalizeProduct(array $product): array
    {
        $category = is_array($product['category'] ?? null) ? $product['category'] : null;
        $color = CardColor::normalize(is_string($category['color'] ?? null) ? $category['color'] : null);

        return [
            'id' => (string) ($product['id'] ?? ''),
            'name' => (string) ($product['name'] ?? ''),
            'icon' => is_string($product['icon'] ?? null) ? $product['icon'] : null,
            'icon_url' => ProductIcon::url(is_string($product['icon'] ?? null) ? $product['icon'] : null),
            'category_name' => is_string($category['name'] ?? null) ? $category['name'] : null,
            'color' => $color,
            'color_text' => CardColor::foreground($color),
        ];
    }

    /**
     * Histéresis del aviso de pendientes: aparece sólo si la cola lleva un rato
     * con algo —lo normal es que se vacíe en menos de un segundo— y, una vez
     * visible, se queda un mínimo para no desaparecer en el mismo frame.
     */
    /** Pilot: pestaña activa del modal de producto ('compra' | 'config'). */
    public string $itemTab = 'compra';

    /** Pilot: vista de pendientes ('grid' | 'list'). */
    public string $viewMode = 'grid';

    /** Pilot: notificación inferior activa y su vencimiento (3 s). */
    public ?string $pilotToast = null;

    public int $pilotToastUntil = 0;

    public string $pilotToastDismissed = '';

    public bool $showPending = false;

    public int $pendingSince = 0;

    public int $pendingVisibleUntil = 0;

    /** Segundos que la cola tiene que llevar pendiente antes de avisar. */
    private const int PENDING_SHOW_AFTER = 5;

    /** Segundos mínimos en pantalla una vez que apareció. */
    private const int PENDING_MIN_VISIBLE = 3;

    public function render(): View
    {
        // El contador se lee del outbox en cada pintada: si la tarea asíncrona
        // que empuja la cola no llega a correr, el número no queda viejo.
        $count = app(Outbox::class)->pending();
        $this->pendingCount = $count;
        $now = now()->getTimestamp();

        if ($count > 0) {
            $this->pendingSince = $this->pendingSince === 0 ? $now : $this->pendingSince;
            $this->showPending = $now - $this->pendingSince >= self::PENDING_SHOW_AFTER;

            if ($this->showPending) {
                $this->pendingVisibleUntil = $now + self::PENDING_MIN_VISIBLE;
            }
        } else {
            $this->pendingSince = 0;
            $this->showPending = $now < $this->pendingVisibleUntil;
        }

        if (\App\Support\UiPilot::enabled('list_detail')) {
            $this->syncPilotToast();

            $tileIcons = [];

            foreach ($this->pending as $item) {
                $tileIcons[(string) $item['id']] = $this->lucideNameForIcon(is_string($item['icon'] ?? null) ? $item['icon'] : null);
            }

            return view('native.list-detail-pilot', [
                'recentVisible' => $this->visibleRecent(),
                'iconNames' => $this->pilotIconNames(),
                'selectedIconName' => $this->pilotSelectedIcon(),
                'selectedCategoryColor' => $this->selectedCategoryColor(),
                'tileIcons' => $tileIcons,
                'scopeLabel' => $this->scopeLabelText(),
                'scopeIcon' => $this->scopeIconName(),
                'subtitleText' => $this->subtitleText(),
                'quantityDisplay' => $this->quantityDisplay(),
            ]);
        }

        return view('native.list-detail');
    }
}
