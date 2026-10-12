@extends('panel.layouts.panel')

@section('title', __('appraisal::ui.finalize_case_title'))

@section('content')
    @include('appraisal::common', ['staff' => true])

    <div class="ap-module">
        <x-ui.page :title="__('appraisal::ui.finalize_case_title')">
            <x-slot:actions>
                <x-ui.button
                    :href="route('panel.appraisal.show', $case)"
                    variant="secondary"
                >
                    {{ __('appraisal::ui.back_to_case') }}
                </x-ui.button>
            </x-slot:actions>

            <section class="ap-card">
                <p>
                    {{ __('appraisal::ui.tracking_code') }}:
                    <bdi dir="ltr">{{ $case->tracking }}</bdi>
                </p>

                <p>
                    {{ __('appraisal::ui.revision') }}:
                    {{ $case->revision }}

                    ·

                    {{ __('appraisal::ui.decision') }}:
                    <strong>
                        {{ \Cheft\Appraisal\Labels::decision($case->decision) }}
                    </strong>
                </p>
            </section>

            <section class="ap-card">
                <h2>{{ __('appraisal::ui.public_note') }}</h2>
                <p class="ap-pre">{{ $case->public_note ?: '—' }}</p>
            </section>

            <section class="ap-card">
                <h2>{{ __('appraisal::ui.internal_note_label') }}</h2>
                <p class="ap-pre">{{ $case->internal_note ?: '—' }}</p>
            </section>

            @include('appraisal::comparison', [
                'finalFields' => $case->review ?? [],
            ])

            <section class="ap-card">
                <h2>{{ __('appraisal::ui.finalize_with_otp') }}</h2>

                <form
                    method="POST"
                    action="{{ route('panel.appraisal.finalize', $case) }}"
                    class="ui-form-stack"
                >
                    @csrf

                    <input
                        type="hidden"
                        name="challenge"
                        value="{{ $challenge }}"
                    >

                    <x-ui.input
                        id="sign-code"
                        name="code"
                        :label="__('appraisal::ui.signature_code')"
                        :hint="__('appraisal::ui.finalize_report_hint')"
                        :old-input="false"
                        pattern="[0-9۰-۹٠-٩]{6}"
                        minlength="6"
                        maxlength="6"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        dir="ltr"
                        required
                    />

                    <div class="ui-form-actions">
                        <x-ui.button type="submit">
                            {{ __('appraisal::ui.confirm_and_publish') }}
                        </x-ui.button>
                    </div>
                </form>
            </section>
        </x-ui.page>
    </div>
@endsection