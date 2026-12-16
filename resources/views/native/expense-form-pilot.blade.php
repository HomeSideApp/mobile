<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-5">

            @if ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @endif

            <native:hs-segmented-tabs
                :options="[__('app.expense_form.expense'), __('app.expense_form.income')]"
                :value="$type === 'income' ? __('app.expense_form.income') : __('app.expense_form.expense')"
                @value-changed="onTypeTab"
            />

            <native:column class="w-full gap-3 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                <native:hs-field
                    :label="__('app.expense_form.title')"
                    :value="$title"
                    :placeholder="__('app.expense_form.title_placeholder')"
                    @value-changed="onTitleField"
                />
                <native:hs-field
                    :label="__('app.expense_form.amount', ['currency' => $currency])"
                    :value="$amount"
                    keyboard="decimal"
                    @value-changed="onAmountField"
                />
                @if ($accountOptions !== [])
                    <native:hs-select-field
                        :label="__('app.expense_form.account')"
                        :value="collect($accountOptions)->firstWhere('value', $accountId)['label'] ?? ''"
                        :options="array_column($accountOptions, 'label')"
                        @value-changed="setAccount"
                    />
                @endif
                <native:hs-field
                    :label="__('app.expense_form.place')"
                    :value="$place"
                    @value-changed="onPlaceField"
                />
                <native:hs-field
                    :label="__('app.expense_form.date')"
                    :value="$occurredAt"
                    :placeholder="__('app.expense_form.date_hint')"
                    @value-changed="onDateField"
                />
                <native:hs-field
                    :label="__('app.expense_form.notes')"
                    :value="$notes"
                    multiline
                    :min-lines="2"
                    @value-changed="onNotesField"
                />
            </native:column>

            @if ($participants !== [])
                <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.expense_form.participants') }}</native:text>
                    <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.expense_form.participants_hint') }}</native:text>
                    @foreach ($participants as $participant)
                        <native:hs-split-person-row
                            key="participant-{{ $participant['id'] }}"
                            :participant-id="$participant['id']"
                            :display-name="$participant['name']"
                            :selected="$participant['selected']"
                            @toggle-requested="toggleParticipant"
                        />
                    @endforeach
                </native:column>
            @endif

            <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.expense_form.ticket') }}</native:text>

                @foreach ($attachments as $attachment)
                    <native:hs-attachment-row
                        key="attachment-{{ $loop->index }}"
                        :item-id="(string) $loop->index"
                        :filename="$attachment"
                        kind="file"
                    />
                @endforeach

                @if ($documentId)
                    <native:hs-attachment-row
                        item-id="document"
                        :filename="$documentName ?? ''"
                        kind="receipt"
                        :status="'ready'"
                    />
                    <native:hs-button :label="__('app.expense_form.ticket_remove')" variant="secondary" icon="trash-2" @pressed="removeTicket" />
                @else
                    <native:hs-button
                        :label="__('app.expense_form.ticket_attach')"
                        variant="secondary"
                        icon="paperclip"
                        :busy="$uploading"
                        :disabled="$uploading"
                        @pressed="attachTicket"
                    />
                @endif
            </native:column>

            <native:hs-button :label="__('app.common.save')" :busy="$saving" :disabled="$saving" @pressed="save" />

            @if ($transactionId)
                <native:hs-confirm-dialog
                    :visible="$confirmDelete"
                    :title="__('app.expense_form.delete_confirm')"
                    :confirm-label="__('app.expense_form.delete')"
                    :cancel-label="__('app.common.cancel')"
                    @confirmed="delete"
                    @dismissed="cancelDelete"
                />
                @if (! $confirmDelete)
                    <native:hs-button :label="__('app.expense_form.delete')" variant="destructive" icon="trash-2" @pressed="askDelete" />
                @endif
            @endif

        </native:column>
    </native:scroll-view>
</native:column>
