<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

            {{-- ── Progreso del asistente ────────────────────────────── --}}
            <native:column class="w-full gap-1">
                <native:text class="text-xs font-semibold uppercase text-theme-primary">
                    {{ __('app.recipes.step_of', ['current' => $step, 'total' => $this->totalSteps()]) }}
                </native:text>
                <native:text class="text-xl font-bold text-theme-on-surface">
                    {{ $this->stepTitle() }}
                </native:text>
            </native:column>

            @if ($error)
                <native:column class="w-full rounded-lg bg-theme-destructive/10 p-4">
                    <native:text class="text-sm text-theme-destructive">{{ $error }}</native:text>
                </native:column>
            @endif

            @if ($step === 1)
                {{-- ── Básicos ───────────────────────────────────────── --}}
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

                <native:select
                    :label="__('app.recipes.difficulty_label')"
                    :value="$difficulty"
                    :options="['easy', 'medium', 'hard', 'expert']"
                    @change="difficulty = $event"
                />
            @endif

            @if ($step === 2)
                {{-- ── Ingredientes ──────────────────────────────────── --}}
                <native:row class="w-full items-center gap-2">
                    <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.recipes.ingredients') }}
                    </native:text>
                    <native:pressable class="rounded-lg bg-theme-surface px-3 py-1" @press="addIngredient">
                        <native:text class="text-xs font-semibold text-theme-primary">{{ __('app.recipes.add') }}</native:text>
                    </native:pressable>
                </native:row>

                @foreach ($ingredients as $index => $ingredient)
                    <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                        <native:row class="w-full items-center gap-2">
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.ingredient_name')"
                                    :value="$ingredient['name'] ?? ''"
                                    selection="0"
                                    @change="ingredients.{{ $index }}.name = $event"
                                />
                            </native:column>
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-2 py-2" @press="removeIngredient({{ $index }})">
                                <native:icon ios="minus.circle" android="remove_circle" :size="18" class="text-theme-destructive" />
                            </native:pressable>
                        </native:row>
                        <native:row class="w-full items-center gap-2">
                            <native:column class="w-[96]">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.quantity')"
                                    keyboard="number"
                                    :value="$ingredient['quantity'] ?? ''"
                                    selection="0"
                                    @change="ingredients.{{ $index }}.quantity = $event"
                                />
                            </native:column>
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.unit')"
                                    :value="$ingredient['unit'] ?? ''"
                                    selection="0"
                                    @change="ingredients.{{ $index }}.unit = $event"
                                />
                            </native:column>
                        </native:row>
                    </native:column>
                @endforeach
            @endif

            @if ($step === 3)
                {{-- ── Pasos ─────────────────────────────────────────── --}}
                <native:row class="w-full items-center gap-2">
                    <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.recipes.steps') }}
                    </native:text>
                    <native:pressable class="rounded-lg bg-theme-surface px-3 py-1" @press="addStep">
                        <native:text class="text-xs font-semibold text-theme-primary">{{ __('app.recipes.add') }}</native:text>
                    </native:pressable>
                </native:row>

                @foreach ($steps as $index => $step)
                    <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                        <native:row class="w-full items-center gap-2">
                            <native:column class="h-[24] w-[24] items-center justify-center rounded-full bg-theme-primary">
                                <native:text class="text-xs font-bold text-theme-on-primary">{{ $index + 1 }}</native:text>
                            </native:column>
                            <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">
                                {{ __('app.recipes.step') }}
                            </native:text>
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-2 py-2" @press="removeStep({{ $index }})">
                                <native:icon ios="minus.circle" android="remove_circle" :size="18" class="text-theme-destructive" />
                            </native:pressable>
                        </native:row>
                        <native:outlined-text-input
                            :placeholder="__('app.recipes.step_placeholder')"
                            :value="$step['description'] ?? ''"
                            selection="0"
                            multiline="true"
                            max-lines="6"
                            @change="steps.{{ $index }}.description = $event"
                        />
                    </native:column>
                @endforeach
            @endif

            @if ($step === 4)
                {{-- ── Foto de portada ───────────────────────────────── --}}
                <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.recipes.cover') }}
                    </native:text>
                    @if ($imageUrl !== null)
                        <native:image :src="$imageUrl" class="w-full" :height="160" fit="cover" />
                    @endif
                    <native:button
                        :label="$uploading ? __('app.recipes.uploading') : __('app.recipes.pick_photo')"
                        variant="secondary"
                        class="w-full"
                        :disabled="$uploading"
                        @press="pickCover"
                    />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.photo_hint') }}</native:text>
                </native:column>

                <native:button
                    :label="$saving ? __('app.common.saving') : __('app.common.save')"
                    class="w-full"
                    :disabled="$saving"
                    @press="save"
                />
            @endif

            @if ($notice)
                <native:text class="text-xs text-theme-success">{{ $notice }}</native:text>
            @endif

            {{-- ── Navegación del asistente ──────────────────────────── --}}
            <native:row class="w-full gap-2">
                @if (! $this->isFirstStep())
                    <native:button
                        :label="__('app.common.back')"
                        variant="secondary"
                        class="flex-1"
                        @press="previous"
                    />
                @endif
                @if (! $this->isLastStep())
                    <native:button
                        :label="__('app.recipes.next')"
                        class="flex-1"
                        @press="next"
                    />
                @endif
            </native:row>

            {{-- Editando: guardar sin recorrer los cuatro pasos. --}}
            @if ($this->isEditing() && ! $this->isLastStep())
                <native:button
                    :label="$saving ? __('app.common.saving') : __('app.common.save')"
                    variant="secondary"
                    class="w-full"
                    :disabled="$saving"
                    @press="save"
                />
            @endif
        </native:column>
    </native:scroll-view>
</native:column>
