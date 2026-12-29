@extends('panel.layouts.panel')
@section('title', __('appraisal::review.certificate'))
@section('content')
<x-ui.page :title="__('appraisal::review.certificate')">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.show', ['case'=>$caseId])" variant="secondary">{{ __('appraisal::intake.back') }}</x-ui.button></x-slot:actions>
    <x-ui.section :title="$certificate['title']">
        <p>{{ __('appraisal::review.certificate_intro') }}</p>
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::review.number') }}</dt><dd><bdi>{{ $certificate['number'] }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.category') }}</dt><dd>{{ $certificate['category'] }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::review.authenticity_result') }}</dt><dd>{{ __('appraisal::review.results.'.$certificate['authenticity_result']) }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::review.valuation_rial') }}</dt><dd><bdi>{{ number_format($certificate['valuation_rial']) }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::review.issued_at') }}</dt><dd><time datetime="{{ $certificate['issued_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($certificate['issued_at'])) }}</time></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::review.certificate_state') }}</dt><dd>{{ __('appraisal::review.states.'.$certificate['status']) }}</dd></div>
        </dl>
        @if(!$certificate['current'])<p role="status">{{ __('appraisal::review.not_current') }}</p>@endif
        @if($certificate['public_note'])<p>{{ $certificate['public_note'] }}</p>@endif
    </x-ui.section>
</x-ui.page>
@endsection
