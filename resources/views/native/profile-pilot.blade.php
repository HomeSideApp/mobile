<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-5">

            <native:hs-card
                icon="user"
                :title="__('app.profile.account')"
                :subtitle="($userName ?? ($hasSession ? __('app.profile.session_active') : __('app.profile.no_session'))).($userEmail ? ' · '.$userEmail : '')"
                :pressable="false"
            />

            <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.profile.language') }}</native:text>
                <native:hs-select-field
                    :label="__('app.profile.language')"
                    :value="$localeValue"
                    :options="array_map(static fn (string $label): array => ['id' => $label, 'label' => $label], $localeOptions)"
                    @value-changed="setLocaleOption"
                />
                @if ($languageNotice)
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $languageNotice }}</native:text>
                @endif
                <native:hs-select-field
                    :label="__('app.profile.appearance')"
                    :value="$appearanceValue"
                    :options="array_map(static fn (string $label): array => ['id' => $label, 'label' => $label], $appearanceOptions)"
                    @value-changed="setAppearanceOption"
                />
            </native:column>

            <native:hs-card
                icon="server"
                :title="__('app.profile.server')"
                :subtitle="$server ?? __('app.profile.not_configured')"
                :pressable="false"
            />

            @if ($hasSession)
                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.profile.cloud_ai') }}</native:text>
                    <native:text class="text-sm font-semibold text-theme-on-surface">{{ $allowCloudAi ? __('app.profile.cloud_ai_on') : __('app.profile.cloud_ai_off') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.profile.cloud_ai_hint') }}</native:text>
                    <native:hs-button
                        :label="$allowCloudAi ? __('app.profile.cloud_ai_disable') : __('app.profile.cloud_ai_enable')"
                        icon="sparkles"
                        variant="secondary"
                        :disabled="$busy"
                        @pressed="toggleCloudAi"
                    />
                    @if ($aiNotice)
                        <native:text class="text-xs text-theme-on-surface-variant">{{ $aiNotice }}</native:text>
                    @endif
                </native:column>
            @endif

            <native:column class="w-full gap-3 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.profile.version') }}</native:text>
                <native:row class="w-full row items-center gap-2">
                    <native:text class="flex-1 text-sm text-theme-on-surface">{{ __('app.common.app_name') }} {{ $update['current_version'] ?? '—' }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $update['channel_label'] ?? '' }}</native:text>
                </native:row>

                @if ($updateAvailable)
                    <native:hs-status-banner
                        tone="info"
                        :message="is_string($update['latest_version'] ?? null)
                            ? __('app.updates.available_version', ['version' => $update['latest_version']])
                            : __('app.updates.available')"
                    />
                    @if (is_string($update['notes'] ?? null))
                        <native:text class="text-xs text-theme-on-surface-variant">{{ $update['notes'] }}</native:text>
                    @endif

                    @if (in_array($downloadStatus, ['pending', 'running', 'paused'], true))
                        <native:row class="w-full row items-center gap-2">
                            <native:activity-indicator />
                            <native:text class="flex-1 text-sm text-theme-on-surface">
                                {{ $downloadStatus === 'running'
                                    ? __('app.updates.downloading', ['progress' => $downloadProgress])
                                    : __('app.updates.'.($downloadStatus === 'paused' ? 'waiting_network' : 'queued')) }}
                            </native:text>
                        </native:row>
                    @endif

                    <native:hs-button
                        :label="$downloadStatus === 'failed'
                            ? __('app.updates.retry')
                            : ($downloadStatus === 'successful' ? __('app.updates.install') : __('app.updates.download'))"
                        icon="arrow-down-left"
                        :disabled="in_array($downloadStatus, ['pending', 'running', 'paused'], true)"
                        @pressed="downloadUpdate"
                    />
                    @if ($downloadMessage)
                        <native:text class="text-xs text-theme-on-surface-variant">{{ $downloadMessage }}</native:text>
                    @endif
                @elseif (($update['state'] ?? '') === 'up_to_date')
                    <native:hs-status-banner tone="success" :message="__('app.profile.up_to_date')" />
                @elseif (($update['state'] ?? '') === 'unavailable')
                    <native:hs-status-banner tone="warning" :message="$update['message'] ?? ''" />
                @endif

                <native:hs-button
                    :label="__('app.profile.check')"
                    icon="rotate-ccw"
                    variant="secondary"
                    :busy="$checkingUpdate"
                    :disabled="$checkingUpdate"
                    @pressed="checkForUpdates"
                />
                <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.updates.hint') }}</native:text>
            </native:column>

            <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.profile.channel') }}</native:text>
                <native:hs-select-field
                    :label="__('app.profile.channel')"
                    :value="$channelValue"
                    :options="array_map(static fn (string $label): array => ['id' => $label, 'label' => $label], $channelOptions)"
                    @value-changed="setChannelOption"
                />
                @if ($channelDescription !== '')
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $channelDescription }}</native:text>
                @endif
            </native:column>

            <native:hs-card
                icon="lock"
                :title="__('app.profile.security')"
                :subtitle="__('app.profile.two_factor', ['state' => $twoFactorEnabled ? __('app.profile.two_factor_on') : __('app.profile.two_factor_off')]).' · '.__('app.profile.security_hint')"
                :pressable="false"
            />

            <native:hs-button :label="__('app.profile.change_server')" icon="server" variant="secondary" @pressed="changeServer" />

            @if ($hasSession)
                <native:hs-button :label="__('app.profile.logout')" icon="log-out" variant="destructive" :busy="$busy" :disabled="$busy" @pressed="logout" />
            @else
                <native:hs-button :label="__('app.profile.login')" icon="arrow-right" @pressed="goToLogin" />
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

            <native:text class="text-center text-xs text-theme-on-surface-variant">
                {{ __('app.profile.footer', ['version' => config('nativephp.version')]) }}
            </native:text>

        </native:column>
    </native:scroll-view>
</native:column>
