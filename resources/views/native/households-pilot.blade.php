<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-3 p-5">

            @if ($needsLogin)
                <native:hs-empty-state
                    icon="lock"
                    :title="__('app.lists.needs_login')"
                    :action-label="__('app.profile.login')"
                    @action-requested="goToLogin"
                />
            @elseif ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @else
                <native:hs-section-header :title="__('app.households.subtitle')" />

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button :label="__('app.households.create')" icon="plus" @pressed="createHousehold" />
                </native:row>

                @forelse ($households as $household)
                    <native:hs-household-card
                        key="household-{{ $household['id'] }}"
                        :household-id="$household['id']"
                        :name="$household['name']"
                        :active="$household['active']"
                        :member-count-label="trans_choice('app.house.members_count', $household['members'], ['count' => $household['members']])"
                        @open-requested="choose"
                        @select-requested="choose"
                    />
                @empty
                    <native:hs-empty-state
                        icon="house"
                        :title="__('app.house.empty_title')"
                        :body="__('app.house.empty_subtitle')"
                    />
                @endforelse
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
