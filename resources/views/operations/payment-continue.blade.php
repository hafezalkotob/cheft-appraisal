@extends('panel.layouts.panel')
@section('title', __('appraisal::payments-next.continue_title'))
@section('content')
<x-ui.page :title="__('appraisal::payments-next.continue_title')">
    <x-ui.section :title="__('appraisal::payments-next.continue_title')">
        <p>{{ __('appraisal::payments-next.continue_hint') }}</p>
        <div class="ui-form-actions"><x-ui.continue-navigation :destination="$destination">{{ __('appraisal::payments-next.continue') }}</x-ui.continue-navigation><x-ui.button :href="$result_url" variant="secondary">{{ __('appraisal::payments-next.result') }}</x-ui.button></div>
    </x-ui.section>
</x-ui.page>
@endsection
