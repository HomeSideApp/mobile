<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-4">

            @if ($loading)
                <native:hs-loading-state :label="__('app.common.loading')" />
            @elseif (count($steps) === 0)
                <native:hs-empty-state icon="book-open" :title="__('app.recipes.no_steps')" />
            @else
                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                    {{ __('app.recipes.step_of', ['current' => $steps[$index]['number'], 'total' => count($steps)]) }}
                </native:text>

                <native:column class="w-full gap-3 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                    <native:text class="text-base text-theme-on-surface">@foreach ($steps[$index]['runs'] as $run){{ $run['text'] }} @endforeach</native:text>
                    @if ($steps[$index]['image_url'] !== null)
                        <native:image :src="$steps[$index]['image_url']" class="w-full rounded-md" :height="180" fit="cover" />
                    @endif
                    @foreach ($steps[$index]['timers'] as $timer)
                        <native:pressable
                            key="timer-{{ $loop->index }}"
                            class="w-full rounded-md bg-theme-secondary px-3 py-2"
                            @press="startTimer({{ json_encode($timer['name']) }}, {{ $timer['duration'] }})"
                        >
                            <native:row class="w-full row items-center justify-center gap-2">
                                <native:hs-icon name="timer" size="16" tint="on-secondary" />
                                <native:text class="text-sm font-semibold text-theme-on-secondary">
                                    {{ __('app.recipes.start_timer', ['name' => $timer['name'] !== '' ? $timer['name'] : __('app.recipes.timer'), 'minutes' => max(1, intdiv($timer['duration'], 60))]) }}
                                </native:text>
                            </native:row>
                        </native:pressable>
                    @endforeach
                </native:column>

                @if ($remaining !== null)
                    <native:column class="w-full items-center gap-2 rounded-lg bg-theme-surface-variant p-4">
                        <native:hs-timer-display
                            :remaining-seconds="$remaining"
                            :running="true"
                            :label="$timerLabel ?? ''"
                            @pause-requested="stopTimer"
                            @reset-requested="stopTimer"
                        />
                        <native:hs-button :label="__('app.recipes.stop_timer')" variant="ghost" @pressed="stopTimer" />
                    </native:column>
                @endif

                @if ($notice)
                    <native:hs-status-banner tone="success" :message="$notice" />
                @endif

                <native:row class="w-full row items-center gap-2">
                    <native:hs-button
                        :label="__('app.recipes.previous')"
                        variant="secondary"
                        :disabled="$index === 0"
                        @pressed="previous"
                    />
                    <native:hs-button
                        :label="__('app.recipes.next')"
                        :disabled="$index >= count($steps) - 1"
                        @pressed="next"
                    />
                </native:row>
            @endif

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
