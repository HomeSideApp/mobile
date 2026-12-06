<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-5">

            {{-- La tarjeta de fallo dice lo suyo (estado localizado + el mensaje
                 del servidor como detalle): el aviso suelto de arriba sólo
                 hace falta cuando no la hay. --}}
            @php($failureCardShown = $importId !== null && ! $consentRequired && ! in_array($status, ['queued', 'processing', 'review_required', 'offline', 'uploaded'], true))

            @if ($error && ! $failureCardShown)
                <native:column class="w-full rounded-lg bg-theme-destructive/10 p-4">
                    <native:text class="text-sm text-theme-destructive">{{ $error }}</native:text>
                </native:column>
            @endif

            @if ($consentRequired)
                {{-- El ticket no salió del servidor: espera una decisión, no un reintento. --}}
                <native:column class="w-full gap-3 rounded-lg bg-theme-surface p-4">
                    <native:text class="text-base font-semibold text-theme-on-surface">{{ __('app.ticket.consent_title') }}</native:text>
                    <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.ticket.consent_body') }}</native:text>
                    <native:button :label="__('app.ticket.consent_allow')" class="w-full" :disabled="$busy" @press="allowCloudAi" />
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.ticket.consent_hint') }}</native:text>
                </native:column>
            @endif

            @if (in_array($status, ['queued', 'processing'], true))
                <native:column class="w-full items-center gap-3 rounded-lg bg-theme-surface-variant px-4 py-10">
                    <native:activity-indicator />
                    <native:text class="text-sm text-theme-on-surface">{{ __('app.ticket.reading') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ $progress }}%</native:text>
                </native:column>
            @elseif ($status === 'review_required')
                <native:column class="w-full gap-3 rounded-lg bg-theme-surface p-4">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">
                        {{ __('app.ticket.review') }}
                    </native:text>

                    <native:text class="text-2xl font-bold text-theme-on-surface">{{ $total }}</native:text>

                    @if ($title)
                        <native:row class="w-full items-center gap-2">
                            <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.expense_form.title') }}</native:text>
                            <native:spacer />
                            <native:text class="text-sm text-theme-on-surface">{{ $title }}</native:text>
                        </native:row>
                    @endif

                    @if ($place)
                        <native:row class="w-full items-center gap-2">
                            <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.expense_form.place') }}</native:text>
                            <native:spacer />
                            <native:text class="text-sm text-theme-on-surface">{{ $place }}</native:text>
                        </native:row>
                    @endif

                    @if ($date)
                        <native:row class="w-full items-center gap-2">
                            <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.expense_form.date') }}</native:text>
                            <native:spacer />
                            <native:text class="text-sm text-theme-on-surface">{{ $date }}</native:text>
                        </native:row>
                    @endif

                    @foreach ($warnings as $warning)
                        <native:text class="text-xs text-theme-on-surface-variant">· {{ $warning }}</native:text>
                    @endforeach
                </native:column>

                <native:row class="w-full items-center gap-2">
                    <native:button
                        :label="__('app.ticket.discard')"
                        variant="secondary"
                        class="flex-1"
                        @press="discard"
                    />
                    <native:button
                        :label="__('app.ticket.confirm')"
                        :loading="$busy"
                        class="flex-1"
                        @press="confirm"
                    />
                </native:row>
            @elseif ($status === 'offline')
                <native:column class="w-full items-center gap-3 rounded-lg bg-theme-surface-variant px-4 py-10">
                    <native:icon ios="clock.arrow.circlepath" android="schedule" :size="30" class="text-theme-primary" />
                    <native:text class="text-center text-sm text-theme-on-surface">
                        {{ __('app.ticket.queued_offline') }}
                    </native:text>
                    <native:button :label="__('app.ticket.pick')" class="w-full" @press="discard" />
                </native:column>
            @elseif ($status === 'uploaded')
                <native:column class="w-full items-center gap-3 rounded-lg bg-theme-surface-variant px-4 py-10">
                    <native:icon ios="checkmark.circle" android="check_circle" :size="30" class="text-theme-primary" />
                    <native:text class="text-center text-sm text-theme-on-surface">
                        {{ __('app.ticket.queued_uploaded') }}
                    </native:text>
                    <native:button :label="__('app.ticket.pick')" class="w-full" @press="discard" />
                </native:column>
            @elseif ($importId === null)
                <native:column class="w-full items-center gap-3 rounded-lg bg-theme-surface px-4 py-10">
                    <native:icon ios="doc.text.viewfinder" android="document_scanner" :size="30" class="text-theme-primary" />
                    <native:text class="text-base font-semibold text-theme-on-surface">{{ __('app.ticket.pick_title') }}</native:text>
                    <native:text class="text-center text-sm text-theme-on-surface-variant">{{ __('app.ticket.pick_hint') }}</native:text>
                    <native:button :label="__('app.ticket.pick')" class="w-full" @press="pickTicket" />
                </native:column>
            @elseif (! $consentRequired)
                <native:column class="w-full gap-3 rounded-lg bg-theme-surface p-4">
                    @if ($failureTitle)
                        {{-- El texto fijo dice qué hacer; el del servidor, que viene
                             en inglés y sólo cuenta el síntoma, queda de detalle. --}}
                        <native:text class="text-sm font-semibold text-theme-destructive">{{ $failureTitle }}</native:text>
                        @if ($failureBody)
                            <native:text class="text-sm text-theme-on-surface">{{ $failureBody }}</native:text>
                        @endif
                        @if ($error !== null && $error !== '')
                            <native:text class="text-xs text-theme-on-surface-variant">{{ $error }}</native:text>
                        @endif
                    @else
                        {{-- La causa que manda el servidor, si vino; el texto fijo
                             describe el síntoma y no ayuda a arreglarlo. --}}
                        <native:text class="text-sm text-theme-destructive">
                            {{ $error !== null && $error !== '' ? $error : __('app.ticket.failed') }}
                        </native:text>
                    @endif
                    <native:button :label="__('app.ticket.retry')" class="w-full" @press="discard" />
                </native:column>
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
