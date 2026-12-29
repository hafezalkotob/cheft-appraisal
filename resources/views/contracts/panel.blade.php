@php($contracts = $record['contracts'])
@if($contracts['enabled'])
    @if($contracts['choices'] || $contracts['requests'])
        <x-ui.section :title="__('appraisal::contracts.services')">
            @if($contracts['choices'])<p>{{ __('appraisal::contracts.services_hint') }}</p>@endif
            @foreach($contracts['choices'] as $choice)
                <form method="POST" action="{{ route('appraisal.contracts.services.request', ['case'=>$record['id']]) }}" class="ui-form-stack">
                    @include('appraisal::review.tokens', ['context'=>'service:'.$choice])
                    <input type="hidden" name="type" value="{{ $choice }}">
                    <x-ui.button type="submit" :variant="$choice === 'auction' ? 'primary' : 'secondary'">{{ __('appraisal::contracts.request_'.$choice) }}</x-ui.button>
                </form>
            @endforeach
            @foreach($contracts['requests'] as $service)
                <x-ui.record-row><span>{{ __('appraisal::contracts.types.'.$service['type']) }}</span><x-ui.badge>{{ __('appraisal::contracts.states.'.$service['state']) }}</x-ui.badge></x-ui.record-row>
            @endforeach
        </x-ui.section>
    @endif
    @if($contracts['draft'])
        @include('appraisal::contracts.draft', ['draft'=>$contracts['draft']])
    @endif
    @foreach($contracts['versions'] as $contract)
        @if($contract['offered_at'])
            <section id="contract-version-{{ $contract['id'] }}" aria-labelledby="contract-title-{{ $contract['id'] }}">
                <x-ui.section :title="__('appraisal::contracts.version', ['number'=>$contract['version']])">
                    <h3 id="contract-title-{{ $contract['id'] }}">{{ __('appraisal::contracts.states.'.$contract['state']) }}</h3>
                    <p>{{ __('appraisal::contracts.certificate') }}: {{ $contract['certificate_number'] }}</p>
                    <p>{{ __('appraisal::contracts.applicant') }}: {{ $contract['applicant_name'] }} — {{ __('appraisal::intake.'.$contract['capacity']) }}</p>
                    @if($contract['principal_name'])<p>{{ __('appraisal::contracts.principal_name') }}: {{ $contract['principal_name'] }}</p>@endif
                    <p>{{ __('appraisal::contracts.ravi_signer') }}: {{ $contract['ravi_name'] }}</p>
                    <div class="ui-prose">{!! nl2br(e($contract['body'])) !!}</div>
                    <dl class="ui-detail-list">
                        @foreach($contract['commercial'] as $field=>$value)
                            @if($value !== null && $value !== '')<div class="ui-detail-item"><dt>{{ __('appraisal::contracts.fields.'.$field) }}</dt><dd>{{ $value }}</dd></div>@endif
                        @endforeach
                    </dl>
                    @foreach($contract['signatures'] as $signature)
                        <p>{{ __('appraisal::contracts.signed_'.$signature['party']) }} <time datetime="{{ $signature['signed_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($signature['signed_at'])) }}</time></p>
                    @endforeach
                    @if($contract['ticket_url'])<x-ui.button :href="$contract['ticket_url']" variant="secondary">{{ __('appraisal::contracts.negotiation') }}</x-ui.button><p class="field-hint">{{ __('appraisal::contracts.negotiation_hint') }}</p>@endif
                    @if($contract['can_sign'])
                        <p>{{ __('appraisal::contracts.sign_hint') }}</p>
                        @include('appraisal::review.signature', ['challenge'=>$contract['challenge'], 'signContext'=>'contract:'.$contract['id'], 'signatureHint'=>__('appraisal::contracts.code_hint'),
                            'codeUrl'=>route('appraisal.contracts.code', ['case'=>$record['id'], 'contract'=>$contract['id']]),
                            'signUrl'=>route('appraisal.contracts.sign', ['case'=>$record['id'], 'contract'=>$contract['id']])])
                    @endif
                    @if($contract['can_revise'])
                        <details><summary>{{ __('appraisal::contracts.revise') }}</summary>
                            <p>{{ __('appraisal::contracts.revise_hint') }}</p>
                            <form method="POST" action="{{ route('appraisal.contracts.revise', ['case'=>$record['id'], 'contract'=>$contract['id']]) }}" class="ui-form-stack">
                                @include('appraisal::review.tokens', ['context'=>'contract:revise:'.$contract['id']])
                                <x-ui.textarea name="reason" :id="'contract-reason-'.$contract['id']" :label="__('appraisal::contracts.revision_reason')" required />
                                <x-ui.button type="submit" variant="secondary">{{ __('appraisal::contracts.revise') }}</x-ui.button>
                            </form>
                        </details>
                    @endif
                </x-ui.section>
            </section>
        @endif
    @endforeach
@endif
