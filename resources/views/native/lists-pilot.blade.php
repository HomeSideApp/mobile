<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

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
                @if ($updateAvailable)
                    <native:hs-card
                        icon="arrow-down-left"
                        :title="$updateVersion !== null ? __('app.updates.available_version', ['version' => $updateVersion]) : __('app.updates.available')"
                        :subtitle="__('app.lists.update_hint')"
                        @pressed="openUpdate"
                    />
                @endif

                <native:hs-search-bar
                    :value="$search"
                    :placeholder="__('app.lists.search')"
                    @submitted="onSearch"
                />

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button :label="__('app.lists.new')" icon="plus" @pressed="createList" />
                </native:row>

                @if ($loading)
                    <native:hs-loading-state :label="__('app.lists.loading')" />
                @endif

                @if (! $loading && count($personal) > 0)
                    <native:hs-section-header :title="__('app.lists.mine')" />
                    @foreach ($personal as $list)
                        <native:hs-shopping-list-card
                            key="personal-{{ $list['id'] }}"
                            :list-id="$list['id']"
                            :title="$list['name']"
                            :scope-label="__('app.lists.personal')"
                            :show-progress="false"
                            @open-requested="openList"
                            @menu-requested="openListMenu"
                        />
                    @endforeach
                @endif

                @if (! $loading && $activeHouseholdName !== null)
                    <native:hs-section-header :title="$activeHouseholdName" />
                    @forelse ($householdLists as $list)
                        <native:hs-shopping-list-card
                            key="household-{{ $list['id'] }}"
                            :list-id="$list['id']"
                            :title="$list['name']"
                            :scope-label="__('app.lists.shared')"
                            :show-progress="false"
                            @open-requested="openHouseholdList"
                            @menu-requested="openListMenu"
                        />
                    @empty
                        <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.lists.household_empty') }}</native:text>
                    @endforelse
                @endif

                @if (! $loading && count($personal) === 0 && count($householdLists) === 0)
                    <native:hs-empty-state
                        icon="shopping-cart"
                        :title="$search !== '' ? __('app.lists.empty_search') : __('app.lists.empty')"
                        :body="$search !== '' ? __('app.lists.empty_search_hint') : __('app.lists.empty_hint')"
                    />
                @endif
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </native:column>
    </native:scroll-view>

    <native:bottom-sheet :visible="$listMenuOpen" @dismiss="closeListMenu" detents="medium">
        <native:column class="w-full gap-3 p-5">
            <native:hs-sheet-header
                :title="__('app.list_detail.actions')"
                :subtitle="$menuListName"
                @dismissed="closeListMenu"
            />
            <native:hs-field
                :label="__('app.list_detail.rename')"
                :value="$renameDraft"
                @value-changed="setRenameDraft"
            />
            @if (filled($menuError))
                <native:hs-status-banner tone="error" :message="$menuError" />
            @endif
            <native:row class="w-full row items-center gap-2">
                <native:hs-button :label="__('app.list_detail.save')" icon="check" @pressed="renameList" />
                <native:hs-button :label="__('app.common.cancel')" variant="secondary" @pressed="closeListMenu" />
            </native:row>

            <native:hs-confirm-dialog
                :visible="$confirmDelete"
                :title="__('app.list_detail.delete_confirm', ['name' => $menuListName])"
                :confirm-label="__('app.list_detail.delete_list')"
                :cancel-label="__('app.common.cancel')"
                @confirmed="deleteList"
                @dismissed="cancelDeleteList"
            />
            @if (! $confirmDelete)
                <native:hs-button :label="__('app.list_detail.delete_list')" icon="trash-2" variant="destructive" @pressed="requestDeleteList" />
            @endif
        </native:column>
    </native:bottom-sheet>
</native:column>
