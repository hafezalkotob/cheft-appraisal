@once
    @push('styles')
        <link
            rel="stylesheet"
            href="{{ asset('vendor/cheft-appraisal/appraisal.css').'?v='.(is_file(public_path('vendor/cheft-appraisal/appraisal.css')) ? filemtime(public_path('vendor/cheft-appraisal/appraisal.css')) : '2') }}"
        >
    @endpush

    @php
        $appraisalJsTranslations = [];

        foreach ([
            'js_save_review_first',
            'image_limit_reached',
            'js_invalid_server_response',
            'js_upload_failed',
            'js_network_error',
            'js_uploading',
            'js_uploaded_count',
            'js_retry_failed_uploads',
            'js_delete_image_confirm',
            'js_operation_failed',
            'js_refresh_gallery',
            'js_image_saved',
            'js_wait_for_upload',
            'set_primary_image',
            'delete_image',
            'move_image_forward',
            'primary_image',
            'js_upload_session_expired',
            'js_upload_forbidden',
            'js_upload_case_missing',
            'js_upload_case_locked',
            'js_upload_request_large',
            'js_upload_rate_limit',
            'js_upload_server_error',
            'js_upload_timeout',
            'js_upload_aborted',
        ] as $key) {
            $appraisalJsTranslations[$key] = __('appraisal::ui.'.$key);
        }
    @endphp

    @push('scripts')
        <script
            type="application/json"
            id="appraisal-translations"
            nonce="{{ $cspNonce ?? '' }}"
        >{!! json_encode(
            $appraisalJsTranslations,
            JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
        ) !!}</script>

        <script
            src="{{ asset('vendor/cheft-appraisal/appraisal.js').'?v='.(is_file(public_path('vendor/cheft-appraisal/appraisal.js')) ? filemtime(public_path('vendor/cheft-appraisal/appraisal.js')) : '2') }}"
            defer
        ></script>
    @endpush
@endonce

<x-ui.flash-message />

@if ($errors->any())
    <x-ui.alert type="error">
        <p>{{ __('appraisal::ui.check_errors') }}</p>

        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </x-ui.alert>
@endif