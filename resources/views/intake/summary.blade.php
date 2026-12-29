<x-ui.section :title="__('appraisal::intake.current_step')">
    @if($record['stage'])
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.current_step') }}</dt><dd>{{ $record['stage']['label'] }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.current_phase') }}</dt><dd>{{ \Cheft\Appraisal\Review\ReviewPresenter::label('phases', $record['stage']['phase']) }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.lifecycle') }}</dt><dd>{{ __('appraisal::intake.lifecycles.'.$record['stage']['lifecycle']) }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.waiting_party') }}</dt><dd>{{ __('appraisal::intake.waiting_parties.'.$record['stage']['waiting_party']) }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.assignee') }}</dt><dd>{{ $record['stage']['assigned_label'] ?: __('appraisal::intake.unspecified') }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.followup') }}</dt><dd>{{ $record['stage']['followup_label'] ?: __('appraisal::intake.unspecified') }}</dd></div>
            @if($record['stage']['entered_at'])<div class="ui-detail-item"><dt>{{ __('appraisal::intake.waiting_since') }}</dt><dd><time datetime="{{ $record['stage']['entered_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($record['stage']['entered_at'])) }}</time></dd></div>@endif
        </dl>
        @if($record['stage']['blocked'])<p role="status">{{ __('appraisal::intake.blocked_notice') }}</p>@endif
    @else
        <p>{{ $record['lifecycle'] === 'closed' ? __('appraisal::intake.closures.'.$record['closure_reason']) : __('appraisal::intake.steps.'.($record['payment_required'] ? 'request.fee_due' : 'request.draft')) }}</p>
    @endif
    @if(!$record['operations_enabled'] && !$record['editable'] && !$record['can_submit'] && $record['actions'] === [] && !$record['can_ticket'])<p>{{ __('appraisal::intake.no_action') }}</p>@endif
</x-ui.section>
@if($record['identity'])
    <x-ui.section :title="__('appraisal::intake.identity')" :collapsible="true">
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.applicant') }}</dt><dd>{{ $record['identity']['name'] }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::intake.mobile') }}</dt><dd><bdi dir="ltr">{{ $record['identity']['mobile'] }}</bdi></dd></div>
        </dl>
    </x-ui.section>
@endif
