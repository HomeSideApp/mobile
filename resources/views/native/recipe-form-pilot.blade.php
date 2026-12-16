<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

            <native:column class="w-full gap-1">
                <native:text class="text-xs font-semibold uppercase text-theme-primary">
                    {{ __('app.recipes.step_of', ['current' => $step, 'total' => $this->totalSteps()]) }}
                </native:text>
                <native:text class="text-xl font-bold text-theme-on-surface">{{ $this->stepTitle() }}</native:text>
            </native:column>

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

            @if ($step === 1)
                <native:outlined-text-input
                    :label="__('app.recipes.name')"
                    :placeholder="__('app.recipes.name_placeholder')"
                    native:model.debounce.300ms="name"
                />
                <native:outlined-text-input
                    :label="__('app.recipes.description')"
                    native:model.debounce.300ms="description"
                />
                <native:row class="w-full gap-2">
                    <native:column class="flex-1">
                        <native:outlined-text-input
                            :label="__('app.recipes.servings')"
                            keyboard="number"
                            native:model.debounce.300ms="servings"
                        />
                    </native:column>
                    <native:column class="flex-1">
                        <native:hs-select-field
                            :label="__('app.recipes.difficulty_label')"
                            :value="$difficulty"
                            :options="[
                                ['id' => 'easy', 'label' => __('app.recipes.difficulty.easy')],
                                ['id' => 'medium', 'label' => __('app.recipes.difficulty.medium')],
                                ['id' => 'hard', 'label' => __('app.recipes.difficulty.hard')],
                                ['id' => 'expert', 'label' => __('app.recipes.difficulty.expert')],
                            ]"
                            @value-changed="setDifficulty"
                        />
                    </native:column>
                </native:row>
                <native:row class="w-full gap-2">
                    <native:column class="flex-1">
                        <native:outlined-text-input
                            :label="__('app.recipes.prep_minutes')"
                            keyboard="number"
                            native:model.debounce.300ms="prepMinutes"
                        />
                    </native:column>
                    <native:column class="flex-1">
                        <native:outlined-text-input
                            :label="__('app.recipes.cook_minutes')"
                            keyboard="number"
                            native:model.debounce.300ms="cookMinutes"
                        />
                    </native:column>
                </native:row>

                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.cover') }}</native:text>
                    @if ($imageUrl !== null)
                        <native:hs-image-preview :source="$imageUrl" :alt="$name" />
                    @endif
                    <native:hs-button
                        :label="$uploading ? __('app.recipes.uploading') : __('app.recipes.pick_photo')"
                        icon="camera"
                        variant="secondary"
                        :disabled="$uploading"
                        @pressed="pickCover"
                    />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.photo_hint') }}</native:text>
                </native:column>
            @endif

            @if ($step === 2)
                <native:row class="w-full row items-center gap-2">
                    <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.ingredients') }}</native:text>
                    <native:hs-button :label="__('app.recipes.add')" icon="plus" size="sm" variant="secondary" @pressed="addIngredient" />
                </native:row>

                @foreach ($ingredients as $index => $ingredient)
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        <native:row class="w-full row items-center gap-2">
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.ingredient_name')"
                                    :value="$ingredient['name'] ?? ''"
                                    selection="0"
                                    @change="setIngredientName({{ $index }})"
                                />
                            </native:column>
                            <native:hs-icon-button icon="trash-2" label="{{ __('app.recipes.remove') }}" variant="ghost" @pressed="removeIngredient({{ $index }})" />
                        </native:row>
                        <native:row class="w-full row items-center gap-2">
                            <native:column class="w-[96]">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.quantity')"
                                    keyboard="number"
                                    :value="$ingredient['quantity'] ?? ''"
                                    selection="0"
                                    @change="setIngredientQuantity({{ $index }})"
                                />
                            </native:column>
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.unit')"
                                    :value="$ingredient['unit'] ?? ''"
                                    selection="0"
                                    @change="setIngredientUnit({{ $index }})"
                                />
                            </native:column>
                        </native:row>
                    </native:column>
                @endforeach
            @endif

            @if ($step === 3)
                <native:row class="w-full row items-center gap-2">
                    <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.steps') }}</native:text>
                    <native:hs-button :label="__('app.recipes.add')" icon="plus" size="sm" variant="secondary" @pressed="addStep" />
                </native:row>

                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                    <native:row class="w-full row items-center gap-2">
                        <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.cookware') }}</native:text>
                        <native:hs-button :label="__('app.recipes.add_cookware')" icon="plus" size="sm" variant="secondary" @pressed="addCookware" />
                    </native:row>
                    @foreach ($cookware as $toolIndex => $tool)
                        <native:row class="w-full row items-center gap-2">
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.utensil_placeholder')"
                                    :value="$tool['name']"
                                    @change="setCookwareName({{ $toolIndex }})"
                                />
                            </native:column>
                            <native:column class="w-[96]">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.tool_quantity')"
                                    keyboard="number"
                                    :value="$tool['quantity']"
                                    @change="setCookwareQuantity({{ $toolIndex }})"
                                />
                            </native:column>
                            <native:hs-icon-button icon="trash-2" label="{{ __('app.recipes.remove') }}" variant="ghost" @pressed="removeCookware({{ $toolIndex }})" />
                        </native:row>
                    @endforeach
                </native:column>

                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                    <native:row class="w-full row items-center gap-2">
                        <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.sections') }}</native:text>
                        <native:hs-button :label="__('app.recipes.add_section')" icon="plus" size="sm" variant="secondary" @pressed="addSection" />
                    </native:row>
                    @forelse ($sections as $sectionIndex => $section)
                        <native:row class="w-full row items-center gap-2">
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.section_placeholder')"
                                    :value="$section['name']"
                                    @change="setSectionName({{ $sectionIndex }})"
                                />
                            </native:column>
                            <native:hs-icon-button icon="trash-2" label="{{ __('app.recipes.remove') }}" variant="ghost" @pressed="removeSection({{ $sectionIndex }})" />
                        </native:row>
                    @empty
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.no_section') }}</native:text>
                    @endforelse
                </native:column>

                @foreach ($steps as $index => $step)
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        <native:row class="w-full row items-center gap-2">
                            <native:column class="w-[24] h-[24] items-center justify-center rounded-full bg-theme-primary">
                                <native:text class="text-xs font-bold text-theme-on-primary">{{ $index + 1 }}</native:text>
                            </native:column>
                            <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.step') }}</native:text>
                            <native:hs-button
                                :label="isset($pendingStepPhotos[$index]) ? __('app.recipes.photo_saved') : __('app.recipes.pick_photo')"
                                icon="camera"
                                size="sm"
                                variant="secondary"
                                @pressed="pickStepPhoto({{ $index }})"
                            />
                            @if (count($this->sectionOptions()) > 1)
                                <native:select
                                    :value="$this->sectionLabel($step['section'] ?? '')"
                                    :options="$this->sectionOptions()"
                                    @change="setStepSection({{ $index }})"
                                />
                            @endif
                            <native:hs-button
                                :label="($previewSteps[$index] ?? false) ? __('app.recipes.edit_step') : __('app.recipes.preview')"
                                icon="eye"
                                size="sm"
                                variant="secondary"
                                @pressed="toggleStepPreview({{ $index }})"
                            />
                            <native:hs-icon-button icon="trash-2" label="{{ __('app.recipes.remove') }}" variant="ghost" @pressed="removeStep({{ $index }})" />
                        </native:row>
                        @if ($previewSteps[$index] ?? false)
                            <native:hs-recipe-step-card
                                :step-id="(string) $index"
                                :number="$index + 1"
                                :text="collect($this->stepRuns($index))->pluck('text')->implode(' ')"
                            />
                        @else
                            <native:outlined-text-input
                                :placeholder="__('app.recipes.step_placeholder')"
                                :value="$step['description'] ?? ''"
                                selection="0"
                                multiline="true"
                                max-lines="6"
                                @change="setStepDescription({{ $index }})"
                                @selectionChange="trackSelection({{ $index }})"
                            />
                        @endif
                    </native:column>
                @endforeach

                @if ($caretStep !== null)
                    <native:column class="w-full gap-2 rounded-lg bg-theme-surface-variant p-3">
                        <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                            {{ __('app.recipes.insert_into_step', ['step' => $caretStep + 1]) }}
                        </native:text>
                        <native:row class="w-full row items-center gap-2">
                            <native:hs-button :label="__('app.recipes.insert_ingredient')" variant="secondary" size="sm" @pressed="openInsert('ingredient')" />
                            <native:hs-button :label="__('app.recipes.insert_cookware')" variant="secondary" size="sm" @pressed="openInsert('cookware')" />
                            <native:hs-button :label="__('app.recipes.insert_timer')" variant="secondary" size="sm" @pressed="openInsert('timer')" />
                        </native:row>

                        @if ($insertKind === 'timer')
                            <native:column class="w-full gap-2">
                                <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.insert_timer_hint') }}</native:text>
                                <native:row class="w-full row items-center gap-2">
                                    <native:hs-button :label="__('app.recipes.insert_timer_five')" @pressed="insertTimer" />
                                    <native:hs-button :label="__('app.common.cancel')" variant="secondary" @pressed="closeInsert" />
                                </native:row>
                            </native:column>
                        @elseif ($insertKind !== '')
                            <native:outlined-text-input
                                :placeholder="__('app.recipes.insert_search')"
                                :value="$insertSearch"
                                @change="setInsertSearch"
                            />
                            @if (trim($insertSearch) !== '')
                                <native:hs-button
                                    :label="__('app.recipes.insert_create', ['name' => $insertSearch])"
                                    icon="plus"
                                    @pressed="createFromSearch"
                                />
                            @endif
                            @foreach ($insertOptionList as $option)
                                <native:pressable class="w-full rounded-lg bg-theme-surface px-3 py-2" @press="insertOption({{ json_encode($insertKind) }}, {{ json_encode($option['argument']) }})">
                                    <native:text class="text-sm text-theme-on-surface">{{ $option['label'] }}</native:text>
                                </native:pressable>
                            @endforeach
                            <native:hs-button :label="__('app.common.cancel')" variant="secondary" @pressed="closeInsert" />
                        @endif
                    </native:column>
                @endif
            @endif

            @if ($step === 4)
                <native:column class="w-full gap-1">
                    <native:text class="text-lg font-bold text-theme-on-surface">{{ $name !== '' ? $name : __('app.recipes.untitled') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $this->previewMeta() }}</native:text>
                </native:column>

                @if ($imageUrl !== null)
                    <native:hs-image-preview :source="$imageUrl" :alt="$name" />
                @endif

                @if (trim($description) !== '')
                    <native:text class="text-sm text-theme-on-surface-variant">{{ $description }}</native:text>
                @endif

                <native:hs-section-header :title="__('app.recipes.ingredients')" />
                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                    @php($named = array_values(array_filter($ingredients, static fn (array $i): bool => trim((string) ($i['name'] ?? '')) !== '')))
                    @forelse ($named as $ingredient)
                        <native:row class="w-full row items-center gap-2">
                            <native:text class="flex-1 text-sm text-theme-on-surface">{{ $ingredient['name'] }}</native:text>
                            <native:text class="text-sm text-theme-on-surface-variant">{{ trim($ingredient['quantity'].' '.$ingredient['unit']) }}</native:text>
                        </native:row>
                    @empty
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.no_ingredients') }}</native:text>
                    @endforelse
                </native:column>

                @if (count($cookware) > 0)
                    <native:hs-section-header :title="__('app.recipes.cookware')" />
                    <native:column class="w-full gap-1 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        @foreach ($cookware as $tool)
                            @if (trim($tool['name']) !== '')
                                <native:text class="text-sm text-theme-on-surface">{{ $tool['name'] }}</native:text>
                            @endif
                        @endforeach
                    </native:column>
                @endif

                <native:hs-section-header :title="__('app.recipes.steps')" />
                @foreach ($steps as $index => $step)
                    @if (trim($step['description']) !== '')
                        <native:hs-recipe-step-card
                            key="preview-step-{{ $index }}"
                            :step-id="(string) $index"
                            :number="$index + 1"
                            :title="($step['section'] ?? '') !== '' ? $this->sectionLabel($step['section']) : ''"
                            :text="collect($this->stepRuns($index))->pluck('text')->implode(' ')"
                        />
                    @endif
                @endforeach

                <native:hs-button
                    :label="$saving ? __('app.common.saving') : __('app.common.save')"
                    icon="check"
                    :busy="$saving"
                    :disabled="$saving"
                    @pressed="save"
                />
            @endif

            @if ($notice)
                <native:hs-status-banner tone="success" :message="$notice" />
            @endif

            <native:row class="w-full row items-center gap-2">
                @if (! $this->isFirstStep())
                    <native:hs-button :label="__('app.common.back')" icon="arrow-left" variant="secondary" @pressed="previous" />
                @endif
                @if (! $this->isLastStep())
                    <native:hs-button :label="__('app.recipes.next')" icon="arrow-right" @pressed="next" />
                @endif
            </native:row>

            @if ($this->isEditing() && ! $this->isLastStep())
                <native:hs-button
                    :label="$saving ? __('app.common.saving') : __('app.common.save')"
                    variant="secondary"
                    :busy="$saving"
                    :disabled="$saving"
                    @pressed="save"
                />
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
