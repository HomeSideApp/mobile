{{-- UI-007 pilot view: same ListDetail state/methods, rendered with homeside/nativephp-ui
     components. Enabled with config('homeside-ui.pilot.list_detail'). --}}
<native:column class="w-full h-full bg-theme-background">
    @php
        $pilotSearch = (string) ($search ?? '');
        $pilotSearching = (bool) ($searching ?? false);
        $pilotError = (string) ($listError ?? '');
    @endphp
    <scroll-view class="w-full flex-1">
        <column class="w-full gap-3 p-4">
            @if ($needsLogin)
                <native:hs-empty-state :title="__('app.list_detail.needs_login')" icon="lock" />
            @elseif ($loading && $pending === [])
                <native:hs-loading-state :label="__('app.list_detail.loading')" />
            @else
                @if ($pilotError !== '')
                    <native:hs-error-state :title="__('app.list_detail.edit_item')" :message="$pilotError" />
                @endif

                <native:hs-search-bar
                    :value="$pilotSearch"
                    :placeholder="__('app.list_detail.search_placeholder')"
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
                                    icon=""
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

                {{-- Recientes: sólo productos que NO están ya en la lista --}}
                @if (count($recentVisible) > 0 && trim((string) $search) === '')
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.picker.recent') }}</native:text>
                    @foreach (array_chunk($recentVisible, 3) as $row)
                        <row class="w-full gap-2 items-start">
                            @foreach ($row as $product)
                                <column class="flex-1">
                                    <native:hs-recent-product-chip
                                        key="recent-{{ $product['id'] }}"
                                        :product-id="$product['id']"
                                        :title="$product['name']"
                                        icon=""
                                        :image-source="$product['icon_url'] ?? ''"
                                        :category-color="$product['color'] ?? ''"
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
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.list_detail.categories') }}</native:text>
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
                                                        icon=""
                                                        :image-source="$product['icon_url'] ?? ''"
                                                        :category-color="$product['color'] ?? ''"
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
                            @endif
                        </column>
                    @endforeach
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
    ])
</native:column>
