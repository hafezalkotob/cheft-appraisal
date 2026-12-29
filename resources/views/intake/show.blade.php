@extends('panel.layouts.panel')
@section('title', $record['tracking'])
@section('content')
<x-ui.page :title="$record['tracking'].' — '.($record['title'] ?: __('appraisal::intake.draft_title'))">
    <x-slot:actions>
        <x-ui.button :href="route('appraisal.intake.index')" variant="secondary">{{ __('appraisal::intake.back') }}</x-ui.button>
        @include('appraisal::intake.delete')
    </x-slot:actions>
    @include('appraisal::intake.notices')
    @include('appraisal::intake.summary')
    @if($record['payment_required'] && $record['operations']['charges']['items'] === [])<p role="status">{{ __('appraisal::intake.payment_pending_notice') }}</p>@endif
    @if($record['editable'])
        @include('appraisal::intake.draft')
    @else
        @include('appraisal::intake.details')
    @endif
    @include('appraisal::intake.actions')
    @include('appraisal::operations.charges')
    @include('appraisal::operations.visit')
    @include('appraisal::operations.custody')
    @include('appraisal::operations.withdrawal')
    @include('appraisal::review.panel')
    @include('appraisal::contracts.panel')
    @include('appraisal::intake.correspondence')
    @include('appraisal::intake.history')
</x-ui.page>
@endsection
