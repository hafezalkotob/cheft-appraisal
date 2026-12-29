<p class="field-hint">{{ $signatureHint ?? __('appraisal::review.signature_hint') }}</p>
<form method="POST" action="{{ $codeUrl }}" class="ui-form-stack">
    @include('appraisal::review.tokens', ['context'=>$signContext.':request'])
    <x-ui.button type="submit" variant="secondary">{{ __('appraisal::review.request_code') }}</x-ui.button>
</form>
@if($challenge)
    <form method="POST" action="{{ $signUrl }}" class="ui-form-stack">
        @include('appraisal::review.tokens', ['context'=>$signContext.':confirm'])
        <input type="hidden" name="challenge_id" value="{{ $challenge['id'] }}">
        <p>{{ __('appraisal::review.code_expires') }} <time datetime="{{ $challenge['expires_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($challenge['expires_at'])) }}</time></p>
        <x-ui.input name="code" :id="$signContext.'-otp'" :label="__('appraisal::review.code')" autocomplete="one-time-code" inputmode="numeric" maxlength="6" :old-input="false" required />
        <x-ui.button type="submit">{{ __('appraisal::review.sign_saved') }}</x-ui.button>
    </form>
@endif
