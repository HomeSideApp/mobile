{{-- Pilot item modal (design "Editar producto"): photo, tabs Compra/Configuración,
     footer Cancelar/Guardar. Same state and methods as the legacy sheet. --}}
<native:bottom-sheet :visible="$openItemId !== null" @dismiss="closeItem" detents="large">
    <native:column class="w-full gap-3 p-4">
        <native:row class="w-full row items-center justify-between gap-2">
            <native:text class="text-lg font-bold text-theme-on-surface">{{ __('app.list_detail.edit_product') }}</native:text>
            <native:hs-icon-button icon="x" label="{{ __('app.common.cancel') }}" size="sm" variant="ghost" @pressed="closeItem" />
        </native:row>

        <native:scroll-view class="w-full h-[400]">
            <native:column class="w-full gap-3 pb-2">
            <native:column class="w-full h-[140] items-center justify-center rounded-lg border border-theme-outline-variant bg-theme-secondary">
                @if ($draftImageUrl !== null)
                    <native:image :src="$draftImageUrl" alt="{{ $openItemName }}" fit="cover" class="w-full h-[140] rounded-lg" />
                @else
                    <native:column class="items-center justify-center gap-1">
                        <native:column class="w-11 h-11 items-center justify-center rounded-full border border-theme-outline-variant bg-theme-surface">
                            <native:hs-icon name="image" size="20" tint="primary" />
                        </native:column>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.list_detail.photo_missing') }}</native:text>
                    </native:column>
                @endif
            </native:column>

            <native:row class="w-full row items-center gap-2">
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
                :options="[
                    ['id' => 'compra', 'label' => __('app.list_detail.tab_purchase')],
                    ['id' => 'config', 'label' => __('app.list_detail.tab_config')],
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
                            :label="__('app.list_detail.category')"
                            :value="$draftCategoryName"
                            :options="array_merge([['id' => '', 'label' => __('app.list_detail.no_category')]], array_map(static fn (string $name): array => ['id' => $name, 'label' => $name], $categoryOptions))"
                            @value-changed="setDraftCategory"
                        />
                    </native:column>
                </native:row>

                @if ($storeOptions !== [])
                    <native:hs-select-field
                        :label="__('app.list_detail.store')"
                        :value="$draftStoreName"
                        :options="array_merge([['id' => __('app.list_detail.no_store'), 'label' => __('app.list_detail.no_store')]], array_map(static fn (string $name): array => ['id' => $name, 'label' => $name], $storeOptions))"
                        @value-changed="setDraftStore"
                    />
                @endif

                <native:row class="w-full row items-center justify-between gap-2">
                    <native:text class="text-sm font-semibold text-theme-on-surface">{{ __('app.list_detail.change_icon') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ trans_choice('app.list_detail.icons_count', count($iconNames), ['count' => count($iconNames)]) }}</native:text>
                </native:row>

                <native:hs-field
                    :placeholder="__('app.list_detail.icon_search')"
                    :value="$iconSearch"
                    @value-changed="setIconSearch"
                />

                <native:hs-icon-picker
                    :icons="$iconNames"
                    :selected="$draftIcon"
                    :columns="6"
                    @selected="selectIcon"
                />
            @else
                <native:hs-field
                    :label="__('app.list_detail.product')"
                    :value="$openItemName"
                    :disabled="true"
                />

                <native:row class="w-full row items-end gap-2">
                    <native:column class="flex-1">
                        <native:hs-field
                            :label="__('app.list_detail.quantity')"
                            :value="$draftQuantity"
                            keyboard="decimal"
                            @value-changed="setDraftQuantity"
                        />
                    </native:column>
                    <native:column class="flex-1">
                        <native:hs-field
                            :label="__('app.list_detail.unit')"
                            :value="$draftUnit"
                            :placeholder="__('app.list_detail.unit_placeholder')"
                            @value-changed="setDraftUnit"
                        />
                    </native:column>
                </native:row>

                <native:hs-field
                    :label="__('app.list_detail.note')"
                    :value="$draftNotes"
                    :placeholder="__('app.list_detail.note_placeholder')"
                    multiline
                    :min-lines="2"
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

        <native:row class="w-full row items-center gap-2">
            <native:hs-button :label="__('app.common.cancel')" variant="secondary" @pressed="closeItem" />
            <native:hs-button :label="__('app.list_detail.save')" icon="check" @pressed="saveItem" />
        </native:row>

        <native:hs-button
            :label="__('app.list_detail.remove')"
            icon="trash-2"
            variant="destructive"
            @pressed="deleteItem"
        />
    </native:column>
</native:bottom-sheet>
