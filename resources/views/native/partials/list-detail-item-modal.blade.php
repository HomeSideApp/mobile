{{-- Pilot "Editar producto" modal (final design): photo, tabs Compra/Configuración
     with icons, Producto + Cantidad in one row, Notas, Categoría + Icono grid,
     footer Cancelar/Guardar. --}}
<native:bottom-sheet :visible="$openItemId !== null" @dismiss="closeItem" detents="large">
    <native:column class="w-full gap-3 p-4">
        <native:row class="w-full row items-center justify-between gap-2">
            <native:text class="text-lg font-bold text-theme-on-surface">{{ __('app.list_detail.edit_product') }}</native:text>
            <native:hs-icon-button icon="x" label="{{ __('app.common.cancel') }}" size="sm" variant="ghost" @pressed="closeItem" />
        </native:row>

        <native:scroll-view class="w-full h-[400]">
            <native:column class="w-full gap-3 pb-2">
                <native:column class="w-full h-[120] items-center justify-center rounded-lg border border-theme-outline-variant bg-theme-secondary">
                    @if ($draftImageUrl !== null)
                        <native:image :src="$draftImageUrl" alt="{{ $openItemName }}" fit="cover" class="w-full h-[120] rounded-lg" />
                    @else
                        <native:column class="items-center justify-center gap-1">
                            <native:column class="w-10 h-10 items-center justify-center rounded-full border border-theme-outline-variant bg-theme-surface">
                                <native:hs-icon name="image" size="18" tint="primary" />
                            </native:column>
                            <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.list_detail.photo_missing') }}</native:text>
                        </native:column>
                    @endif
                </native:column>

                <native:row class="w-full row items-center justify-end gap-2">
                    <native:hs-button
                        :label="$draftImageUrl !== null ? __('app.list_detail.change_photo') : __('app.list_detail.upload_photo')"
                        icon="camera"
                        size="sm"
                        variant="secondary"
                        :busy="$uploadState === 'uploading'"
                        :disabled="$uploadState === 'uploading'"
                        @pressed="pickPhoto"
                    />
                </native:row>

                <native:hs-segmented-tabs
                    key="item-tabs"
                    :options="[
                        ['id' => 'compra', 'label' => __('app.list_detail.tab_purchase'), 'icon' => 'shopping-basket'],
                        ['id' => 'config', 'label' => __('app.list_detail.tab_config'), 'icon' => 'sliders-horizontal'],
                    ]"
                    :value="$itemTab"
                    @value-changed="setItemTab"
                />

                @if ($itemTab === 'config')
                    <native:row class="w-full row items-end gap-2">
                        @if ($selectedCategoryColor !== '')
                            <native:column class="w-4 h-4 rounded-full border border-theme-outline-variant bg-[{{ $selectedCategoryColor }}]"></native:column>
                        @endif
                        <native:column class="flex-1">
                            <native:hs-select-field
                                key="item-category-select"
                                :label="__('app.list_detail.category')"
                                :value="$draftCategoryName"
                                :options="array_merge([['id' => '', 'label' => __('app.list_detail.no_category')]], array_map(static fn (string $name): array => ['id' => $name, 'label' => $name], $categoryOptions))"
                                @value-changed="setDraftCategory"
                            />
                        </native:column>
                    </native:row>

                    <native:row class="w-full row items-center justify-between gap-2">
                        <native:text class="text-sm font-semibold text-theme-on-surface">{{ __('app.lists.icon') }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ trans_choice('app.list_detail.icons_count', count($serverIcons), ['count' => count($serverIcons)]) }}</native:text>
                    </native:row>

                    <native:hs-field
                        key="item-icon-search"
                        :placeholder="__('app.list_detail.icon_search')"
                        :value="$iconSearch"
                        @value-changed="setIconSearch"
                    />

                    @foreach (array_chunk($serverIcons, 6) as $iconRow)
                        <row class="w-full row items-center gap-2">
                            @foreach ($iconRow as $icon)
                                <native:pressable
                                    key="icon-{{ $icon['name'] }}"
                                    ref="icon-{{ $icon['name'] }}"
                                    @press="selectIcon({{ json_encode($icon['name']) }})"
                                    class="flex-1 h-10 items-center justify-center rounded-md border {{ $draftIcon === $icon['name'] ? 'border-theme-primary bg-theme-primary' : 'border-theme-outline-variant bg-theme-secondary' }}"
                                >
                                    <native:image :src="$icon['url']" alt="{{ $icon['name'] }}" fit="contain" class="w-6 h-6" />
                                </native:pressable>
                            @endforeach
                            @for ($filler = count($iconRow); $filler < 6; $filler++)
                                <column class="flex-1"></column>
                            @endfor
                        </row>
                    @endforeach

                    <native:hs-button
                        :label="__('app.list_detail.remove')"
                        icon="trash-2"
                        variant="destructive-outline"
                        @pressed="deleteItem"
                    />
                @else
                    <native:row class="w-full row items-end gap-2">
                        <native:column class="flex-1">
                            <native:hs-field
                                key="item-product"
                                :label="__('app.list_detail.product')"
                                :value="$openItemName"
                                :disabled="true"
                            />
                        </native:column>
                        <native:column class="w-[112]">
                            <native:hs-field
                                key="item-quantity"
                                :label="__('app.list_detail.quantity')"
                                :value="$quantityDisplay"
                                :placeholder="__('app.list_detail.quantity_placeholder')"
                                keyboard="decimal"
                                @value-changed="setQuantityText"
                            />
                        </native:column>
                    </native:row>

                    <native:hs-field
                        key="item-note"
                        :label="__('app.list_detail.note')"
                        :value="$draftNotes"
                        :placeholder="__('app.list_detail.note_placeholder')"
                        multiline
                        :min-lines="3"
                        @value-changed="setDraftNotes"
                    />
                @endif

                @if ($itemError !== null && $itemError !== '')
                    <native:hs-status-banner tone="error" :message="$itemError" />
                @endif
                @if ($itemNotice !== null && $itemNotice !== '')
                    <native:hs-status-banner tone="success" :message="$itemNotice" />
                @endif
            </native:column>
        </native:scroll-view>

        <native:row class="w-full row items-center justify-end gap-2">
            <native:hs-button key="item-cancel" :label="__('app.common.cancel')" variant="outline" @pressed="closeItem" />
            <native:hs-button key="item-save" :label="__('app.list_detail.save')" icon="check" @pressed="saveItem" />
        </native:row>
    </native:column>
</native:bottom-sheet>
