@extends($staff ? 'panel.layouts.panel' : 'appraisal::layout')

@section('title', __('appraisal::ui.case_title'))

@section($staff ? 'content' : 'appraisal-content')
    @include('appraisal::common')

    @php
        $report = $case->reports->first();

        $canReviewCase = $staff
            && app(\Cheft\Appraisal\Services\Workflow::class)
                ->canReview(auth()->user(), $case);

        $reviewEditable = $canReviewCase && in_array(
            $case->status,
            ['assigned', 'reviewing'],
            true
        );

        $applicantName = trim(
            ($case->applicant?->first_name ?? '')
            .' '.
            ($case->applicant?->last_name ?? '')
        );
    @endphp

    <div class="ap-module">
        <x-ui.page
            :title="__('appraisal::ui.case_title')"
            :description="$case->declared['title']
                ?? __('appraisal::ui.new_draft')"
        >
            {{-- Case summary --}}
            <section class="ap-card">
                <p>
                    {{ __('appraisal::ui.tracking_code') }}:
                    <bdi dir="ltr">{{ $case->tracking }}</bdi>
                </p>

                <p>
                    {{ __('appraisal::ui.status') }}:

                    @include('appraisal::status-badge', [
                        'status' => $case->status,
                    ])
                </p>

                @if ($staff)
                    <p>
                        {{ __('appraisal::ui.applicant') }}:
                        {{ $applicantName ?: '—' }}

                        ·

                        <bdi dir="ltr">
                            {{ \App\Support\MobileNumber::display($case->applicant?->mobile) }}
                        </bdi>

                        ·

                        {{ __('appraisal::ui.'.(
                            $case->capacity === 'owner'
                                ? 'owner'
                                : 'representative'
                        )) }}
                    </p>

                    <p>
                        {{ __('appraisal::ui.responsible_expert') }}:
                        {{ $case->expert?->name
                            ?: __('appraisal::ui.unassigned') }}
                    </p>
                @endif

                @if ($case->status === 'needs_information')
                    <x-ui.alert>
                        <strong>
                            {{ __('appraisal::ui.required_information') }}
                        </strong>

                        <p>
                            <a href="#ap-case-correspondence">
                                {{ __('appraisal::correspondence.title') }}
                            </a>
                        </p>
                    </x-ui.alert>
                @endif
            </section>

            <div class="ui-row-actions ap-no-print">
                @include('appraisal::trash-button')
            </div>

            {{-- Applicant draft --}}
            @if (! $staff && $case->status === 'draft')
                @php
                    $applicantValues = array_replace(
                        [
                            'owner_first_name' => $case->applicant->first_name
                                ?? auth()->user()?->first_name
                                ?? '',

                            'owner_last_name' => $case->applicant->last_name
                                ?? auth()->user()?->last_name
                                ?? '',

                            'owner_mobile' => $case->applicant->mobile ?? '',

                            'owner_email' => auth()->user()?->email ?? '',

                            'title' => __('appraisal::applicant.untitled'),
                        ],
                        $case->declared ?? []
                    );
                @endphp

                <form
                    method="POST"
                    action="{{ route('appraisal.save', $case) }}"
                    id="ap-case-form"
                >
                    @csrf

                    <section class="ap-card">
                        <x-ui.select
                            id="capacity"
                            name="capacity"
                            :label="__('appraisal::ui.request_capacity')"
                            :hint="__('appraisal::ui.declaration_hint')"
                            required
                        >
                            <option
                                value="owner"
                                @selected(
                                    old('capacity', $case->capacity) === 'owner'
                                )
                            >
                                {{ __('appraisal::ui.owner') }}
                            </option>

                            <option
                                value="representative"
                                @selected(
                                    old('capacity', $case->capacity)
                                        === 'representative'
                                )
                            >
                                {{ __('appraisal::ui.representative') }}
                            </option>
                        </x-ui.select>
                    </section>

                    @include('appraisal::applicant-fields', [
                        'values' => $applicantValues,
                    ])

                    @include('appraisal::images', [
                        'editable' => true,
                    ])

                    <div class="ui-form-actions">
                        <x-ui.button
                            type="submit"
                            variant="secondary"
                            name="action"
                            value="draft"
                            formnovalidate
                        >
                            {{ __('appraisal::ui.save_draft') }}
                        </x-ui.button>

                        <x-ui.button
                            type="submit"
                            name="action"
                            value="submit"
                        >
                            {{ __('appraisal::ui.submit_request') }}
                        </x-ui.button>
                    </div>
                </form>
            @else
                {{-- Submitted information --}}
                @if (! $staff)
                    <p class="ap-corr-help">
                        {{ __('appraisal::correspondence.locked') }}
                    </p>
                @endif

                @include('appraisal::applicant-details')

                @include('appraisal::images', [
                    'editable' => false,
                ])
            @endif

            {{-- Correspondence --}}
            @if ($case->status !== 'draft')
                <div id="ap-case-correspondence">
                    @include('appraisal::correspondence')
                </div>
            @endif

            {{-- Staff controls --}}
            @if ($staff)
                @can('appraisal.manage')
                    @if (in_array(
                        $case->status,
                        [
                            'submitted',
                            'assigned',
                            'reviewing',
                            'needs_information',
                        ],
                        true
                    ))
                        <section class="ap-card">
                            <h2 class="ap-assignment-title">
                                {{ __('appraisal::ui.assign_case') }}
                            </h2>

                            <form
                                method="POST"
                                action="{{ route('panel.appraisal.assign', $case) }}"
                                class="ui-form-inline"
                            >
                                @csrf

                                @php
                                    $selectedExpert = old(
                                        'expert_id',
                                        $case->expert_id
                                    );
                                @endphp

                                <div class="ui-form-inline-field">
                                    <x-ui.select
                                        id="expert-id"
                                        name="expert_id"
                                        :label="__('appraisal::ui.responsible_expert')"
                                        required
                                    >
                                        <option value="">
                                            {{ __('appraisal::ui.select_expert') }}
                                        </option>

                                        @foreach ($experts as $expert)
                                            <option
                                                value="{{ $expert->id }}"
                                                @selected(
                                                    is_scalar($selectedExpert)
                                                    && (string) $selectedExpert
                                                        === (string) $expert->id
                                                )
                                            >
                                                {{ $expert->name
                                                    ?: trim(
                                                        $expert->first_name
                                                        .' '.
                                                        $expert->last_name
                                                    )
                                                    ?: __('users.no_name') }}
                                                — {{ \App\Support\MobileNumber::display($expert->mobile) }}
                                            </option>
                                        @endforeach
                                    </x-ui.select>
                                </div>

                                <div class="ui-form-actions">
                                    <x-ui.button type="submit">
                                        {{ __('appraisal::ui.assign_expert') }}
                                    </x-ui.button>
                                </div>
                            </form>
                        </section>
                    @endif
                @endcan

                <details class="ap-card" open>
                    <summary>
                        {{ __('appraisal::ui.compare_information') }}
                    </summary>

                    @include('appraisal::comparison', [
                        'finalFields' => $case->review ?? [],
                    ])
                </details>

                {{-- Expert report draft --}}
                @if ($reviewEditable)
                    <form
                        method="POST"
                        action="{{ route('panel.appraisal.review', $case) }}"
                        id="ap-review-form"
                    >
                        @csrf

                        <input
                            type="hidden"
                            name="revision"
                            value="{{ $case->revision }}"
                        >

                        <section class="ap-card">
                            <h2>{{ __('appraisal::ui.review_draft') }}</h2>

                            <p>{{ __('appraisal::ui.copy_declaration_hint') }}</p>

                            <div class="ui-form-actions">
                                <x-ui.button
                                    type="button"
                                    variant="secondary"
                                    data-copy-declared="ap-declared-data"
                                >
                                    {{ __('appraisal::ui.copy_declaration') }}
                                </x-ui.button>
                            </div>

                            <script
                                type="application/json"
                                nonce="{{ $cspNonce ?? '' }}"
                                id="ap-declared-data"
                            >{!! json_encode(
                                $case->declared,
                                JSON_HEX_TAG
                                    | JSON_HEX_AMP
                                    | JSON_HEX_APOS
                                    | JSON_HEX_QUOT
                            ) !!}</script>
                        </section>

                        @include('appraisal::fields', [
                            'formId' => 'review',
                            'values' => $case->review ?? [],
                        ])

                        <section class="ap-card">
                            <h2>{{ __('appraisal::ui.review_result') }}</h2>

                            <div class="ui-form-stack">
                                <x-ui.select
                                    id="decision"
                                    name="decision"
                                    :label="__('appraisal::ui.decision')"
                                >
                                    <option value="">
                                        {{ __('appraisal::ui.decision_unset') }}
                                    </option>

                                    <option
                                        value="approved"
                                        @selected(
                                            old('decision', $case->decision)
                                                === 'approved'
                                        )
                                    >
                                        {{ __('appraisal::ui.decision_approved') }}
                                    </option>

                                    <option
                                        value="rejected"
                                        @selected(
                                            old('decision', $case->decision)
                                                === 'rejected'
                                        )
                                    >
                                        {{ __('appraisal::ui.decision_rejected') }}
                                    </option>
                                </x-ui.select>

                                <x-ui.textarea
                                    id="public-note"
                                    name="public_note"
                                    :label="__('appraisal::ui.public_note')"
                                    :value="$case->public_note"
                                    maxlength="10000"
                                    rows="4"
                                />

                                <x-ui.textarea
                                    id="internal-note"
                                    name="internal_note"
                                    :label="__('appraisal::ui.internal_note')"
                                    :value="$case->internal_note"
                                    maxlength="10000"
                                    rows="4"
                                />

                                <div class="ui-form-actions">
                                    <x-ui.button type="submit">
                                        {{ __('appraisal::ui.save_review_draft') }}
                                    </x-ui.button>
                                </div>
                            </div>
                        </section>
                    </form>

                    {{-- Final confirmation --}}
                    <section class="ap-card">
                        <h2>{{ __('appraisal::ui.finalize_with_otp') }}</h2>

                        <p>{{ __('appraisal::ui.signature_hint') }}</p>

                        <form
                            method="POST"
                            action="{{ route('panel.appraisal.signature', $case) }}"
                        >
                            @csrf

                            <div class="ui-form-actions">
                                <x-ui.button
                                    type="submit"
                                    data-requires-saved
                                >
                                    {{ __('appraisal::ui.send_signature_code') }}
                                </x-ui.button>
                            </div>
                        </form>
                    </section>
                @endif
            @endif

            {{-- Final or previous report --}}
            @if ($report)
                <section class="ap-card">
                    <h2>
                        {{ __('appraisal::ui.'.(
                            $case->status === 'finalized'
                                ? 'final_result'
                                : 'previous_final_result'
                        )) }}
                    </h2>

                    <p>
                        {{ __('appraisal::ui.review_result') }}:

                        <strong>
                            {{ \Cheft\Appraisal\Labels::decision(
                                $report->decision
                            ) }}
                        </strong>

                        ·

                        {{ __('appraisal::ui.revision') }}
                        {{ $report->revision }}

                        ·

                        <bdi dir="ltr">
                            {{ app(\App\Support\DatePresenter::class)
                                ->dateTime($report->signed_at) }}
                        </bdi>
                    </p>

                    <p class="ap-pre">{{ $report->public_note }}</p>

                    @unless ($staff)
                        @include('appraisal::comparison', [
                            'finalFields' => $report->fields,
                            'finalLabel' => __(
                                'appraisal::ui.final_report_fields'
                            ),
                        ])
                    @endunless

                    @if ($staff)
                        <p>
                            {{ __('appraisal::ui.expert') }}:
                            {{ $report->expert?->name }}

                            ·

                            {{ __('appraisal::ui.otp_signed') }}
                        </p>

                        <p>
                            {{ __('appraisal::ui.internal_note_label') }}:
                        </p>

                        <p class="ap-pre">{{ $report->internal_note }}</p>

                        @foreach ($case->reports->skip(1) as $previous)
                            <details>
                                <summary>
                                    {{ __('appraisal::ui.previous_report') }}

                                    ·

                                    {{ __('appraisal::ui.revision') }}
                                    {{ $previous->revision }}

                                    ·

                                    <bdi dir="ltr">
                                        {{ app(\App\Support\DatePresenter::class)
                                            ->dateTime($previous->signed_at) }}
                                    </bdi>
                                </summary>

                                <p>
                                    {{ \Cheft\Appraisal\Labels::decision(
                                        $previous->decision
                                    ) }}
                                </p>

                                <p class="ap-pre">{{ $previous->public_note }}</p>

                                @include('appraisal::comparison', [
                                    'finalFields' => $previous->fields,
                                ])

                                <p class="ap-pre">{{ $previous->internal_note }}</p>
                            </details>
                        @endforeach
                    @endif
                </section>
            @endif

            {{-- Applicant response to final report --}}
            @if (
                ! $staff
                && $case->status === 'finalized'
                && $report
                && ! $case->responses->contains('report_id', $report->id)
            )
                <section class="ap-card">
                    <h2>{{ __('appraisal::ui.your_response') }}</h2>

                    <form
                        method="POST"
                        action="{{ route('appraisal.respond', $case) }}"
                        class="ui-form-stack"
                    >
                        @csrf

                        <x-ui.select
                            id="choice"
                            name="choice"
                            :label="__('appraisal::ui.response')"
                            required
                        >
                            @foreach (['accept', 'reconsider', 'question'] as $choice)
                                <option
                                    value="{{ $choice }}"
                                    @selected(
                                        old('choice', 'accept') === $choice
                                    )
                                >
                                    {{ \Cheft\Appraisal\Labels::response($choice) }}
                                </option>
                            @endforeach
                        </x-ui.select>

                        <x-ui.textarea
                            id="comment"
                            name="comment"
                            :label="__('appraisal::ui.comments')"
                            :hint="__('appraisal::ui.acceptance_hint')"
                            :value="old('comment', '')"
                            maxlength="5000"
                            rows="4"
                        />

                        <div class="ui-form-actions">
                            <x-ui.button type="submit">
                                {{ __('appraisal::ui.submit_response') }}
                            </x-ui.button>
                        </div>
                    </form>
                </section>
            @endif

            {{-- Recorded applicant responses --}}
            @if ($case->responses->isNotEmpty())
                <section class="ap-card">
                    <h2>{{ __('appraisal::ui.applicant_responses') }}</h2>

                    @foreach ($case->responses as $response)
                        <p>
                            {{ \Cheft\Appraisal\Labels::response(
                                $response->choice
                            ) }}

                            ·

                            <bdi dir="ltr">
                                {{ app(\App\Support\DatePresenter::class)
                                    ->dateTime($response->created_at) }}
                            </bdi>
                        </p>

                        <p class="ap-pre">{{ $response->comment }}</p>
                    @endforeach
                </section>
            @endif

            {{-- Asset registration --}}
            @if ($staff && $case->status === 'finalized')
                @if ($case->asset)
                    <section class="ap-card">
                        <h2>{{ __('appraisal::ui.registered_asset') }}</h2>

                        <p>
                            {{ __('appraisal::ui.asset_number') }}:
                            <bdi dir="ltr">{{ $case->asset->number }}</bdi>
                        </p>

                        @can('appraisal.assets')
                            <div class="ui-form-actions">
                                <x-ui.button
                                    :href="route('panel.appraisal.asset', $case->asset)"
                                    variant="secondary"
                                >
                                    {{ __('appraisal::ui.view_passport') }}
                                </x-ui.button>
                            </div>
                        @endcan
                    </section>
                @else
                    @can('appraisal.assets')
                        @if ($case->decision === 'approved')
                            <section class="ap-card">
                                <h2>{{ __('appraisal::ui.register_asset') }}</h2>

                                <form
                                    method="POST"
                                    action="{{ route('panel.appraisal.enter-asset', $case) }}"
                                    class="ui-form-stack"
                                >
                                    @csrf

                                    <x-ui.input
                                        id="asset-number"
                                        name="number"
                                        :label="__('appraisal::ui.asset_number')"
                                        :hint="__('appraisal::ui.asset_number_hint')"
                                        maxlength="64"
                                        dir="ltr"
                                        required
                                    />

                                    <x-ui.input
                                        id="location"
                                        name="location"
                                        :label="__('appraisal::ui.storage_location')"
                                        maxlength="255"
                                    />

                                    <x-ui.textarea
                                        id="asset-note"
                                        name="note"
                                        :label="__('appraisal::ui.asset_note')"
                                        maxlength="5000"
                                        rows="4"
                                    />

                                    <x-ui.checkbox
                                        id="asset-agreement"
                                        name="agreement"
                                        :label="__('appraisal::ui.asset_agreement')"
                                        :checked="in_array(
                                            old('agreement'),
                                            [1, '1', true],
                                            true
                                        )"
                                        required
                                    />

                                    <div class="ui-form-actions">
                                        <x-ui.button type="submit">
                                            {{ __('appraisal::ui.register_asset_button') }}
                                        </x-ui.button>
                                    </div>
                                </form>
                            </section>
                        @endif
                    @endcan

                    @can('appraisal.manage')
                        <section class="ap-card">
                            <h2>{{ __('appraisal::ui.reopen_case') }}</h2>

                            <form
                                method="POST"
                                action="{{ route('panel.appraisal.reopen', $case) }}"
                                class="ui-form-stack"
                            >
                                @csrf

                                <x-ui.textarea
                                    id="reason"
                                    name="reason"
                                    :label="__('appraisal::ui.reopen_reason')"
                                    maxlength="2000"
                                    rows="4"
                                    required
                                />

                                <div class="ui-form-actions">
                                    <x-ui.button
                                        type="submit"
                                        variant="secondary"
                                    >
                                        {{ __('appraisal::ui.create_review_revision') }}
                                    </x-ui.button>
                                </div>
                            </form>
                        </section>
                    @endcan
                @endif
            @endif

            {{-- Internal case history --}}
            @if ($staff)
                <details class="ap-card">
                    <summary>{{ __('appraisal::ui.case_history') }}</summary>

                    <ul>
                        @foreach ($case->events as $event)
                            <li>
                                <bdi dir="ltr">
                                    {{ app(\App\Support\DatePresenter::class)
                                        ->dateTime($event->created_at) }}
                                </bdi>

                                — {{ $event->action }}

                                — {{ __('appraisal::ui.actor') }}:

                                {{ $event->actor_id
                                    ?? __('appraisal::ui.applicant') }}

                                @if ($event->details)
                                    <code>
                                        {{ json_encode(
                                            $event->details,
                                            JSON_UNESCAPED_UNICODE
                                        ) }}
                                    </code>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </x-ui.page>
    </div>
@endsection