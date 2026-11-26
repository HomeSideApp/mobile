<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

            <native:text class="text-sm text-theme-on-surface-variant">
                {{ __('app.recipes.generate_hint') }}
            </native:text>

            <native:outlined-text-input
                :placeholder="__('app.recipes.generate_placeholder')"
                :value="$prompt"
                @change="prompt = $event"
                submit-label="send"
                multiline="true"
                max-lines="4"
                @submit="generate"
            />

            @if ($error !== '')
                <native:column class="w-full gap-1 rounded-lg bg-theme-surface-variant p-3">
                    <native:text class="text-sm font-semibold text-theme-destructive">
                        {{ __('app.recipes.generate_failed') }}
                    </native:text>
                    <native:text class="text-sm text-theme-on-surface">{{ $error }}</native:text>
                </native:column>
            @endif

            @if ($consentRequired)
                {{-- Nada salió del servidor: falta un permiso, no hay un error que mostrar. --}}
                <native:column class="w-full gap-3 rounded-lg bg-theme-surface p-4">
                    <native:text class="text-base font-semibold text-theme-on-surface">{{ __('app.recipes.consent_title') }}</native:text>
                    <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.recipes.consent_body') }}</native:text>
                    <native:button :label="__('app.recipes.consent_allow')" class="w-full" :disabled="$generating" @press="allowCloudAi" />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.recipes.consent_hint') }}</native:text>
                </native:column>
            @endif

            @if ($generating)
                <native:row class="w-full items-center justify-center gap-2 py-6">
                    <native:activity-indicator />
                    <native:text class="text-sm text-theme-on-surface-variant">
                        {{ __('app.recipes.generating') }}
                    </native:text>
                </native:row>
            @elseif (! $consentRequired)
                <native:button
                    :label="__('app.recipes.generate_action')"
                    class="w-full"
                    @press="generate"
                />
            @endif

            @if ($draft !== null)
                <native:column class="w-full gap-3 rounded-lg bg-theme-surface p-4">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.recipes.generate_result') }}
                    </native:text>
                    <native:text class="text-lg font-semibold text-theme-on-surface">
                        {{ $this->draftName() }}
                    </native:text>
                    <native:text class="text-sm text-theme-on-surface-variant">
                        {{ $this->summary() }}
                    </native:text>

                    <native:button
                        :label="__('app.recipes.open_form')"
                        class="w-full"
                        @press="openForm"
                    />
                    <native:button
                        :label="__('app.recipes.regenerate')"
                        variant="secondary"
                        class="w-full"
                        @press="regenerate"
                    />
                </native:column>
            @endif

            <native:button
                :label="__('app.common.cancel')"
                variant="secondary"
                class="w-full"
                @press="close"
            />
        </native:column>
    </native:scroll-view>
</native:column>
