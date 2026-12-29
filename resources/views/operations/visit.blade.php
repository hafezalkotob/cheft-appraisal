@php($visit = $record['operations']['visit'] ?? null)
@if($visit)
<x-ui.section :title="__('appraisal::visits-next.title')">
    @if($visit['state'])
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.method') }}</dt><dd>{{ __('appraisal::visits-next.methods.'.$visit['method']) }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.state') }}</dt><dd>{{ __('appraisal::visits-next.states.'.($visit['ready_to_schedule'] ? 'ready_to_schedule' : $visit['state'])) }}</dd></div>
            @foreach(['scheduled_at','performed_at'] as $dateField)
                @if($visit[$dateField])<div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.'.$dateField) }}</dt><dd><time datetime="{{ $visit[$dateField] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($visit[$dateField])) }}</time></dd></div>@endif
            @endforeach
        </dl>
        @if($visit['state'] === 'awaiting_receipt' && !$visit['ready_to_schedule'])<p role="status">{{ __('appraisal::visits-next.receipt_hint') }}</p>@endif
        @if($visit['state'] === 'payment_due' && !$visit['ready_to_schedule'])<p role="status">{{ __('appraisal::visits-next.payment_hint') }}</p>@endif
        @if($visit['evidence_note'])<p>{{ $visit['evidence_note'] }}</p>@endif
    @endif
    @if($visit['blocked'])<p role="status">{{ __('appraisal::visits-next.blocked') }}</p>@endif
    @if($visit['report_pending'])<p role="status">{{ __('appraisal::visits-next.report_pending') }}</p>@endif
    @if($visit['quote'])
        <section class="ui-detail-card" aria-labelledby="visit-quote-{{ $visit['quote']['id'] }}">
            <h3 class="ui-detail-heading" id="visit-quote-{{ $visit['quote']['id'] }}">{{ __('appraisal::visits-next.quote_version', ['version'=>$visit['quote']['version_no']]) }}</h3>
            <dl class="ui-detail-list">
                <div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.base_rial') }}</dt><dd><bdi>{{ number_format($visit['quote']['base_rial']) }}</bdi> {{ __('appraisal::visits-next.rial') }}</dd></div>
                @foreach($visit['quote']['adjustments'] as $adjustment)
                    <div class="ui-detail-item"><dt>{{ $adjustment['reason'] }}</dt><dd><bdi>{{ number_format($adjustment['amount_rial']) }}</bdi> {{ __('appraisal::visits-next.rial') }}</dd></div>
                @endforeach
                <div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.total_rial') }}</dt><dd><bdi>{{ number_format($visit['quote']['total_rial']) }}</bdi> {{ __('appraisal::visits-next.rial') }}</dd></div>
                <div class="ui-detail-item"><dt>{{ __('appraisal::visits-next.billing_kind') }}</dt><dd>{{ __('appraisal::visits-next.billing.'.$visit['quote']['billing_kind']) }}</dd></div>
            </dl>
            <h4 class="ui-detail-heading">{{ __('appraisal::visits-next.terms') }}</h4>
            @foreach(preg_split('/\R/u', $visit['quote']['terms']) as $paragraph)<p>{{ $paragraph }}</p>@endforeach
            @if($visit['quote']['accepted_at'])<p>{{ __('appraisal::visits-next.accepted') }} <time datetime="{{ $visit['quote']['accepted_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($visit['quote']['accepted_at'])) }}</time></p>@endif
        </section>
    @endif
    @foreach($visit['actions'] as $action)
        @php($context = 'visit:'.$record['id'].':'.$action)
        @php($recover = old('_visit_context') === $context)
        <form method="POST" action="{{ route('appraisal.operations.visit.act', ['case'=>$record['id']]) }}" class="ui-form-stack">
            @csrf
            <input type="hidden" name="_visit_context" value="{{ $context }}">
            <input type="hidden" name="action" value="{{ $action }}">
            <input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $visit['run_version']) : $visit['run_version'] }}">
            <input type="hidden" name="step_version" value="{{ $recover ? old('step_version', $visit['step_version']) : $visit['step_version'] }}">
            <input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
            @if(in_array($action, ['request_visit','revise_quote'], true))
                <x-ui.textarea name="reason" :id="'visit-reason-'.$action" :label="__('appraisal::visits-next.reason')" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="5000" required />
            @endif
            @if($action === 'offer_quote')
                <h3 class="ui-detail-heading">{{ __('appraisal::visits-next.actions.offer_quote') }}</h3>
                <p>{{ __('appraisal::visits-next.quote_hint') }}</p>
                <x-ui.textarea name="feasibility_note" id="visit-feasibility" :label="__('appraisal::visits-next.feasibility_note')" :value="$recover ? old('feasibility_note', '') : ''" :old-input="false" maxlength="5000" required />
                <x-ui.input type="number" name="base_rial" id="visit-base" :label="__('appraisal::visits-next.base_rial')" :value="$visit['base_rial']" :old-input="false" readonly required />
                <x-ui.select name="billing_kind" id="visit-billing" :label="__('appraisal::visits-next.billing_kind')" required>
                    <option value="payable" @selected(! $recover || old('billing_kind') === 'payable')>{{ __('appraisal::visits-next.billing.payable') }}</option>
                    @if($visit['can_adjust'])<option value="included" @selected($recover && old('billing_kind') === 'included')>{{ __('appraisal::visits-next.billing.included') }}</option>@endif
                </x-ui.select>
                @if($visit['can_adjust'])
                    <x-ui.input type="number" step="1" name="adjustment_rial" id="visit-adjustment" :label="__('appraisal::visits-next.adjustment_rial')" :hint="__('appraisal::visits-next.adjustment_hint')" :value="$recover ? old('adjustment_rial', '') : ''" :old-input="false" />
                    <x-ui.textarea name="adjustment_reason" id="visit-adjustment-reason" :label="__('appraisal::visits-next.adjustment_reason')" :value="$recover ? old('adjustment_reason', '') : ''" :old-input="false" maxlength="5000" />
                @endif
                <x-ui.textarea name="terms" id="visit-terms" :label="__('appraisal::visits-next.terms')" :hint="__('appraisal::visits-next.terms_hint')" :value="$recover ? old('terms', '') : ''" :old-input="false" maxlength="20000" required />
            @endif
            @if($action === 'accept_quote')
                <input type="hidden" name="quote_id" value="{{ $visit['quote']['id'] }}">
                <p>{{ __('appraisal::visits-next.'.($visit['quote']['billing_kind'] === 'included' ? 'accept_included_hint' : 'accept_hint'), ['version'=>$visit['quote']['version_no']]) }}</p>
            @endif
            @if(in_array($action, ['schedule_visit','perform_visit'], true))
                @php($dateName = $action === 'schedule_visit' ? 'scheduled_at' : 'performed_at')
                <x-ui.input type="datetime-local" step="1" :name="$dateName" :id="'visit-'.$dateName" :label="__('appraisal::visits-next.'.$dateName)" :hint="__('appraisal::visits-next.time_hint', ['timezone'=>app(\App\Support\DatePresenter::class)->timezone()])" :value="$recover ? old($dateName, '') : ''" :old-input="false" required />
                @if($action === 'perform_visit')<x-ui.textarea name="evidence_note" id="visit-evidence" :label="__('appraisal::visits-next.evidence_note')" :value="$recover ? old('evidence_note', '') : ''" :old-input="false" maxlength="5000" required />@endif
            @endif
            <div class="ui-form-actions"><x-ui.button type="submit" variant="secondary">{{ __('appraisal::visits-next.actions.'.$action) }}</x-ui.button></div>
        </form>
    @endforeach
</x-ui.section>
@endif
