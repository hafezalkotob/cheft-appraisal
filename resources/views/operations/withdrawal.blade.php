@php($withdrawal = $record['operations']['withdrawal'])
@if($withdrawal['available'] && ($withdrawal['can_request'] || $withdrawal['open']))
<x-ui.section :title="__('appraisal::operations.withdrawal')">
    @if($withdrawal['open'])
        <p role="status">{{ __('appraisal::operations.withdrawal_pending') }}</p>
        <p>{{ $withdrawal['open']['reason'] }}</p>
        @if($withdrawal['open']['can_review'])
            <form method="POST" action="{{ route('appraisal.operations.withdrawal.review', ['case'=>$record['id'], 'withdrawal'=>$withdrawal['open']['id']]) }}" class="ui-form-stack">
                @csrf
                <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="run_version" value="{{ $withdrawal['run_version'] }}">
                <x-ui.select name="accept" :label="__('appraisal::operations.decision')" required><option value="0">{{ __('appraisal::operations.decline_withdrawal') }}</option><option value="1">{{ __('appraisal::operations.accept_withdrawal') }}</option></x-ui.select>
                <x-ui.textarea name="reason" :label="__('appraisal::operations.reason')" required />
                <x-ui.textarea name="financial_plan" :label="__('appraisal::operations.financial_plan')" />
                <x-ui.textarea name="custody_plan" :label="__('appraisal::operations.custody_plan')" />
                <p>{{ __('appraisal::operations.disposition_help') }}</p>
                <x-ui.button type="submit">{{ __('appraisal::operations.record_decision') }}</x-ui.button>
            </form>
        @endif
    @elseif($withdrawal['can_request'])
        <details><summary>{{ __('appraisal::operations.request_withdrawal') }}</summary>
            <p>{{ __('appraisal::operations.withdrawal_help') }}</p>
            <form method="POST" action="{{ route('appraisal.operations.withdrawal.request', ['case'=>$record['id']]) }}" class="ui-form-stack">
                @csrf
                <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="run_version" value="{{ $withdrawal['run_version'] }}">
                <x-ui.textarea name="reason" :label="__('appraisal::operations.reason')" required />
                <x-ui.button type="submit" variant="secondary">{{ __('appraisal::operations.request_withdrawal') }}</x-ui.button>
            </form>
        </details>
    @endif
</x-ui.section>
@endif
