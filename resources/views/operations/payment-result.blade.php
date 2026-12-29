@extends('panel.layouts.panel')
@section('title', __('appraisal::payments-next.result'))
@section('content')
<x-ui.page :title="__('appraisal::payments-next.result')">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.show', $payment['case_id'])" variant="secondary">{{ __('appraisal::payments-next.back') }}</x-ui.button></x-slot:actions>
    <x-ui.section :title="__('appraisal::payments-next.result')">
        <x-ui.alert :type="$payment['order_status'] === 'paid' ? 'success' : (in_array($payment['order_status'], ['failed','cancelled'], true) ? 'error' : 'warning')">{{ __('appraisal::payments-next.order_statuses.'.$payment['order_status']) }}</x-ui.alert>
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.order') }}</dt><dd><bdi dir="ltr">{{ $payment['order_number'] }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.case') }}</dt><dd><bdi dir="ltr">{{ $payment['tracking'] }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.amount') }}</dt><dd><bdi>{{ number_format($payment['amount_rial']) }}</bdi> {{ __('appraisal::payments-next.rial') }}</dd></div>
            @if($payment['paid_at'])<div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.paid_at') }}</dt><dd>{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($payment['paid_at'])) }}</dd></div>@endif
        </dl>
        @if($payment['order_status'] === 'paid' && $payment['reconciliation'] !== 'settled')<p role="status">{{ __('appraisal::payments-next.review_hint') }}</p>@endif
        <div class="ui-form-actions">
            @if($payment['check_url'])<form method="POST" action="{{ $payment['check_url'] }}">@csrf<x-ui.button type="submit">{{ __('appraisal::payments-next.check') }}</x-ui.button></form>@endif
            @if($payment['continue_url'])<x-ui.button :href="$payment['continue_url']" variant="secondary">{{ __('appraisal::payments-next.continue') }}</x-ui.button>@endif
            @if($payment['can_pay'] && in_array($payment['order_status'], ['failed','cancelled'], true))<x-ui.button :href="route('appraisal.operations.payment.show', $payment['id'])" variant="secondary">{{ __('appraisal::payments-next.retry') }}</x-ui.button>@endif
        </div>
    </x-ui.section>
</x-ui.page>
@endsection
