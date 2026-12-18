{{-- "Crear nueva lista" final design (pilot): optional cover, name, scope select,
     icon row and Cancelar/Crear. --}}
<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-3 p-4">

            <native:row class="w-full row items-center justify-between gap-2">
                <native:text class="text-lg font-bold text-theme-on-surface">{{ __('app.lists.new_title') }}</native:text>
                <native:hs-icon-button icon="x" label="{{ __('app.common.cancel') }}" size="sm" variant="ghost" @pressed="cancel" />
            </native:row>

            @if ($cover !== '')
                <native:image :src="$cover" alt="{{ $name }}" fit="cover" class="w-full h-[110] rounded-md" />
            @else
                <native:column class="w-full h-[96] items-center justify-center gap-1 rounded-md border border-theme-outline-variant bg-theme-secondary">
                    <native:hs-icon name="image" size="20" tint="primary" />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.lists.cover_optional') }}</native:text>
                </native:column>
            @endif

            <native:row class="w-full row items-center gap-2">
                <native:hs-button
                    :label="__('app.list_detail.upload_photo')"
                    icon="camera"
                    size="sm"
                    variant="secondary"
                    @pressed="pickCover"
                />
                @if ($cover !== '')
                    <native:hs-button :label="__('app.lists.cover_remove')" size="sm" variant="ghost" @pressed="removeCover" />
                @endif
            </native:row>

            <native:hs-field
                key="create-name"
                :label="__('app.lists.name')"
                :value="$name"
                :placeholder="__('app.list_create.name_placeholder')"
                @value-changed="setNameField"
            />

            <native:hs-select-field
                key="create-scope"
                :label="__('app.list_create.scope')"
                :value="$scopeValue"
                :options="array_map(static fn (string $label): array => ['id' => $label, 'label' => $label], $scopeOptions)"
                @value-changed="setScopeOption"
            />

            <native:text class="text-sm font-semibold text-theme-on-surface">{{ __('app.lists.icon') }}</native:text>
            <native:hs-icon-picker
                :icons="$iconOptions"
                :selected="$icon"
                :columns="6"
                @selected="setIcon"
            />

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

            <native:row class="w-full row items-center justify-end gap-2">
                <native:hs-button key="create-cancel" :label="__('app.common.cancel')" variant="outline" @pressed="cancel" />
                <native:hs-button :label="__('app.lists.create')" icon="check" :busy="$busy" :disabled="$busy" @pressed="save" />
            </native:row>

        </native:column>
    </native:scroll-view>
</native:column>
