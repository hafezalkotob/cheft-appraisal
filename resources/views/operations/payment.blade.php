@extends('panel.layouts.panel')
@section('title', __('appraisal::payments-next.title'))
@section('content')
<x-ui.page :title="__('appraisal::payments-next.title')">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.show', $payment['case_id'])" variant="secondary">{{ __('appraisal::payments-next.back') }}</x-ui.button></x-slot:actions>
    @if($errors->any())<x-ui.alert type="error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.section :title="__('appraisal::payments-next.types.'.$payment['type'])">
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.case') }}</dt><dd><bdi dir="ltr">{{ $payment['tracking'] }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.amount') }}</dt><dd><bdi>{{ number_format($payment['amount_rial']) }}</bdi> {{ __('appraisal::payments-next.rial') }}</dd></div>
            <div class="ui-detail-item"><dt>{{ __('appraisal::payments-next.tariff_version') }}</dt><dd><bdi>{{ $payment['tariff_version'] }}</bdi></dd></div>
        </dl>
        @if($payment['type'] === 'appraisal')<p>{{ __('appraisal::payments-next.fee_explanation') }}</p>@endif
        @if($payment['terms'])<h3 class="ui-detail-heading">{{ __('appraisal::payments-next.terms') }}</h3>@foreach(preg_split('/\R/u', $payment['terms']) as $paragraph)<p>{{ $paragraph }}</p>@endforeach @endif
        @if(!$payment['can_pay'])<x-ui.alert type="info">{{ __('appraisal::payments-next.unavailable') }}</x-ui.alert>
        @elseif($gateways === [])<x-ui.alert type="warning">{{ __('appraisal::payments-next.no_gateway') }}</x-ui.alert>
        @else
            <form method="POST" action="{{ route('appraisal.operations.payment.start', $payment['id']) }}" class="ui-form-stack">@csrf
                <x-ui.select name="provider" :label="__('appraisal::payments-next.gateway')" required>
                    @foreach($gateways as $provider=>$label)<option value="{{ $provider }}" @selected(old('provider') === $provider)>{{ $label }}</option>@endforeach
                </x-ui.select>
                <x-ui.button type="submit">{{ __('appraisal::payments-next.pay') }}</x-ui.button>
            </form>
        @endif
    </x-ui.section>
</x-ui.page>
@endsection
