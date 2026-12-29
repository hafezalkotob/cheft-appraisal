@php($financial = $record['operations']['charges'] ?? ['items'=>[], 'reviews'=>[]])
@if($financial['items'] !== [] || $financial['reviews'] !== [])
<x-ui.section :title="__('appraisal::payments-next.title')">
    @foreach($financial['items'] as $charge)
        <x-ui.record-row>
            <div><h3 class="ui-detail-heading">{{ __('appraisal::payments-next.types.'.$charge['type']) }}</h3><p><bdi>{{ number_format($charge['amount_rial']) }}</bdi> {{ __('appraisal::payments-next.rial') }} — {{ __('appraisal::payments-next.charge_states.'.$charge['state']) }}</p>
            @if($charge['reconciliation'] === 'refund_pending')<p role="status">{{ __('appraisal::payments-next.refund_pending') }}</p>@endif</div>
            <div class="ui-form-actions">@if($charge['pay_url'])<x-ui.button :href="$charge['pay_url']">{{ __('appraisal::payments-next.pay') }}</x-ui.button>@endif @if($charge['result_url'])<x-ui.button :href="$charge['result_url']" variant="secondary">{{ __('appraisal::payments-next.result') }}</x-ui.button>@endif</div>
        </x-ui.record-row>
    @endforeach
    @foreach($financial['reviews'] as $review)
        <section class="ui-detail-card" aria-labelledby="financial-review-{{ $review['run_id'] }}">
            <h3 class="ui-detail-heading" id="financial-review-{{ $review['run_id'] }}">{{ __('appraisal::payments-next.review') }} #<bdi>{{ $review['order_id'] }}</bdi></h3>
            <p>{{ __('appraisal::payments-next.reasons.'.$review['reason']) }}</p>
            @if($review['disposition'])<p role="status">{{ __('appraisal::payments-next.dispositions.'.$review['disposition']) }}</p>@endif
            @if($review['disposition'] === 'refund_required')<p>{{ __('appraisal::payments-next.refund_pending') }}</p>@endif
            @if($review['payment_status'])<p>{{ __('appraisal::payments-next.order_statuses.'.$review['payment_status']) }}</p>@endif
            @if($review['can_resolve'])
                @php($context = 'financial:'.$review['order_id'])
                @php($recover = old('_financial_context') === $context)
                <form method="POST" action="{{ route('appraisal.operations.financial.review', ['case'=>$record['id'], 'order'=>$review['order_id']]) }}" class="ui-form-stack">@csrf
                    <input type="hidden" name="_financial_context" value="{{ $context }}">
                    <input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $review['run_version']) : $review['run_version'] }}">
                    <input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
                    <x-ui.select name="disposition" :id="'financial-disposition-'.$review['order_id']" :label="__('appraisal::payments-next.disposition')" required>
                        @foreach(['refund_required','no_refund','service_unavailable','duplicate_acknowledged'] as $value)<option value="{{ $value }}" @selected($recover && old('disposition') === $value)>{{ __('appraisal::payments-next.dispositions.'.$value) }}</option>@endforeach
                    </x-ui.select>
                    <x-ui.textarea name="reason" :id="'financial-reason-'.$review['order_id']" :label="__('appraisal::payments-next.reason')" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="8000" required />
                    <p>{{ __('appraisal::payments-next.review_explanation') }}</p><x-ui.button type="submit">{{ __('appraisal::payments-next.save_review') }}</x-ui.button>
                </form>
            @endif
        </section>
    @endforeach
</x-ui.section>
@endif
