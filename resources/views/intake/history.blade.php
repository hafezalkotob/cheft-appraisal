<x-ui.section :title="__('appraisal::intake.history')" :collapsible="true">
    @forelse($record['decisions'] as $decision)
        <x-ui.record-row>
            <p>{{ __(\Illuminate\Support\Facades\Lang::has('appraisal::operations.decision_types.'.$decision['type']) ? 'appraisal::operations.decision_types.'.$decision['type'] : 'appraisal::intake.decision_types.'.$decision['type']) }} @if($decision['decided_at']) · <time datetime="{{ $decision['decided_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($decision['decided_at'])) }}</time>@endif</p>
            @if(filled($decision['reason']))<p class="ui-detail-content">{{ $decision['reason'] }}</p>@endif
            @if(filled($decision['appeal_until']))<p>{{ __('appraisal::intake.appeal_until') }}: <time datetime="{{ $decision['appeal_until'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($decision['appeal_until'])) }}</time></p>@endif
        </x-ui.record-row>
    @empty<p>{{ __('appraisal::intake.no_history') }}</p>@endforelse
</x-ui.section>
