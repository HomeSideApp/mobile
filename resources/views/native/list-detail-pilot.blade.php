{{-- ListDetail pilot: final design ("Compra semanal" / "Farmacia y recados"):
     back + scope pills, title/subtitle, quick-add, grid/list switch, pending
     items, recents, categories and bottom notification. --}}
<native:column class="w-full h-full bg-theme-background">
    @php
        $pilotSearch = (string) ($search ?? '');
        $pilotSearching = (bool) ($searching ?? false);
        $pilotError = (string) ($listError ?? '');
        $isHouseholdList = $householdId !== null && $householdId !== '';
    @endphp
    <scroll-view class="w-full flex-1">
        <column class="w-full gap-3 p-4">
            @if ($needsLogin)
                <native:hs-empty-state :title="__('app.list_detail.needs_login')" icon="lock" />
            @elseif ($loading && $pending === [])
                <native:hs-loading-state :label="__('app.list_detail.loading')" />
            @else
                <native:row class="w-full row items-center justify-between gap-2">
                    <native:pressable class="rounded-full border border-theme-outline-variant bg-theme-surface px-3 py-2" @press="back">
                        <native:row class="row items-center gap-1">
                            <native:hs-icon name="arrow-left" size="14" tint="on-surface" />
                            <native:text class="text-xs font-semibold text-theme-on-surface">{{ __('app.lists.mis_listas') }}</native:text>
                        </native:row>
                    </native:pressable>
                    <native:row class="row items-center gap-1 rounded-full border border-theme-outline-variant bg-theme-surface px-3 py-2">
                        <native:hs-icon name="{{ $scopeIcon }}" size="12" tint="on-surface-variant" />
                        <native:text class="text-xs font-semibold text-theme-on-surface">{{ $scopeLabel }}</native:text>
                    </native:row>
                </native:row>

                <native:column class="w-full gap-1">
                    <native:text class="text-2xl font-extrabold text-theme-on-surface">{{ $name }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $subtitleText }}</native:text>
                </native:column>

                @if ($pilotError !== '')
                    <native:hs-status-banner tone="error" :message="$pilotError" />
                @endif

                <native:hs-search-bar
                    :value="$pilotSearch"
                    :placeholder="$isHouseholdList ? __('app.list_detail.add_placeholder') : __('app.list_detail.add_personal_placeholder')"
                    icon="plus"
                    :loading="$pilotSearching"
                    @value-changed="onSearch"
                    @cleared="clearSearch"
                />

                {{-- Resultados de búsqueda: cards tintadas por categoría --}}
                @if (count($results) > 0)
                    @foreach (array_chunk($results, 2) as $row)
                        <row class="w-full gap-2 items-start">
                            @foreach ($row as $product)
                                <native:pressable
                                    key="res-{{ $product['id'] }}"
                                    class="flex-1 gap-2 rounded-lg p-3 bg-[{{ $product['color'] }}]"
                                    @press="addProduct({{ json_encode($product['id']) }}, {{ json_encode($product['name']) }}, {{ json_encode($product['icon'] ?? null) }})"
                                >
                                    <native:row class="w-full row items-center gap-2">
                                        @if ($product['icon_url'] !== null)
                                            <native:image :src="$product['icon_url']" alt="{{ $product['name'] }}" fit="contain" class="w-[24] h-[24]" />
                                        @else
                                            <native:text class="text-base font-bold" :color="$product['color_text']">{{ mb_strtoupper(mb_substr($product['name'], 0, 1)) }}</native:text>
                                        @endif
                                        <native:column class="flex-1 gap-1">
                                            <native:text class="text-[13px] font-semibold" :color="$product['color_text']" :max-lines="2">{{ $product['name'] }}</native:text>
                                            @if ($product['category_name'] !== null)
                                                <native:text class="text-[11px]" :color="$product['color_text']">{{ $product['category_name'] }}</native:text>
                                            @endif
                                        </native:column>
                                    </native:row>
                                </native:pressable>
                            @endforeach
                            @for ($filler = count($row); $filler < 2; $filler++)
                                <column class="flex-1"></column>
                            @endfor
                        </row>
                    @endforeach
                @endif

                @if (! $searching && $searchDone && count($results) === 0 && trim((string) $search) !== '')
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                        <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.picker.empty', ['query' => trim((string) $search)]) }}</native:text>
                        <native:hs-button
                            :label="__('app.picker.create_and_add', ['query' => trim((string) $search)])"
                            icon="plus"
                            @pressed="createAndAdd"
                        />
                    </native:column>
                @endif

                @if ($offline)
                    <native:hs-badge :label="__('app.offline.offline')" tone="info" icon="cloud" />
                @endif

                {{-- Pendientes primero: al añadir un producto la card aparece acá --}}
                @if ($pending === [])
                    <native:hs-empty-state
                        :title="__('app.list_detail.nothing_pending')"
                        :body="__('app.list_detail.nothing_pending_hint')"
                        icon="shopping-basket"
                    />
                @else
                    <native:hs-segmented-tabs
                        :options="[
                            ['id' => 'grid', 'label' => __('app.list_detail.view_grid'), 'icon' => 'layout-grid'],
                            ['id' => 'list', 'label' => __('app.list_detail.view_list'), 'icon' => 'list'],
                        ]"
                        :value="$viewMode"
                        @value-changed="setViewMode"
                    />

                    @if ($viewMode === 'list')
                        @foreach ($pending as $item)
                            @php
                                $qtyValue = $item['quantity'] !== null
                                    ? rtrim(rtrim(number_format((float) $item['quantity'], 2, '.', ''), '0'), '.')
                                    : '';
                                $qtyLabel = trim($qtyValue.' '.($item['unit'] ?? ''));
                                $imageSource = $item['image_url'] ?? $item['icon_url'] ?? '';
                                $tileColor = '';
                                foreach ($categories as $category) {
                                    if (($item['category_id'] ?? null) === $category['id'] && ($category['color'] ?? '') !== '') {
                                        $tileColor = $category['color'];
                                        break;
                                    }
                                }
                            @endphp
                            <native:hs-product-row
                                key="row-{{ $item['id'] }}"
                                :item-id="$item['id']"
                                :title="$item['name']"
                                :quantity-label="$qtyLabel"
                                :icon="$tileIcons[$item['id']] ?? ''"
                                :image-source="$imageSource"
                                :category-color="$tileColor"
                                :checked="$item['checked']"
                                :failed="$item['failed']"
                                @toggle-requested="toggle"
                                @edit-requested="openItem"
                            />
                        @endforeach
                    @else
                        @foreach (array_chunk($pending, 3) as $row)
                            <row class="w-full gap-2 items-start">
                                @foreach ($row as $item)
                                    @php
                                        $qtyValue = $item['quantity'] !== null
                                            ? rtrim(rtrim(number_format((float) $item['quantity'], 2, '.', ''), '0'), '.')
                                            : '';
                                        $qtyLabel = trim($qtyValue.' '.($item['unit'] ?? ''));
                                        $imageSource = $item['image_url'] ?? $item['icon_url'] ?? '';
                                        $tileColor = '';
                                        foreach ($categories as $category) {
                                            if (($item['category_id'] ?? null) === $category['id'] && ($category['color'] ?? '') !== '') {
                                                $tileColor = $category['color'];
                                                break;
                                            }
                                        }
                                    @endphp
                                    <native:hs-product-tile
                                        key="product-{{ $item['id'] }}"
                                        :item-id="$item['id']"
                                        :title="$item['name']"
                                        :quantity-label="$qtyLabel"
                                        :icon="$tileIcons[$item['id']] ?? ''"
                                        :image-source="$imageSource"
                                        :category-color="$tileColor"
                                        :checked="$item['checked']"
                                        :failed="$item['failed']"
                                        @toggle-requested="toggle"
                                        @edit-requested="openItem"
                                    />
                                @endforeach
                                @for ($filler = count($row); $filler < 3; $filler++)
                                    <column class="flex-1"></column>
                                @endfor
                            </row>
                        @endforeach
                    @endif
                @endif

                {{-- Usados recientemente: sólo productos que NO están ya en la lista --}}
                @if (count($recentVisible) > 0 && trim((string) $search) === '')
                    <native:row class="w-full row items-end justify-between gap-2">
                        <native:text class="text-base font-bold text-theme-on-surface">{{ __('app.picker.recent') }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.list_detail.tap_to_add') }}</native:text>
                    </native:row>
                    @foreach (array_chunk($recentVisible, 3) as $row)
                        <row class="w-full gap-2 items-start">
                            @foreach ($row as $product)
                                <column class="flex-1">
                                    <native:hs-recent-product-chip
                                        key="recent-{{ $product['id'] }}"
                                        :product-id="$product['id']"
                                        :title="$product['name']"
                                        :icon="$this->lucideNameForIcon($product['icon'] ?? null)"
                                        :image-source="($product['icon_url'] ?? '') !== '' ? '' : ''"
                                        @add-requested="addProductById"
                                    />
                                </column>
                            @endforeach
                            @for ($filler = count($row); $filler < 3; $filler++)
                                <column class="flex-1"></column>
                            @endfor
                        </row>
                    @endforeach
                @endif

                {{-- Categorías (catálogo para añadir productos) --}}
                @if (count($categories) > 0 && trim((string) $search) === '')
                    <native:row class="w-full row items-end justify-between gap-2">
                        <native:text class="text-base font-bold text-theme-on-surface">{{ __('app.list_detail.categories') }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.list_detail.tap_to_add') }}</native:text>
                    </native:row>
                    <native:column class="w-full gap-1 rounded-lg border border-theme-outline-variant bg-theme-surface p-2">
                        @foreach ($categories as $category)
                            <column class="w-full gap-2">
                                <native:hs-category-header
                                    key="cat-{{ $category['id'] }}"
                                    :category-id="$category['id']"
                                    :title="$category['name']"
                                    :count="count($category['products'] ?? [])"
                                    :expanded="$category['open']"
                                    :tint="$category['color'] ?? ''"
                                    @toggle-requested="toggleCategory"
                                />
                                @if ($category['open'])
                                    <native:column class="w-full rounded-md bg-theme-background p-2">
                                        @if (count($category['products'] ?? []) === 0 && ! ($category['loaded'] ?? false))
                                            <native:hs-loading-state :label="__('app.common.loading')" />
                                        @elseif (count($category['products'] ?? []) === 0)
                                            <native:text class="text-center text-xs text-theme-on-surface-variant">{{ __('app.list_detail.category_empty') }}</native:text>
                                        @else
                                            @foreach (array_chunk($category['products'], 3) as $row)
                                                <row class="w-full gap-2 items-start">
                                                    @foreach ($row as $product)
                                                        <column class="flex-1">
                                                            <native:hs-recent-product-chip
                                                                key="cat-{{ $category['id'] }}-{{ $product['id'] }}"
                                                                :product-id="$product['id']"
                                                                :title="$product['name']"
                                                                :icon="$this->lucideNameForIcon($product['icon'] ?? null)"
                                                                @add-requested="addProductById"
                                                            />
                                                        </column>
                                                    @endforeach
                                                    @for ($filler = count($row); $filler < 3; $filler++)
                                                        <column class="flex-1"></column>
                                                    @endfor
                                                </row>
                                            @endforeach
                                        @endif
                                    </native:column>
                                @endif
                            </column>
                        @endforeach
                    </native:column>
                @endif
            @endif
        </column>
    </scroll-view>

    {{-- Notificación inferior: 3 s y se va sola, o se cierra con la X --}}
    @if ($pilotToast !== null && substr($pilotToast, 0, 7) === 'failed:')
        <column class="w-full px-3 pb-3">
            <native:hs-toast
                tone="error"
                :title="trans_choice('app.list_detail.failed_notice', count(array_filter($pending, fn (array $item): bool => $item['failed'])), ['count' => count(array_filter($pending, fn (array $item): bool => $item['failed']))])"
                :description="__('app.list_detail.failed_hint')"
                :action-label="__('app.list_detail.retry_failed')"
                :dismissible="true"
                @action-requested="retryFailed"
                @dismissed="dismissPilotToast"
            />
        </column>
    @elseif ($pilotToast === 'pending')
        <column class="w-full px-3 pb-3">
            <native:hs-toast
                tone="warning"
                :title="trans_choice('app.list_detail.pending_count', $pendingCount, ['count' => $pendingCount])"
                :description="__('app.list_detail.pending_hint')"
                :dismissible="true"
                @dismissed="dismissPilotToast"
            />
        </column>
    @endif

    @include('native.partials.list-detail-item-modal', [
        'iconNames' => $iconNames,
        'selectedIconName' => $selectedIconName,
        'selectedCategoryColor' => $selectedCategoryColor,
        'quantityDisplay' => $quantityDisplay,
    ])
</native:column>
