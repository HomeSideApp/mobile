<native:column class="w-full h-full bg-theme-background">
    <native:scroll-view class="w-full flex-1">
        <native:column class="w-full gap-4 p-5">

            @if ($needsLogin)
                <native:hs-empty-state
                    icon="lock"
                    :title="__('app.lists.needs_login')"
                    :action-label="__('app.profile.login')"
                    @action-requested="goToLogin"
                />
            @elseif ($error)
                <native:hs-status-banner tone="error" :message="$error" />
            @elseif ($householdId === null)
                <native:hs-empty-state
                    icon="home"
                    :title="__('app.house.empty_title')"
                    :body="__('app.house.empty_subtitle')"
                    :action-label="__('app.households.create')"
                    @action-requested="createHousehold"
                />
            @else
                <native:hs-card
                    icon="home"
                    :title="$householdName"
                    :subtitle="trim(($householdDescription ?? '').' · '.trans_choice('app.house.members_count', $membersCount, ['count' => $membersCount]).($since ? ' · '.__('app.house.since', ['date' => $since]) : ''), ' ·')"
                    :pressable="false"
                />

                <native:row class="w-full row items-center gap-3">
                    <native:column class="flex-1 items-center gap-1 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        <native:text class="text-xl font-bold text-theme-on-surface">{{ $pendingCount }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.house.pending') }}</native:text>
                    </native:column>
                    <native:column class="flex-1 items-center gap-1 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        <native:text class="text-xl font-bold text-theme-on-surface">{{ $listsCount }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.house.lists') }}</native:text>
                    </native:column>
                    <native:column class="flex-1 items-center gap-1 rounded-lg border border-theme-outline-variant bg-theme-surface p-3">
                        <native:text class="text-xl font-bold text-theme-on-surface">{{ $recipesCount }}</native:text>
                        <native:text class="text-xs text-theme-on-surface-variant">{{ __('app.house.recipes') }}</native:text>
                    </native:column>
                </native:row>

                @if ($modules !== [])
                    <native:column class="w-full gap-2 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                        <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.house.modules') }}</native:text>
                        @foreach ($modules as $module)
                            <native:row class="w-full row items-center gap-2">
                                <native:hs-icon name="{{ $module['enabled'] ? 'check-circle-2' : 'circle' }}" size="16" tint="{{ $module['enabled'] ? 'primary' : 'on-surface-variant' }}" />
                                <native:text class="flex-1 text-sm text-theme-on-surface">{{ $module['label'] }}</native:text>
                                <native:text class="text-xs text-theme-on-surface-variant">{{ $module['enabled'] ? __('app.house.module_enabled') : __('app.house.module_disabled') }}</native:text>
                            </native:row>
                        @endforeach
                    </native:column>
                @endif

                <native:column class="w-full gap-3 rounded-lg border border-theme-outline-variant bg-theme-surface p-4">
                    <native:text class="text-xs font-semibold uppercase text-theme-on-surface-variant">{{ __('app.house.members') }}</native:text>

                    <native:row class="w-full row items-center gap-2">
                        <native:hs-button :label="__('app.house.invite_by_email')" icon="mail" @pressed="openInvite" />
                        <native:hs-button :label="__('app.house.invite_share')" icon="send" variant="secondary" @pressed="shareInviteLink" />
                    </native:row>

                    @if ($inviteNotice)
                        <native:hs-status-banner tone="success" :message="$inviteNotice" />
                    @endif
                    @if ($inviteError && ! $inviteOpen)
                        <native:hs-status-banner tone="error" :message="$inviteError" />
                    @endif

                    @forelse ($members as $member)
                        <native:hs-member-row
                            key="member-{{ $loop->index }}"
                            :member-id="(string) $loop->index"
                            :display-name="$member['name']"
                            :role-label="trim($member['role_label'].' · '.$member['email'].($member['joined'] ? ' · '.$member['joined'] : ''), ' ·')"
                        />
                    @empty
                        <native:text class="text-sm text-theme-on-surface-variant">{{ __('app.house.no_members') }}</native:text>
                    @endforelse
                </native:column>
            @endif

            @if ($householdId !== null)
                <native:hs-setting-row
                    setting-id="manage_homes"
                    icon="layout-grid"
                    :title="__('app.house.manage_homes')"
                    :subtitle="__('app.house.manage_homes_hint')"
                    @pressed="openHouseholds"
                />
            @endif

            @if ($invitations !== [])
                <native:column class="w-full gap-3">
                    <native:hs-section-header :title="trans_choice('app.house.invitations_count', $invitationCount, ['count' => $invitationCount])" />
                    @foreach ($invitations as $invitation)
                        <native:hs-invitation-row
                            key="invitation-{{ $invitation['id'] }}"
                            :invitation-id="$invitation['id']"
                            :label="$invitation['household']"
                            :status-label="$invitation['inviter'] ? __('app.house.invited_by', ['name' => $invitation['inviter']]) : ''"
                            :available-actions="[
                                ['id' => 'accept', 'label' => __('app.house.invitation_accept')],
                                ['id' => 'decline', 'label' => __('app.house.invitation_decline')],
                            ]"
                            @action-requested="onInvitationAction"
                        />
                    @endforeach
                </native:column>
            @endif

        </native:column>
    </native:scroll-view>

    <native:bottom-sheet :visible="$inviteOpen" @dismiss="closeInvite" detents="medium">
        <native:column class="w-full gap-3 p-5">
            <native:hs-sheet-header
                :title="__('app.house.invite_title')"
                :subtitle="__('app.house.invite_hint')"
                @dismissed="closeInvite"
            />
            <native:hs-field
                :label="__('app.house.invite_email_label')"
                :value="$inviteEmail"
                keyboard="email"
                @value-changed="onInviteEmailField"
            />
            @if ($inviteError)
                <native:hs-status-banner tone="error" :message="$inviteError" />
            @endif
            <native:row class="w-full row items-center gap-2">
                <native:hs-button :label="__('app.common.cancel')" variant="secondary" @pressed="closeInvite" />
                <native:hs-button :label="__('app.house.invite_send')" :busy="$inviting" :disabled="$inviting" @pressed="sendInvite" />
            </native:row>
        </native:column>
    </native:bottom-sheet>
</native:column>
