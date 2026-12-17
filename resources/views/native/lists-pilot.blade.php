{{-- "Mis listas" final design (pilot): household chip + new list, title/count,
     search, scope filters and list cards with open/edit/delete actions. --}}
<native:column class="w-full h-full bg-theme-background">
    <scroll-view class="w-full flex-1">
        <column class="w-full gap-4 p-4">

            @if ($offline || $pendingCount > 0)
                <native:hs-status-banner
                    tone="warning"
                    :message="$pendingCount > 0 ? trans_choice('app.offline.pending', $pendingCount, ['count' => $pendingCount]) : __('app.offline.offline')"
                />
            @endif

            @if ($needsLogin)
                <native:hs-empty-state
                    icon="lock"
                    :title="__('app.lists.needs_login')"
                    :body="__('app.lists.needs_login_hint')"
                    :action-label="__('app.profile.login')"
                    @action-requested="goToLogin"
                />
            @else
                <native:row class="w-full row items-center justify-between gap-2">
                    @if ($activeHouseholdName !== null)
                        <native:pressable class="rounded-md border border-theme-outline-variant bg-theme-surface px-3 py-2" @press="openHouseholds">
                            <native:row class="row items-center gap-2">
                                <native:column class="w-2 h-2 rounded-full bg-theme-primary"></native:column>
                                <native:text class="text-sm font-semibold text-theme-on-surface">{{ $activeHouseholdName }}</native:text>
                                <native:hs-icon name="chevron-down" size="14" tint="on-surface-variant" />
                            </native:row>
                        </native:pressable>
                    @else
                        <native:column></native:column>
                    @endif

                    <native:hs-button :label="__('app.lists.new')" icon="plus" @pressed="createList" />
                </native:row>

                @if ($updateAvailable)
                    <native:hs-card
                        icon="arrow-down-left"
                        :title="$updateVersion !== null ? __('app.updates.available_version', ['version' => $updateVersion]) : __('app.updates.available')"
                        :subtitle="__('app.lists.update_hint')"
                        @pressed="openUpdate"
                    />
                @endif

                <native:column class="w-full gap-1">
                    <native:row class="w-full row items-center justify-between gap-2">
                        <native:text class="text-2xl font-extrabold text-theme-on-surface">{{ __('app.lists.mis_listas') }}</native:text>
                        <native:hs-badge
                            :label="trans_choice('app.lists.count', count($personal) + count($householdLists), ['count' => count($personal) + count($householdLists)])"
                            tone="neutral"
                        />
                    </native:row>
                    <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.lists.subtitle') }}</native:text>
                </native:column>

                <native:hs-search-bar
                    :value="$search"
                    :placeholder="__('app.lists.search')"
                    :compact="true"
                    @submitted="onSearch"
                />

                <native:hs-segmented-tabs
                    :options="[
                        ['id' => 'all', 'label' => __('app.lists.filter_all')],
                        ['id' => 'home', 'label' => __('app.lists.filter_home')],
                        ['id' => 'personal', 'label' => __('app.lists.filter_personal')],
                    ]"
                    :value="$listFilter"
                    @value-changed="setListFilter"
                />

                @if ($loading)
                    <native:hs-loading-state :label="__('app.lists.loading')" />
                @endif

                @if (! $loading)
                    @php($pilotLists = $this->visibleLists())
                    @forelse ($pilotLists as $list)
                        <native:hs-list-card
                            key="list-{{ $list['id'] }}"
                            :list-id="$list['id']"
                            :title="$list['name']"
                            :subtitle="($list['cover'] ?? '') !== '' ? $this->listScopeLabel($list) : $this->listSubtitle($list)"
                            :scope-label="$this->listScopeLabel($list)"
                            :pending-label="($list['cover'] ?? '') !== '' ? $this->listPendingLabel($list) : ''"
                            :cover-source="$list['cover'] ?? ''"
                            :icon="$list['icon'] ?? 'shopping-basket'"
                            :scope-icon="$list['is_household'] ? 'home' : 'lock'"
                            :open-label="__('app.lists.open')"
                            :edit-label="__('app.lists.edit')"
                            :delete-label="__('app.lists.delete')"
                            @open-requested="openPilotList"
                            @edit-requested="openListMenu"
                            @delete-requested="askDeleteList"
                        />
                    @empty
                        <native:hs-empty-state
                            icon="shopping-cart"
                            :title="$search !== '' ? __('app.lists.empty_search') : __('app.lists.empty')"
                            :body="$search !== '' ? __('app.lists.empty_search_hint') : __('app.lists.empty_hint')"
                        />
                    @endforelse
                @endif
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </column>
    </scroll-view>

    {{-- Editar lista (diseño final) --}}
    <native:bottom-sheet :visible="$listMenuOpen && ! $confirmDelete" @dismiss="closeListMenu" detents="large">
        <native:column class="w-full gap-3 p-4">
            <native:row class="w-full row items-center justify-between gap-2">
                <native:text class="text-lg font-bold text-theme-on-surface">{{ __('app.lists.edit_title') }}</native:text>
                <native:row class="row items-center gap-1 rounded-full border border-theme-outline-variant bg-theme-surface px-2 py-1">
                    <native:hs-icon name="{{ $menuHouseholdId !== null ? 'home' : 'lock' }}" size="12" tint="on-surface-variant" />
                    <native:text class="text-[11px] font-semibold text-theme-on-surface">{{ $menuHouseholdId !== null ? __('app.lists.scope_home') : __('app.lists.personal') }}</native:text>
                </native:row>
                <native:hs-icon-button icon="x" label="{{ __('app.common.cancel') }}" size="sm" variant="ghost" @pressed="closeListMenu" />
            </native:row>

            @if ($menuListCover !== '')
                <native:image :src="$menuListCover" alt="{{ $menuListName }}" fit="cover" class="w-full h-[110] rounded-md" />
            @else
                <native:column class="w-full h-[96] items-center justify-center gap-1 rounded-md border border-theme-outline-variant bg-theme-secondary">
                    <native:hs-icon name="image" size="20" tint="primary" />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.lists.cover_optional') }}</native:text>
                </native:column>
            @endif

            <native:row class="w-full row items-center gap-2">
                <native:hs-button
                    :label="__('app.lists.cover_change')"
                    icon="camera"
                    size="sm"
                    variant="secondary"
                    @pressed="pickListCover"
                />
                @if ($menuListCover !== '')
                    <native:hs-button :label="__('app.lists.cover_remove')" size="sm" variant="ghost" @pressed="removeListCover" />
                @endif
            </native:row>

            @if (filled($menuError))
                <native:hs-status-banner tone="error" :message="$menuError" />
            @endif

            <native:hs-field
                :label="__('app.lists.name')"
                :value="$renameDraft"
                @value-changed="setRenameDraft"
            />

            <native:text class="text-sm font-semibold text-theme-on-surface">{{ __('app.lists.icon') }}</native:text>
            <native:hs-icon-picker
                :icons="\App\Support\ListPreferences::ICONS"
                :selected="$menuListIcon"
                :columns="6"
                @selected="setMenuIcon"
            />

            <native:row class="w-full row items-center gap-2">
                <native:hs-button
                    :label="__('app.lists.delete')"
                    icon="trash-2"
                    variant="destructive-outline"
                    @pressed="requestDeleteList"
                />
                <native:hs-button key="edit-cancel" :label="__('app.common.cancel')" variant="outline" @pressed="closeListMenu" />
                <native:hs-button :label="__('app.list_detail.save')" icon="check" @pressed="renameList" />
            </native:row>
        </native:column>
    </native:bottom-sheet>

    {{-- Confirmar eliminación (diseño final) --}}
    <native:bottom-sheet :visible="$confirmDelete" @dismiss="cancelDeleteList" detents="medium">
        <native:column class="w-full items-center gap-3 p-5">
            <native:column class="w-11 h-11 items-center justify-center rounded-full bg-theme-secondary">
                <native:hs-icon name="alert-triangle" size="20" tint="destructive-text" />
            </native:column>
            <native:text class="text-lg font-bold text-theme-on-surface">{{ __('app.lists.delete_title') }}</native:text>
            <native:text class="text-center text-sm text-theme-on-surface-variant">{{ __('app.lists.delete_body', ['name' => $menuListName]) }}</native:text>

            @if (filled($menuError))
                <native:hs-status-banner tone="error" :message="$menuError" />
            @endif

            <native:row class="w-full row items-center justify-center gap-2">
                <native:hs-button key="delete-cancel" :label="__('app.common.cancel')" variant="outline" @pressed="cancelDeleteList" />
                <native:hs-button :label="__('app.lists.delete')" variant="destructive" @pressed="deleteList" />
            </native:row>
        </native:column>
    </native:bottom-sheet>
</native:column>
