@extends('panel.layouts.panel')
@section('title', __('appraisal::intake.'.($staff ? 'staff_title' : 'title')))
@section('content')
<x-ui.page :title="__('appraisal::intake.'.($staff ? 'staff_title' : 'title'))">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.create')">{{ __('appraisal::intake.new_request') }}</x-ui.button></x-slot:actions>
    @include('appraisal::intake.notices')
    <form method="GET" action="{{ route('appraisal.intake.index') }}" class="ui-form-toolbar">
        <x-ui.input name="q" :label="__('appraisal::intake.search')" :value="$q" :old-input="false" maxlength="100" :latin="true" />
        <x-ui.select name="step" :label="__('appraisal::intake.current_step')">
            <option value="">{{ __('appraisal::intake.all_steps') }}</option>
            @foreach($steps as $code)<option value="{{ $code }}" @selected($stepFilter === $code)>{{ \Cheft\Appraisal\Review\ReviewPresenter::label('steps', $code) }}</option>@endforeach
        </x-ui.select>
        @if($staff)<input type="hidden" name="mine" value="0"><x-ui.checkbox name="mine" id="own-requests" :label="__('appraisal::intake.only_mine')" :checked="$ownOnly" />@endif
        <x-ui.button type="submit" variant="secondary">{{ __('appraisal::intake.filter') }}</x-ui.button>
    </form>
    @forelse($records as $record)
        <x-ui.record-row>
            <x-slot:actions>@include('appraisal::intake.delete')</x-slot:actions>
            <a href="{{ route('appraisal.intake.show', ['case'=>$record['id']]) }}"><bdi dir="ltr">{{ $record['tracking'] }}</bdi> — {{ $record['title'] ?: __('appraisal::intake.draft_title') }}</a>
            <p>{{ $record['category_name'] }} @if($record['stage']) · {{ $record['stage']['label'] }} @endif</p>
            @if($record['stage'])
                <p>{{ __('appraisal::intake.waiting_party') }}: {{ __('appraisal::intake.waiting_parties.'.$record['stage']['waiting_party']) }} · {{ __('appraisal::intake.followup') }}: {{ $record['stage']['followup_label'] ?: __('appraisal::intake.unspecified') }}</p>
                <p>{{ __('appraisal::intake.lifecycles.'.$record['stage']['lifecycle']) }} @if($record['stage']['entered_at']) · <time datetime="{{ $record['stage']['entered_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($record['stage']['entered_at'])) }}</time>@endif</p>
            @else
                <p>{{ $record['lifecycle'] === 'closed' ? __('appraisal::intake.closures.'.$record['closure_reason']) : __('appraisal::intake.steps.'.($record['payment_required'] ? 'request.fee_due' : 'request.draft')) }}</p>
            @endif
        </x-ui.record-row>
    @empty
        <p>{{ __('appraisal::intake.empty') }}</p>
    @endforelse
    <x-ui.pagination :paginator="$records" />
</x-ui.page>
@endsection
