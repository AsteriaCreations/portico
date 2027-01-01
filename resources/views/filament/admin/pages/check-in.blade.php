<x-filament-panels::page>
    {{-- Filament's own page layout skips rendering this for any page implementing HasTable,
    assuming the table's own view provides it instead (vendor/filament/filament/resources/views
    /components/page/index.blade.php). That assumption breaks here: this page's table only
    renders inside the "@if ($event)" block below, since it's a back-check-in roster for
    tonight's event, not an always-present resource list. With no event selected, neither copy
    of the modals placeholder existed anywhere on the page, so every action (Open/Close Box,
    checkIn, ...) silently failed to show its modal -- the server response was always correct,
    there was just nothing listening for it client-side. Rendering it here unconditionally
    fixes that; Filament's own hasActionsModalRendered guard makes it a harmless no-op on the
    rare render where the table's own copy also shows up. --}}
    <x-filament-actions::modals />

    {{-- Text colour for the green/amber/red lines below. The -600 shades used
    for borders and tints read at only ~3:1 as text on a light background
    (WCAG AA needs 4.5:1), so text goes a shade darker in light mode and
    lighter in dark mode. A scoped <style>, not dark: utilities, so it holds
    even on an install that never ran `npm run build`. --}}
    <style>
        .desk-text-go { color: var(--success-800, #166534); }
        .desk-text-check { color: var(--warning-800, #92400e); }
        .desk-text-stop { color: var(--danger-700, #b91c1c); }
        .dark .desk-text-go { color: var(--success-400, #4ade80); }
        .dark .desk-text-check { color: var(--warning-400, #fbbf24); }
        .dark .desk-text-stop { color: var(--danger-400, #f87171); }
    </style>

    {{-- Training mode: every write action on this page short-circuits while
    it's on (CheckIn::haltForTraining()), so a new volunteer can rehearse the
    whole flow with nothing persisted. Inline CSS variables, not Tailwind
    bg-warning-* utilities -- those aren't in this panel theme's compiled CSS,
    same convention as the status strip and register picker below. --}}
    @if ($this->trainingMode)
        <div
            role="status"
            class="rounded-xl px-5 py-4"
            style="border-left: 5px solid var(--warning-600, #d97706); background-color: color-mix(in srgb, var(--warning-600, #d97706) 12%, transparent);"
        >
            <p class="desk-text-check text-base font-semibold">
                {{ __('Training mode — practice freely. Nothing you do here is saved.') }}
            </p>
            <p class="mt-1 text-sm" style="opacity: .75;">
                {!! __('Practice on the "Practice: …" events and people: search "Practice" for someone to check in. Some are already on the checked-in list so you can see every icon. The screen behaves exactly as normal — status line, Due total, confirmations — but nothing you do is saved. Use the <strong>Exit training mode</strong> button above for real check-ins.') !!}
            </p>
        </div>
    @endif

    <x-screen-instructions :title="__('How to check someone in')">
        <p>{!! __('1. Search for the <strong>member</strong> first, by :fields.', ['fields' => e($this->memberSearchFieldsLabel())]) !!}</p>
        <p>{!! __('2. Read the <strong>status line</strong> — green means go, amber means do one thing first, red means stop and get a manager. It shows before you pick an event.') !!}</p>
        <p>{!! __("3. Pick tonight's <strong>event</strong> to see what's due.") !!}</p>
        <p>{!! __('4. Take payment for the amount on the <strong>Due</strong> line, then click <strong>Check in</strong>.') !!}</p>
        <p>{{ __('Missed the amount due after checking someone in? It stays in the bell (top right) until your next check-in.') }}</p>
        <p>{{ __("If a watchlist note asks for a staff-channel message, send it first, then tick the acknowledgement — you can't proceed without it.") }}</p>
        <p>{!! __('Already paid ahead or on the comp list? The screen says <strong>Prepaid — not yet arrived</strong>; click <strong>Mark arrived</strong> instead of Check in.') !!}</p>
        <p>{!! __('Practicing? <strong>Enter training mode</strong> at the top of the screen — everything behaves as normal, but nothing is saved.') !!}</p>
        <p>{{ __('Everything folded away — selling a subscription or day pass, add-ons / vouchers / comps, the cash box — is still here, one click open, and never needed for a normal check-in.') }}</p>
        @if (\App\Models\MembershipSetting::current()->private_rentals_enabled)
            <p>{!! __('Booking a room for a member\'s private rental? Pick the member, then <strong>Book a private rental</strong>. The dialog shows the total before you book; it\'s paid at the start of the rental. Their upcoming bookings list on the card with <strong>Change</strong> and <strong>Cancel booking</strong>; on the day, use <strong>Collect payment</strong> there.') !!}</p>
        @endif
        @if (\App\Models\MembershipSetting::current()->hold_desk_prepay_cash)
            <p>{{ __('Cash taken for a future event (a prepay) doesn\'t stay in the box: put it in that event\'s prepay envelope. The box\'s expected count leaves it out.') }}</p>
        @endif
        <p>{!! __('Two different things say "subscription": <strong>Payment options</strong> below uses one to cover tonight\'s entry fee, as part of this same check-in. <strong>Sell a subscription or day pass</strong> is a separate, standalone sale that doesn\'t check anyone in.') !!}</p>
        <p>{!! __('Print the <a href=":url" target="_blank" rel="noopener" class="underline">desk reference card</a> for this screen.', ['url' => route('desk-reference-cards').'#check-in']) !!}</p>
    </x-screen-instructions>

    {{-- No wire:poll here on purpose: this whole section shares one Livewire message-bus
    scope with the page's own actions (Open/Close Box, record a drop). A poll request in
    flight when an action is clicked gets Livewire's own request cancelled in favor of the
    click -- silently dropping it. The "expected now" total still needs to live-refresh from
    other terminals sharing the same cashbox, so that one number is pulled out into an
    isolated register-box-summary component with its own poll and its own scope, which can
    never again collide with a click here. --}}
    @if (\App\Models\MembershipSetting::current()->register_shifts_enabled)
        {{-- This register picker is a hand-rolled <select> (Filament's page
        schema doesn't offer a bare select, and id="registerId" has to stay
        stable for the register_shifts_enabled visibility tests), so it needs
        its own dark-mode colours -- the dark: Tailwind utilities on it don't
        resolve in this panel's compiled CSS, same gap the status strip hit.
        color-scheme also switches the native dropdown popup. --}}
        <style>
            #registerId {
                color-scheme: light;
                background-color: var(--gray-50, #f9fafb);
                color: var(--gray-950, #030712);
                border-color: var(--gray-300, #d1d5db);
            }
            .dark #registerId {
                color-scheme: dark;
                background-color: var(--gray-800, #1f2937);
                color: var(--gray-100, #f3f4f6);
                border-color: var(--gray-600, #4b5563);
            }
        </style>
        <x-filament::section>
            <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:gap-4">
                <div class="flex items-center gap-2">
                    <label for="registerId" class="text-sm font-medium">{{ __('Register') }}</label>
                    <select
                        id="registerId"
                        wire:model.live="registerId"
                        class="fi-input block rounded-lg border text-sm shadow-sm"
                    >
                        <option value="">{{ __('— none —') }}</option>
                        @foreach ($this->getRegisterOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>

                @if ($this->getCurrentRegister() && $this->trainingMode)
                    {{-- Training mode: a practice box kept in the session only
                    (PracticesCashBox). The real box is neither shown nor touched. --}}
                    @php
                        $practiceBox = $this->practiceBox();
                    @endphp

                    @if ($practiceBox)
                        <div wire:key="practice-box-open-{{ $this->registerId }}">
                            <p role="status" class="text-sm text-gray-500">
                                {{ __('Practice box open since :time — opened :opening, expected now :expected', [
                                    'time' => \Illuminate\Support\Carbon::parse($practiceBox['opened_at'])->isoFormat('LT'),
                                    'opening' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($practiceBox['opening'])),
                                    'expected' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($this->practiceBoxExpectedCents($practiceBox))),
                                ]) }}
                            </p>
                            <p role="status" class="text-sm text-gray-500">
                                {{ __('Cash taken :cash · Other cash :other · Drops :drops', [
                                    'cash' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($practiceBox['cash'])),
                                    'other' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($practiceBox['other'])),
                                    'drops' => \App\Models\MembershipSetting::formatMoney(\App\Support\Cents::toFloat($practiceBox['drops'])),
                                ]) }}
                            </p>
                        </div>
                    @else
                        <div wire:key="practice-box-closed-{{ $this->registerId }}">
                            {{ $this->openPracticeBoxAction }}
                        </div>
                    @endif
                @elseif ($this->getCurrentRegister())
                    @php
                        $openShift = $this->getOpenShift();
                    @endphp

                    @if ($openShift)
                        {{-- Distinct wire:key from the closed-state branch below: without one, Livewire's
                        morph can reuse this branch's DOM node in place of the bare action button rendered
                        when there's no open shift (and vice versa on the next close), leaving the "new"
                        button's click handler wired to stale Alpine/action state so it silently no-ops. --}}
                        <div wire:key="register-shift-open-{{ $openShift->id }}" class="flex flex-wrap items-center gap-4">
                            <livewire:register-box-summary :register-id="$this->registerId" :key="'register-box-summary-'.$this->registerId" />
                        </div>
                    @else
                        <div wire:key="register-shift-closed-{{ $this->getCurrentRegister()->id }}">
                            {{ $this->openShiftAction }}
                        </div>
                    @endif
                @endif
            </div>

            {{-- Once a shift is open, only the box summary stays on the check-in screen;
            drops, other payments, and closing the box are one click away in here -- a
            start/end-of-night task, not a per-member one. --}}
            @if ($this->getCurrentRegister() && $this->getOpenShift())
                <x-desk-fold class="mt-4" :title="__('Cash box')" :summary="__('Record a drop, take an off-book payment, or close the box')">
                    <div class="flex flex-wrap gap-2">
                        {{ $this->recordDropAction }}
                        {{ $this->recordMiscPaymentAction }}
                        @if ($this->recordCashExchangeAction->isVisible())
                            {{ $this->recordCashExchangeAction }}
                        @endif
                        @if ($this->payInstructorAction->isVisible())
                            {{ $this->payInstructorAction }}
                        @endif
                        @if ($this->correctInstructorPayoutAction->isVisible())
                            {{ $this->correctInstructorPayoutAction }}
                        @endif
                        {{ $this->closeShiftAction }}
                    </div>
                    @if ($this->closeNeedsDropFirst())
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Cash was taken on this box: record a drop before closing it.') }}</p>
                    @endif
                </x-desk-fold>
            @elseif ($this->practiceBox())
                <x-desk-fold class="mt-4" :title="__('Cash box')" :summary="__('Record a drop, take an off-book payment, or close the box')">
                    <div class="flex flex-wrap gap-2">
                        {{ $this->recordPracticeDropAction }}
                        {{ $this->recordPracticeOtherPaymentAction }}
                        {{ $this->closePracticeBoxAction }}
                    </div>
                    @if ($this->practiceCloseNeedsDropFirst())
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Cash was taken on this box: record a drop before closing it.') }}</p>
                    @endif
                </x-desk-fold>
            @endif
        </x-filament::section>
    @endif

    {{-- Tonight's instructor payout, for whoever pays the instructor (paying is "Pay
    instructor" in the Cash box above). Its own polling component, like the box summary. --}}
    @if (\App\Models\MembershipSetting::current()->instructor_payouts_enabled
        && app(\App\Services\InstructorPayoutService::class)->currentEventsQuery()->exists())
        <x-filament::section>
            <livewire:instructor-payout-summary key="instructor-payout-summary" />
        </x-filament::section>
    @endif

    {{ $this->form }}

    @php
        $member = $this->getSelectedMember();
        $event = $this->getSelectedEvent();
        $strip = $this->statusStrip();
    @endphp

    {{-- The one thing a volunteer has to read. Colour and headline carry the
    decision; the raw flags stay underneath as supporting detail. Pre-event
    it mirrors AdmissionPolicy's own priority order; once an event is picked
    it relabels the real AdmissionDecision. See CheckIn::statusStrip(). --}}
    @if ($strip)
        @php
            // Filament's semantic palette CSS vars (with hex fallbacks) --
            // the Tailwind colour utilities (text-danger-600, bg-*-50, ...)
            // aren't in this build's compiled CSS, so colour is set inline.
            // This -600 shade is for the border and tint only; the headline
            // text uses the .desk-text-* classes above.
            $toneColor = [
                'go' => 'var(--success-600, #16a34a)',
                'check' => 'var(--warning-600, #d97706)',
                'stop' => 'var(--danger-600, #dc2626)',
            ][$strip['tone']];
        @endphp
        {{-- wire:key keyed on the member/event/verdict: without it, morphdom
        drifts this bare conditional <div> against the neighbouring conditional
        sections when the Member select changes, and the strip keeps showing the
        previous member's verdict until some other action forces a full render. --}}
        <div
            wire:key="status-strip-{{ $member?->id }}-{{ $event?->id }}-{{ $strip['tone'] }}"
            role="status"
            class="rounded-xl px-5 py-4"
            style="border-left: 5px solid {{ $toneColor }}; background-color: color-mix(in srgb, {{ $toneColor }} 10%, transparent);"
        >
            {{-- A shape per verdict, so it reads at a glance without telling
            the colours apart. Decorative: the headline says it in words. --}}
            <p class="desk-text-{{ $strip['tone'] }} text-base" style="display: flex; align-items: center; gap: .5rem; font-weight: 600;">
                <x-filament::icon aria-hidden="true" :icon="['go' => 'heroicon-m-check-circle', 'check' => 'heroicon-m-exclamation-triangle', 'stop' => 'heroicon-m-no-symbol'][$strip['tone']]" />
                {{ $strip['headline'] }}
            </p>
            @if ($strip['detail'])
                <p class="mt-1 text-sm" style="opacity: .75;">{{ $strip['detail'] }}</p>
            @endif
            @if (filled($strip['flags']))
                <ul class="mt-2 space-y-0.5 text-sm" style="opacity: .75;">
                    @foreach ($strip['flags'] as $flag)
                        <li>{{ $flag }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    {{-- Member-only: name, the sign-up prompts that block admission until
    they're done (these stay inline, never folded), and -- folded away --
    the standalone subscription / day-pass sale. Everything here derives
    from the member alone; the per-event outcome is handled below once an
    event is picked. See docs/BLUEPRINT.md "Check-in desk flow". --}}
    @if ($member)
        <x-filament::section>
            <p class="font-medium">{{ $member->displayName() }}</p>
            <p class="text-sm text-gray-500">{{ $member->category->name }}</p>

            {{-- Written by a Manager+ for Door to read. Never the member's
            own `notes` or `hospitality_note`, which are Manager+ only. --}}
            @if ($deskNote = $member->currentDeskNote())
                <p wire:key="desk-note-{{ $member->id }}" role="status" class="mt-2 text-sm">
                    <span class="font-medium">{{ __('Desk note') }}:</span> {{ $deskNote }}
                </p>
            @endif

            {{-- At an auction event: the number on their bidder sign. --}}
            @if ($bidderNumber = $this->getBidderNumber())
                <p wire:key="bidder-number-{{ $member->id }}" role="status" class="mt-2 text-lg font-semibold">
                    {{ __('Bidder #:number', ['number' => $bidderNumber]) }}
                </p>
            @endif

            {{-- Manager+, or Door once the club turns each on at Feature Flags. --}}
            @if ($this->renameUsernameAction->isVisible() || $this->changePreferredNameAction->isVisible())
                <div class="mt-2 flex flex-wrap gap-2">
                    @if ($this->renameUsernameAction->isVisible())
                        {{ $this->renameUsernameAction }}
                    @endif

                    @if ($this->changePreferredNameAction->isVisible())
                        {{ $this->changePreferredNameAction }}
                    @endif
                </div>
            @endif

            {{-- Door+, once the club turns on kiosk check-in at Feature Flags. --}}
            @if ($this->kioskQrCodeAction->isVisible())
                <div class="mt-2 flex flex-wrap gap-2">
                    {{ $this->kioskQrCodeAction }}

                    @if ($this->emailKioskQrCodeAction->isVisible())
                        {{ $this->emailKioskQrCodeAction }}
                    @endif

                    @if ($this->showKioskQrCodeAction->isVisible())
                        {{ $this->showKioskQrCodeAction }}
                    @endif
                </div>
            @endif

            {{-- Door+, once the club turns on private room rentals at Feature Flags. --}}
            @if ($this->bookPrivateRentalAction->isVisible())
                <div class="mt-2 flex flex-wrap gap-2">
                    {{ $this->bookPrivateRentalAction }}
                </div>

                @php
                    $upcomingRentals = $this->upcomingPrivateRentals();
                @endphp
                @if ($upcomingRentals->isNotEmpty())
                    <p class="mt-4 text-sm font-medium">{{ __('Upcoming private rentals') }}</p>
                    <ul class="mt-2 space-y-0.5 text-sm">
                        @foreach ($upcomingRentals as $rental)
                            <li wire:key="private-rental-{{ $rental->id }}" class="flex flex-wrap items-center gap-2">
                                <span>{{ __(':room, :from–:to, :count people, :total', [
                                    'room' => $rental->room->name,
                                    'from' => $rental->starts_at->isoFormat('llll'),
                                    'to' => $rental->ends_at->isoFormat('LT'),
                                    'count' => $rental->headcount,
                                    'total' => \App\Models\MembershipSetting::formatMoney((float) $rental->total),
                                ]) }}@if ((float) $rental->payments_sum_amount > 0) · {{ __('Paid') }}@endif</span>
                                {{-- A hidden action rendered with {{ }} still draws as a disabled button. --}}
                                @foreach (['collectPrivateRentalPayment', 'changePrivateRental', 'cancelPrivateRental', 'refundPrivateRental'] as $rentalActionName)
                                    @php
                                        $rentalAction = ($this->{$rentalActionName.'Action'})(['rental' => $rental->id]);
                                    @endphp
                                    @if ($rentalAction->isVisible())
                                        {{ $rentalAction }}
                                    @endif
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endif

            @if (app(\App\Services\AdmissionPolicy::class)->needsCapture($member))
                <p class="mt-4 font-medium">{{ __('Prospective — complete sign-up to promote to Irregular.') }}</p>
                <div class="mt-2">
                    {{ $this->saveAndPromoteAction }}
                </div>
            @endif

            {{-- Independent of the Prospective capture block above -- both can
            show at once if a member somehow has both gaps. --}}
            @if (app(\App\Services\AdmissionPolicy::class)->needsPaperworkCapture($member))
                <p class="mt-4 font-medium">{{ __('Missing paperwork — record their details from the new paperwork before check-in.') }}</p>
                <div class="mt-2">
                    {{ $this->confirmPaperworkAction }}
                </div>
            @endif

            {{-- A gating waiver (e.g. Pool Waiver) is missing/expired: the
            add-on is dropped from pricing entirely, so staff need to know why
            and that the member must not be admitted to it. If they sign it
            now, staff record it here and the add-on returns to pricing. --}}
            @foreach ($this->getGatedAddOnWarnings() as $gatedWarning)
                <p class="mt-4 desk-text-stop">{{ $gatedWarning }}</p>
            @endforeach
            {{-- A hidden action rendered with {{ }} still shows as a disabled
            button, which reads as broken -- so every conditional action on
            this page is wrapped in isVisible(). --}}
            @if ($this->recordGatedPaperworkAction->isVisible())
                <div class="mt-2">
                    {{ $this->recordGatedPaperworkAction }}
                </div>
            @endif

            @php
                $subscriptionEligible = $member->isSubscriptionEligible();
                $canBuyDayPass = $this->purchaseAddOnDayPassAction->isVisible();
            @endphp

            {{-- Out in the open, not inside the fold below: staff shouldn't
            have to open it to learn there's no subscription to sell. --}}
            @unless ($subscriptionEligible)
                @php
                    $attendedCount = $member->eligibilityAttendanceCount();
                    $subscriptionThreshold = \App\Models\MembershipSetting::current()->subscription_eligibility_threshold;
                    $windowMonths = \App\Models\MembershipSetting::current()->subscription_eligibility_window_months;
                @endphp
                <p class="mt-4 text-sm text-gray-500">
                    @if ($windowMonths)
                        {{ __('Not yet subscription-eligible (:attended/:threshold events attended in the last :months months)', ['attended' => $attendedCount, 'threshold' => $subscriptionThreshold, 'months' => $windowMonths]) }}
                    @else
                        {{ __('Not yet subscription-eligible (:attended/:threshold events attended)', ['attended' => $attendedCount, 'threshold' => $subscriptionThreshold]) }}
                    @endif
                </p>
            @endunless

            {{-- A day pass for a waiver-gated add-on (Pool) isn't offered
            until the signature is on file -- say so, rather than just showing
            nothing where the button would be. --}}
            @foreach ($this->getDayPassPaperworkNotes() as $note)
                <p class="mt-2 text-sm" style="opacity: .7;">{{ $note }}</p>
            @endforeach

            {{-- Folded: standalone transactions, not part of a normal check-in.
            Buying a subscription or day pass here doesn't require an event to
            be selected. Left out entirely when there's nothing to sell. --}}
            @if ($subscriptionEligible || $canBuyDayPass)
                <x-desk-fold class="mt-4" :title="__('Sell a subscription or day pass')" :summary="__('Standalone — no event or check-in needed')">
                    @if ($subscriptionEligible)
                        <div>
                            {{ $this->purchaseSubscriptionAction }}
                        </div>
                    @endif

                    {{-- Unlike Buy Subscription above, not gated by isSubscriptionEligible() --
                    a one-time add-on day pass is revenue, not a membership perk. --}}
                    @if ($canBuyDayPass)
                        <div>
                            {{ $this->purchaseAddOnDayPassAction }}
                        </div>
                    @endif
                </x-desk-fold>
            @endif
        </x-filament::section>
    @endif

    @if ($member && $event)
        @php
            $attendance = $this->getExistingAttendance();
            $decision = $this->getDecision();
        @endphp

        @if ($attendance && $attendance->checked_in_at)
            <x-filament::section>
                @if ($attendance->departed_at)
                    <p class="font-medium desk-text-check">
                        {{ __('Checked in at :time — paid :amount.', ['time' => $attendance->checked_in_at->isoFormat('LT'), 'amount' => \App\Models\MembershipSetting::formatMoney($attendance->amount_paid)]) }}
                        {{ __('Marked departed at :time.', ['time' => $attendance->departed_at->isoFormat('LT')]) }}
                        @if ($attendance->isDeskRefunded())
                            {{ __('Refunded at the desk.') }}
                        @endif
                    </p>

                    @if ($this->markAsReturnedAction->isVisible())
                        <div class="mt-4">
                            {{ $this->markAsReturnedAction }}
                        </div>
                    @endif
                @else
                    <p class="font-medium desk-text-go">
                        {{ __('Checked in at :time — paid :amount', ['time' => $attendance->checked_in_at->isoFormat('LT'), 'amount' => \App\Models\MembershipSetting::formatMoney($attendance->amount_paid)]) }}
                    </p>

                    {{-- Nothing at all when guests are switched off (Feature Flags);
                    otherwise a note naming whatever is stopping them. --}}
                    @if ($member->canSponsorGuests() && ! $member->hasVisitsToSponsorGuests($attendance))
                        <p class="mt-2 text-sm text-gray-500">{{ __('Cannot bring a guest yet — needs :min visits before tonight (has :count).', ['min' => \App\Models\MembershipSetting::current()->min_visits_before_guests, 'count' => $member->visitsBefore($attendance)]) }}</p>
                    @elseif ($member->canSponsorGuests() && ! $member->hasGuestAllowanceLeft($attendance))
                        <p class="mt-2 text-sm text-gray-500">{{ __('Guest limit reached — :max per member per night.', ['max' => \App\Models\MembershipSetting::current()->max_guests_per_night]) }}</p>
                    @elseif ($member->canSponsorGuests())
                        <div class="mt-4">
                            {{ $this->registerGuestAction }}
                        </div>
                    @elseif (\App\Models\MembershipSetting::current()->guests_enabled)
                        <p class="mt-2 text-sm text-gray-500">{{ __('On probation — cannot bring a guest yet.') }}</p>
                    @endif
                @endif

                {{-- Door+ behind desk_refunds_enabled, only while DeskRefundService allows it. --}}
                @if ($this->refundVisitAction->isVisible())
                    <div class="mt-4">
                        {{ $this->refundVisitAction }}
                    </div>
                @endif

                {{-- Door+, only while PaymentMethodCorrectionService allows it. --}}
                @if ($this->correctPaymentMethodAction->isVisible())
                    <div class="mt-4">
                        {{ $this->correctPaymentMethodAction }}
                    </div>
                @endif

                {{-- Manager+ only, and only while EntryCorrectionService allows it. --}}
                @if ($this->convertEntryToSubscriptionAction->isVisible())
                    <div class="mt-4">
                        {{ $this->convertEntryToSubscriptionAction }}
                    </div>
                @endif
            </x-filament::section>
        @elseif ($attendance)
            <x-filament::section>
                <p class="font-medium">{{ __('Prepaid — not yet arrived. Paid :amount.', ['amount' => \App\Models\MembershipSetting::formatMoney($attendance->amount_paid)]) }}</p>

                @if ($decision?->blocksCheckIn())
                    {{-- The status line above already says "Do not admit"; markArrived
                    is withheld so a blocked prepay can't be waved through. --}}
                @else
                    <div class="mt-4">
                        {{ $this->markArrivedAction }}
                    </div>
                @endif
            </x-filament::section>
        @elseif ($decision && ! $decision->blocksCheckIn() && $decision->outcome !== \App\Enums\AdmissionOutcome::Capture)
            {{-- A blocked member or one needing sign-up is fully covered by the
            status line and the member-only prompts above -- no section here. --}}
            <x-filament::section>
                @php
                    $hasRoom = app(\App\Services\CapacityService::class)->hasRoom($event->event_date);
                @endphp

                {{-- Folded: adjustments to what's owed. Closed by default so a
                normal walk-in is just Due + Check in. The Due line below stays
                outside the fold and reacts live to anything changed in here. --}}
                <x-desk-fold :title="__('Payment options')" :summary="__('Cover tonight — subscription, add-ons, discount, voucher, comp')">
                    {{ $this->pricingForm }}
                </x-desk-fold>

                {{-- role="status" (implicit aria-live="polite" + aria-atomic) so this
                announces itself to screen readers as pricingForm() selections
                change it, without staff needing to re-navigate to it after every toggle. --}}
                {{-- No figure until a tier is picked on a tiered event, so
                there's no "door price" on screen to wave someone through at. --}}
                <p role="status" class="mt-3 text-xl font-bold">
                    @if ($this->needsPriceBand())
                        {{ __('Due: pick a price tier first') }}
                    @else
                        {{ __('Due: :amount', ['amount' => \App\Models\MembershipSetting::formatMoney($this->getLiveDueTotal())]) }}
                    @endif
                </p>

                @unless ($event->subscriptions_apply)
                    <p class="mt-1">{{ __('Subscriptions don\'t cover this event: subscribers pay full price.') }}</p>
                @endunless

                @if ($rentalSpotsLine = $this->selectedEventRentalSpotsLine())
                    <p role="status" class="mt-1">{{ $rentalSpotsLine }}</p>
                @endif

                @if ($this->isCheckInClosed())
                    <p class="mt-2 desk-text-stop">
                        {{ __('Check-in closed at :time — no new check-ins for this event.', ['time' => $event->checkin_closes_at->isoFormat('LT')]) }}
                    </p>
                @elseif ($hasRoom)
                    @if ($this->isCheckInOpenForFirstVisit())
                        <p class="mt-2">
                            {{ __('Check-in closed at :time, but this is their first visit, so they can still be checked in.', ['time' => $event->checkin_closes_at->isoFormat('LT')]) }}
                        </p>
                    @endif
                    <div class="mt-4">
                        {{ $this->checkInAction }}
                    </div>
                @else
                    <p class="mt-2 desk-text-stop">
                        {{ __('At capacity (:occupancy/:capacity) — no new walk-in check-ins until someone leaves.', ['occupancy' => $this->getOccupancy(), 'capacity' => $this->getCapacity()]) }}
                    </p>
                @endif
            </x-filament::section>
        @endif
    @endif

    @if ($event)
        {{ $this->getTable() }}

        {{-- Isolated component, not a wire:poll section here -- see the comment above the
        register-box section for why sharing this page's own Livewire scope with a poll
        breaks action clicks. --}}
        <livewire:checked-in-roster :event-id="$event->id" :key="'checked-in-roster-'.$event->id" />
    @endif
</x-filament-panels::page>
