<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

            @if ($needsLogin)
                <native:hs-empty-state
                    icon="lock"
                    :title="__('app.recipes.needs_login')"
                    :action-label="__('app.lists.sign_in')"
                    @action-requested="goToLogin"
                />
            @elseif ($loading)
                <native:hs-loading-state :label="__('app.common.loading')" />
            @else
                <native:row class="w-full row items-center gap-2">
                    <native:hs-button :label="__('app.recipes.new')" icon="plus" @pressed="create" />
                    <native:hs-button :label="__('app.recipes.import')" variant="secondary" @pressed="import" />
                </native:row>

                <native:hs-button :label="__('app.recipes.generate')" icon="sparkles" variant="secondary" @pressed="generateWithAi" />

                @if (count($personal) > 0)
                    <native:hs-section-header :title="__('app.recipes.mine')" />
                    @foreach ($personal as $recipe)
                        <native:hs-recipe-card
                            key="recipe-{{ $recipe['id'] ?? $loop->index }}"
                            :recipe-id="$recipe['id'] ?? ''"
                            :title="$recipe['name']"
                            :image-source="$recipe['image_url'] ?? ''"
                            :image-alt="$recipe['name']"
                            :meta="array_values(array_filter([
                                ['icon' => 'clock', 'label' => (string) ($recipe['time'] ?? '')],
                                ['icon' => 'users', 'label' => $recipe['servings'] ? __('app.recipes.servings_short', ['count' => $recipe['servings']]) : ''],
                                ['icon' => 'sliders-horizontal', 'label' => $recipe['difficulty'] ? __('app.recipes.difficulty.'.strtolower($recipe['difficulty'])) : ''],
                            ], static fn (array $m): bool => $m['label'] !== ''))"
                            @open-requested="open"
                        />
                    @endforeach
                @endif

                @if (count($household) > 0)
                    <native:hs-section-header :title="__('app.recipes.household', ['name' => $activeHouseholdName ?? ''])" />
                    @foreach ($household as $recipe)
                        <native:hs-recipe-card
                            key="hrecipe-{{ $recipe['id'] }}"
                            :recipe-id="$recipe['id']"
                            :title="$recipe['name']"
                            :image-source="$recipe['image_url'] ?? ''"
                            :image-alt="$recipe['name']"
                            :meta="array_values(array_filter([
                                ['icon' => 'clock', 'label' => (string) ($recipe['time'] ?? '')],
                                ['icon' => 'users', 'label' => $recipe['servings'] ? __('app.recipes.servings_short', ['count' => $recipe['servings']]) : ''],
                            ], static fn (array $m): bool => $m['label'] !== ''))"
                            @open-requested="open"
                        />
                    @endforeach
                @endif

                @if (count($personal) === 0 && count($household) === 0)
                    <native:hs-empty-state
                        icon="book-open"
                        :title="__('app.recipes.empty')"
                        :body="__('app.recipes.empty_hint')"
                    />
                @endif
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
