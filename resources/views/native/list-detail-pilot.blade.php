{{-- UI-007 pilot view: same ListDetail state/methods, rendered with homeside/nativephp-ui
     components. Enabled with config('homeside-ui.pilot.list_detail'). --}}
<native:column class="w-full h-full bg-theme-background">
    @php
        $pilotSearch = (string) ($search ?? '');
        $pilotSearching = (bool) ($searching ?? false);
        $pilotError = (string) ($listError ?? '');
        $pilotName = (string) ($name ?? '');
    @endphp
    <row class="w-full row items-center gap-2 px-4 pt-3">
        <native:hs-icon-button icon="arrow-left" label="{{ __('app.common.back') }}" size="sm" variant="outline" @pressed="back" />
        <column class="flex-1">
            <native:hs-text :text="$pilotName !== '' ? $pilotName : __('app.list_detail.title')" variant="title" :max-lines="1" />
        </column>
        @if ($pendingCount > 0)
            <native:hs-badge :label="(string) $pendingCount" tone="warning" icon="clock" />
        @endif
    </row>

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

                @if (count($results) > 0)
                    <column class="w-full gap-2">
                        @foreach ($results as $product)
                            <native:hs-card
                                key="res-{{ $product['id'] }}"
                                :title="$product['name']"
                                :subtitle="$product['category_name'] ?? ''"
                                :icon="$product['color'] === '#FFFFFF' ? 'shopping-basket' : 'plus'"
                                @pressed="addProduct({{ json_encode($product['id']) }}, {{ json_encode($product['name']) }}, {{ json_encode($product['icon'] ?? null) }})"
                            />
                        @endforeach
                    </column>
                @endif

                {{-- Recientes --}}
                @if (count($recent) > 0 && trim((string) $search) === '')
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.picker.recent') }}</native:text>
                    @foreach (array_chunk($recent, 3) as $row)
                        <row class="w-full gap-2 items-start">
                            @foreach ($row as $product)
                                <column class="flex-1">
                                    <native:hs-recent-product-chip
                                        key="recent-{{ $product['id'] }}"
                                        :product-id="$product['id']"
                                        :title="$product['name']"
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

                @if (count(array_filter($pending, fn (array $item): bool => $item['failed'])) > 0)
                    <native:hs-toast
                        tone="error"
                        :title="trans_choice('app.list_detail.failed_notice', count(array_filter($pending, fn (array $item): bool => $item['failed'])), ['count' => count(array_filter($pending, fn (array $item): bool => $item['failed']))])"
                        :description="__('app.list_detail.failed_hint')"
                        :action-label="__('app.list_detail.retry_failed')"
                        :dismissible="false"
                        @action-requested="retryFailed"
                    />
                @endif

                @if ($showPending && $pendingCount > 0)
                    <native:hs-toast
                        tone="warning"
                        :title="trans_choice('app.list_detail.pending_count', $pendingCount, ['count' => $pendingCount])"
                        :description="__('app.list_detail.pending_hint')"
                        :dismissible="false"
                    />
                @endif

                @if ($offline)
                    <native:hs-badge :label="__('app.offline.offline')" tone="info" icon="cloud" />
                @endif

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
                                @endphp
                                <native:hs-product-tile
                                    key="product-{{ $item['id'] }}"
                                    :item-id="$item['id']"
                                    :title="$item['name']"
                                    :quantity-label="$qtyLabel"
                                    icon="shopping-basket"
                                    :image-source="$imageSource"
                                    :category-color="$item['color']"
                                    :checked="$item['checked']"
                                    :failed="$item['failed']"
                                    @toggle-requested="toggle"
                                    @edit-requested="openItem"
                                />
                            @endforeach
                            @for ($filler = count($row); $filler < 3; $filler++)
                                <native:column class="flex-1"></native:column>
                            @endfor
                        </row>
                    @endforeach
                @endif
            @endif
        </column>
    </scroll-view>

    @include('native.partials.list-detail-sheet')
</native:column>
