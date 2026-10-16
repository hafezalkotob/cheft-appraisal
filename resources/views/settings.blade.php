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

    @can('settings.sms.view')
        <p><a class="link" href="{{ route('panel.settings.index', ['tab' => 'sms']) }}">{{ __('sms.settings') }}</a></p>
    @endcan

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