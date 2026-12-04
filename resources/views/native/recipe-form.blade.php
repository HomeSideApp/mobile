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

                {{--
                    Dos filas de dos campos, no tres en una: con un tercio de
                    ancho las etiquetas se cortaban a mitad de palabra
                    ("preparació/n") y la caja del medio crecía más que sus
                    hermanas, que es el descuadre que se veía.
                --}}
                <native:row class="w-full gap-2">
                    <native:column class="flex-1">
                        <native:outlined-text-input
                            :label="__('app.recipes.servings')"
                            keyboard="number"
                            native:model.debounce.300ms="servings"
                        />
                    </native:column>
                    <native:column class="flex-1">
                        <native:select
                            :label="__('app.recipes.difficulty_label')"
                            :value="$difficulty"
                            :options="['easy', 'medium', 'hard', 'expert']"
                            @change="setDifficulty"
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
                        @press="pickCover"
                    />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.photo_hint') }}</native:text>
                </native:column>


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
                                    @change="setIngredientName({{ $index }})"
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
                {{-- ── Pasos ─────────────────────────────────────────── --}}
                <native:row class="w-full items-center gap-2">
                    <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.recipes.steps') }}
                    </native:text>
                    <native:pressable class="rounded-lg bg-theme-surface px-3 py-1" @press="addStep">
                        <native:text class="text-xs font-semibold text-theme-primary">{{ __('app.recipes.add') }}</native:text>
                    </native:pressable>
                </native:row>

                {{-- Utensilios: hasta ahora el formulario no tenía cómo declararlos. --}}
                <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                    <native:row class="w-full items-center gap-2">
                        <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.cookware') }}</native:text>
                        <native:pressable class="rounded-lg bg-theme-surface-variant px-3 py-1" @press="addCookware">
                            <native:text class="text-xs font-semibold text-theme-primary">{{ __('app.recipes.add_cookware') }}</native:text>
                        </native:pressable>
                    </native:row>

                    @foreach ($cookware as $toolIndex => $tool)
                        <native:row class="w-full items-center gap-2">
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
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-2 py-2" @press="removeCookware({{ $toolIndex }})">
                                <native:icon ios="minus.circle" android="remove_circle" :size="18" class="text-theme-destructive" />
                            </native:pressable>
                        </native:row>
                    @endforeach
                </native:column>

                {{-- Secciones: la web las tiene y la app las ignoraba. --}}
                <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                    <native:row class="w-full items-center gap-2">
                        <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.sections') }}</native:text>
                        <native:pressable class="rounded-lg bg-theme-surface-variant px-3 py-1" @press="addSection">
                            <native:text class="text-xs font-semibold text-theme-primary">{{ __('app.recipes.add_section') }}</native:text>
                        </native:pressable>
                    </native:row>

                    @forelse ($sections as $sectionIndex => $section)
                        <native:row class="w-full items-center gap-2">
                            <native:column class="flex-1">
                                <native:outlined-text-input
                                    :placeholder="__('app.recipes.section_placeholder')"
                                    :value="$section['name']"
                                    @change="setSectionName({{ $sectionIndex }})"
                                />
                            </native:column>
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-2 py-2" @press="removeSection({{ $sectionIndex }})">
                                <native:icon ios="minus.circle" android="remove_circle" :size="18" class="text-theme-destructive" />
                            </native:pressable>
                        </native:row>
                    @empty
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.no_section') }}</native:text>
                    @endforelse
                </native:column>

                @foreach ($steps as $index => $step)
                    <native:column class="w-full gap-2 rounded-lg bg-theme-surface p-3">
                        <native:row class="w-full items-center gap-2">
                            <native:column class="h-[24] w-[24] items-center justify-center rounded-full bg-theme-primary">
                                <native:text class="text-xs font-bold text-theme-on-primary">{{ $index + 1 }}</native:text>
                            </native:column>
                            <native:text class="flex-1 text-xs font-semibold uppercase text-theme-on-surface-variant">
                                {{ __('app.recipes.step') }}
</native:text>
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-3 py-2" @press="pickStepPhoto({{ $index }})">
                                <native:text class="text-xs font-semibold text-theme-primary">
                                    @if (isset($pendingStepPhotos[$index]))
                                        {{ __('app.recipes.photo_saved') }}
                                    @else
                                        {{ __('app.recipes.pick_photo') }}
                                    @endif
                                </native:text>
                            </native:pressable>
                            @if (count($this->sectionOptions()) > 1)
                                <native:select
                                    :value="$this->sectionLabel($step['section'] ?? '')"
                                    :options="$this->sectionOptions()"
                                    @change="setStepSection({{ $index }})"
                                />
                            @endif
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-3 py-2" @press="toggleStepPreview({{ $index }})">
                                <native:text class="text-xs font-semibold text-theme-primary">{{ ($previewSteps[$index] ?? false) ? __('app.recipes.edit_step') : __('app.recipes.preview') }}</native:text>
                            </native:pressable>
                            <native:pressable class="rounded-lg bg-theme-surface-variant px-2 py-2" @press="removeStep({{ $index }})">
                                <native:icon ios="minus.circle" android="remove_circle" :size="18" class="text-theme-destructive" />
                            </native:pressable>
                        </native:row>
                        @if ($previewSteps[$index] ?? false)
                            {{-- Vista previa: lo que se lee, con el mismo parser que el detalle y el modo cocina. --}}
                            <native:text class="text-base text-theme-on-surface">
                                @foreach ($this->stepRuns($index) as $run)@if ($run['kind'] === 'text'){{ $run['text'] }}@else<native:text class="{{ $run['class'] }}">{{ $run['text'] }}</native:text>@endif
                                @endforeach
                            </native:text>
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

                {{-- Barra de inserción: escribe en el paso enfocado, donde está el cursor. --}}
                @if ($caretStep !== null)
                    <native:column class="w-full gap-2 rounded-lg bg-theme-surface-variant p-3">
                        <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                            {{ __('app.recipes.insert_into_step', ['step' => $caretStep + 1]) }}
                        </native:text>
                        <native:row class="w-full gap-2">
                            <native:button :label="__('app.recipes.insert_ingredient')" variant="secondary" class="flex-1" @press="openInsert('ingredient')" />
                            <native:button :label="__('app.recipes.insert_cookware')" variant="secondary" class="flex-1" @press="openInsert('cookware')" />
                            <native:button :label="__('app.recipes.insert_timer')" variant="secondary" class="flex-1" @press="openInsert('timer')" />
                        </native:row>

                        @if ($insertKind === 'timer')
                            <native:column class="w-full gap-2">
                                <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.insert_timer_hint') }}</native:text>
                                <native:row class="w-full gap-2">
                                    <native:button :label="__('app.recipes.insert_timer_five')" class="flex-1" @press="insertTimer" />
                                    <native:button :label="__('app.common.cancel')" variant="secondary" class="flex-1" @press="closeInsert" />
                                </native:row>
                            </native:column>
                        @elseif ($insertKind !== '')
                            <native:outlined-text-input
                                :placeholder="__('app.recipes.insert_search')"
                                :value="$insertSearch"
                                @change="setInsertSearch"
                            />
                            @if (trim($insertSearch) !== '')
                                <native:pressable class="w-full rounded-lg bg-theme-primary px-3 py-2" @press="createFromSearch">
                                    <native:text class="text-sm font-semibold text-theme-on-primary">{{ __('app.recipes.insert_create', ['name' => $insertSearch]) }}</native:text>
                                </native:pressable>
                            @endif
                            @foreach ($insertOptionList as $option)
                                <native:pressable class="w-full rounded-lg bg-theme-surface px-3 py-2" @press="insertOption({{ json_encode($insertKind) }}, {{ json_encode($option['argument']) }})">
                                    <native:text class="text-sm text-theme-on-surface">{{ $option['label'] }}</native:text>
                                </native:pressable>
                            @endforeach
                            <native:button :label="__('app.common.cancel')" variant="secondary" class="w-full" @press="closeInsert" />
                        @endif
                    </native:column>
                @endif
            @endif

            @if ($step === 4)
                {{-- ── Vista previa: la receta como se va a leer ──────── --}}
                <native:column class="w-full gap-1">
                    <native:text class="text-lg font-bold text-theme-on-surface">{{ $name !== '' ? $name : __('app.recipes.untitled') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">
                        {{ $this->previewMeta() }}
                    </native:text>
                </native:column>

                @if ($imageUrl !== null)
                    <native:image :src="$imageUrl" class="w-full" :height="160" fit="cover" />
                @endif

                @if (trim($description) !== '')
                    <native:text class="text-sm text-theme-on-surface-variant">{{ $description }}</native:text>
                @endif

                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.ingredients') }}</native:text>
                <native:column class="w-full gap-1 rounded-lg bg-theme-surface p-3">
                    {{-- El formulario arranca con una fila vacía: sin filtrar, la
                         tarjeta se dibuja vacía en vez de decir que no hay nada. --}}
                    @php($named = array_values(array_filter($ingredients, static fn (array $i): bool => trim((string) ($i['name'] ?? '')) !== '')))
                    @forelse ($named as $ingredient)
                        <native:row class="w-full items-center gap-2">
                            <native:text class="flex-1 text-sm text-theme-on-surface">{{ $ingredient['name'] }}</native:text>
                            <native:text class="text-sm text-theme-on-surface-variant">
                                {{ trim($ingredient['quantity'].' '.$ingredient['unit']) }}
                            </native:text>
                        </native:row>
                    @empty
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.no_ingredients') }}</native:text>
                    @endforelse
                </native:column>

                @if (count($cookware) > 0)
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.cookware') }}</native:text>
                    <native:column class="w-full gap-1 rounded-lg bg-theme-surface p-3">
                        @foreach ($cookware as $tool)
                            @if (trim($tool['name']) !== '')
                                <native:text class="text-sm text-theme-on-surface">{{ $tool['name'] }}</native:text>
                            @endif
                        @endforeach
                    </native:column>
                @endif

                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.recipes.steps') }}</native:text>
                @foreach ($steps as $index => $step)
                    @if (trim($step['description']) !== '')
                        <native:column class="w-full gap-1 rounded-lg bg-theme-surface p-3">
                            <native:row class="w-full items-center gap-2">
                                <native:column class="h-[24] w-[24] items-center justify-center rounded-full bg-theme-primary">
                                    <native:text class="text-xs font-bold text-theme-on-primary">{{ $index + 1 }}</native:text>
                                </native:column>
                                @if (($step['section'] ?? '') !== '')
                                    <native:text class="text-xs text-theme-on-surface-variant">{{ $this->sectionLabel($step['section']) }}</native:text>
                                @endif
                            </native:row>
                            {{-- Los pasos se leen como en el detalle: tramos de Cooklang, no sintaxis. --}}
                            <native:text class="text-sm text-theme-on-surface">
                                @foreach ($this->stepRuns($index) as $run)@if ($run['kind'] === 'text'){{ $run['text'] }}@else<native:text class="{{ $run['class'] }}">{{ $run['text'] }}</native:text>@endif
                                @endforeach
                            </native:text>
                        </native:column>
                    @endif
                @endforeach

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
