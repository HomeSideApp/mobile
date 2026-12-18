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
                @if ($imageUrl !== null)
                    <native:hs-image-preview :source="$imageUrl" :alt="$name" />
                @endif

                <native:column class="w-full gap-1">
                    <native:text class="text-2xl font-bold text-theme-on-surface">{{ $name }}</native:text>
                    @if ($description !== null)
                        <native:text class="text-sm text-theme-on-surface-variant">{{ $description }}</native:text>
                    @endif
                    @if ($meta !== '')
                        <native:row class="w-full row items-center gap-2">
                            <native:hs-icon name="clock" size="16" tint="on-surface-variant" />
                            <native:text class="text-xs text-theme-on-surface-variant">{{ $meta }}</native:text>
                        </native:row>
                    @endif
                </native:column>

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button :label="__('app.recipes.cook')" icon="play" @pressed="cook" />
                    <native:hs-button :label="__('app.recipes.edit')" icon="pencil" variant="secondary" @pressed="edit" />
                </native:row>

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button
                        :label="$actionsOpen ? __('app.common.cancel') : __('app.list_detail.actions')"
                        icon="sliders-horizontal"
                        variant="ghost"
                        @pressed="toggleActions"
                    />
                </native:row>

                @if ($actionsOpen)
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        @if ($householdId !== null)
                            <native:hs-button
                                :label="$shared ? __('app.recipes.unshare') : __('app.recipes.share')"
                                icon="send"
                                variant="secondary"
                                :disabled="$busy"
                                @pressed="toggleShare"
                            />
                        @endif

                        @if (count($listOptions) > 0)
                            <native:hs-select-field
                                :label="__('app.recipes.send_to_list')"
                                :value="$listValue"
                                :options="array_map(static fn (string $label): array => ['id' => $label, 'label' => $label], $listOptions)"
                                @value-changed="setListValue"
                            />
                            <native:hs-button
                                :label="__('app.recipes.add_to_list')"
                                icon="plus"
                                variant="secondary"
                                :disabled="$busy"
                                @pressed="addToList"
                            />
                        @endif

                        <native:hs-confirm-dialog
                            :visible="$confirmDelete"
                            :title="__('app.recipes.delete_confirm', ['name' => $name])"
                            :confirm-label="__('app.recipes.delete')"
                            :cancel-label="__('app.common.cancel')"
                            @confirmed="deleteRecipe"
                            @dismissed="cancelDelete"
                        />

                        @if (! $confirmDelete)
                            <native:hs-button
                                :label="__('app.recipes.delete')"
                                icon="trash-2"
                                variant="ghost"
                                @pressed="requestDelete"
                            />
                        @endif
                    </native:column>
                @endif

                @if ($notice)
                    <native:hs-status-banner tone="success" :message="$notice" />
                @endif

                @if (count($ingredients) > 0)
                    <native:hs-section-header :title="__('app.recipes.ingredients')" />
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        @foreach ($ingredients as $ingredient)
                            <native:row class="w-full row items-center gap-2">
                                <native:text class="flex-1 text-sm text-theme-on-surface">{{ $ingredient['name'] }}{{ $ingredient['optional'] ? ' '.__('app.recipes.optional') : '' }}</native:text>
                                @if ($ingredient['amount'] !== null)
                                    <native:text class="text-xs text-theme-on-surface-variant">{{ $ingredient['amount'] }}</native:text>
                                @endif
                            </native:row>
                        @endforeach
                    </native:column>
                @endif

                @if (count($steps) > 0)
                    <native:hs-section-header :title="__('app.recipes.steps')" />
                    @foreach ($steps as $step)
                        <native:hs-recipe-step-card
                            key="step-{{ $step['number'] }}"
                            :step-id="(string) $step['number']"
                            :number="$step['number']"
                            :text="collect($step['runs'])->pluck('text')->implode(' ')"
                            :photo-sources="$step['image_url'] !== null ? [$step['image_url']] : []"
                        />
                    @endforeach
                @endif
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
