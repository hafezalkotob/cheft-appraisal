@once
    @push('styles')
        <link
            rel="stylesheet"
            href="{{ asset('vendor/cheft-appraisal/appraisal.css') }}"
        >
    @endpush
@endonce

<div class="ap-module">
    <h2>{{ __('appraisal::ui.settings_title') }}</h2>

    <p>{{ __('appraisal::ui.settings_intro') }}</p>

    <form
        method="POST"
        action="{{ route('panel.appraisal.settings') }}"
    >
        @csrf

        <fieldset class="ap-card" @disabled(! $canUpdate)>
            <legend>{{ __('appraisal::ui.settings_images') }}</legend>

            <div class="ui-form-grid">
                <x-ui.input
                    id="appraisal-max-images"
                    name="max_images"
                    type="number"
                    :label="__('appraisal::ui.settings_max_images')"
                    :value="$settings['max_images'] ?? config('appraisal.max_images', 12)"
                    min="1"
                    max="30"
                    step="1"
                    required
                />

                <x-ui.input
                    id="appraisal-max-image-kb"
                    name="max_image_kb"
                    type="number"
                    :label="__('appraisal::ui.settings_max_image_kb')"
                    :value="$settings['max_image_kb'] ?? config('appraisal.max_image_kb', 20480)"
                    min="512"
                    max="51200"
                    step="1"
                    required
                />
            </div>
        </fieldset>

        @foreach (config('appraisal.messages', []) as $event => $variables)
            @php
                $rawMapping = $settings[$event.'_mapping'] ?? '{}';

                $mapping = is_string($rawMapping)
                    ? json_decode($rawMapping, true)
                    : [];

                $mapping = is_array($mapping) ? $mapping : [];

                $provider = old(
                    $event.'_provider',
                    $settings[$event.'_provider'] ?? 'smsir'
                );
            @endphp

            <fieldset class="ap-card" @disabled(! $canUpdate)>
                <legend>
                    {{ __('appraisal::ui.settings_event_'.$event) }}
                </legend>

                <div class="ui-form-grid">
                    <x-ui.select
                        :id="'appraisal-'.$event.'-provider'"
                        :name="$event.'_provider'"
                        :label="__('appraisal::ui.settings_provider')"
                        required
                    >
                        <option
                            value="smsir"
                            @selected($provider === 'smsir')
                        >
                            sms.ir
                        </option>

                        <option
                            value="iranpayamak"
                            @selected($provider === 'iranpayamak')
                        >
                            {{ __('appraisal::ui.settings_iranpayamak') }}
                        </option>
                    </x-ui.select>

                    <x-ui.input
                        :id="'appraisal-'.$event.'-pattern'"
                        :name="$event.'_pattern'"
                        :label="__('appraisal::ui.settings_pattern')"
                        :value="$settings[$event.'_pattern'] ?? ''"
                        maxlength="100"
                        dir="ltr"
                    />

                    @foreach ($variables as $variable)
                        <x-ui.input
                            :id="'appraisal-'.$event.'-'.$variable"
                            :name="$event.'_mapping['.$variable.']'"
                            :label="__('appraisal::ui.settings_variable', [
                                'variable' => $variable,
                            ])"
                            :value="$mapping[$variable] ?? strtoupper($variable)"
                            maxlength="50"
                            pattern="[A-Za-z0-9_]+"
                            dir="ltr"
                            required
                        />
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        @if ($canUpdate)
            <div class="ui-form-actions">
                <x-ui.button type="submit">
                    {{ __('appraisal::ui.settings_save') }}
                </x-ui.button>
            </div>
        @endif
    </form>

    <p>
        {{ __('appraisal::ui.settings_otp_hint', [
            'minutes' => config('appraisal.otp_minutes'),
            'attempts' => config('appraisal.otp_attempts'),
        ]) }}
    </p>
</div>