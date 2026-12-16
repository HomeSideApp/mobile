<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-5">

            @if ($needsLogin)
                <native:hs-empty-state
                    icon="lock"
                    :title="__('app.lists.needs_login')"
                    :action-label="__('app.profile.login')"
                    @action-requested="goToLogin"
                />
            @elseif ($moduleDisabled)
                <native:hs-empty-state
                    icon="credit-card"
                    :title="__('app.expenses.module_off_title')"
                    :body="__('app.expenses.module_off_hint')"
                />
            @elseif ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @else
                @if ($householdScope || $scope === 'personal')
                    <native:hs-segmented-tabs
                        :options="[__('app.expenses.scope_home'), __('app.expenses.scope_personal')]"
                        :value="$scope === 'home' ? __('app.expenses.scope_home') : __('app.expenses.scope_personal')"
                        @value-changed="onScopeTab"
                    />
                @endif

                <native:hs-balance-card
                    :title="__('app.expenses.this_month')"
                    :amount-label="$expenses"
                    :subtitle="__('app.expenses.spent').' · '.__('app.expenses.income').': '.$income.' · '.__('app.expenses.balance').': '.$balance"
                    tone="zero"
                />

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button :label="__('app.expenses.new')" icon="plus" @pressed="newExpense" />
                    <native:hs-button :label="__('app.expenses.scan')" icon="camera" variant="secondary" @pressed="scanTicket" />
                </native:row>

                <native:hs-segmented-tabs
                    :options="[__('app.expenses.range_month'), __('app.expenses.range_last'), __('app.expenses.range_year'), __('app.expenses.range_all')]"
                    :value="match($range) { 'last' => __('app.expenses.range_last'), 'year' => __('app.expenses.range_year'), 'all' => __('app.expenses.range_all'), default => __('app.expenses.range_month') }"
                    @value-changed="onRangeTab"
                />

                @if ($movements !== [])
                    <native:hs-section-header :title="__('app.expenses.recent')" />
                    @foreach ($movements as $movement)
                        <native:hs-expense-row
                            key="movement-{{ $movement['id'] }}"
                            :expense-id="$movement['id']"
                            :title="$movement['title']"
                            :amount-label="($movement['income'] ? '+' : '−').$movement['amount']"
                            :date-label="$movement['date']"
                            :tone="$movement['income'] ? 'income' : 'expense'"
                            @open-requested="openExpense"
                        />
                    @endforeach
                @endif

                @if ($places !== [])
                    <native:hs-section-header :title="__('app.expenses.by_place')" />
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                        @foreach ($places as $place)
                            <native:row class="w-full row items-center gap-2">
                                <native:text class="flex-1 text-sm text-theme-on-surface">{{ $place['place'] }}</native:text>
                                <native:text class="text-sm text-theme-on-surface-variant">{{ $place['total'] }}</native:text>
                            </native:row>
                        @endforeach
                    </native:column>
                @endif
            @endif

            @if ($error && ! $needsLogin && ! $moduleDisabled)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
