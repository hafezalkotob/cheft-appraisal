@php
    $review = $record['review'] ?? ['enabled'=>false];
@endphp
@if($review['enabled'])
    @if($review['draft'])
        @php
            $draft = $review['draft'];
        @endphp
        <x-ui.section :title="__('appraisal::review.report_title')">
            <p>{{ __('appraisal::review.draft_hint') }}</p>
            @if(!$draft['can_sign'])<p class="field-hint">{{ __('appraisal::review.early_draft_hint') }}</p>@endif
            <form method="POST" action="{{ route('appraisal.review.reports.save', ['case'=>$record['id']]) }}" class="ui-form-stack" novalidate>
                @php
                    $context = 'report:'.$record['id'].':draft';
                    $recover = old('_review_context') === $context;
                @endphp
                @include('appraisal::review.tokens')
                @php
                    $data = $recover ? old() : $draft;
                @endphp
                <input type="hidden" name="form_token" value="{{ $recover ? old('form_token', $draft['form_token']) : $draft['form_token'] }}">
                @if($draft['id'])<input type="hidden" name="report_id" value="{{ $draft['id'] }}"><input type="hidden" name="document_token" value="{{ $recover ? old('document_token', $draft['document_token']) : $draft['document_token'] }}">@endif
                @include('appraisal::definitions.answers', ['snapshot'=>$draft['schema'], 'values'=>$data['answers'] ?? [], 'messages'=>$recover ? $errors->getMessages() : [], 'idPrefix'=>'report-'.$record['id']])
                @include('appraisal::review.result-fields')
                <x-ui.textarea name="public_note" :id="$context.'-public'" :label="__('appraisal::review.public_note')" :hint="__('appraisal::review.public_note_hint')" :value="$data['public_note'] ?? ''" :old-input="false" maxlength="10000" />
                <x-ui.textarea name="internal_note" :id="$context.'-internal'" :label="__('appraisal::review.internal_note')" :value="$data['internal_note'] ?? ''" :old-input="false" maxlength="10000" />
                <x-ui.button type="submit">{{ __('appraisal::intake.save_draft') }}</x-ui.button>
            </form>
            @if($draft['id'] && $draft['can_sign'])
                @include('appraisal::review.signature', ['signContext'=>'report:'.$draft['id'], 'challenge'=>$draft['challenge'],
                    'codeUrl'=>route('appraisal.review.reports.code', ['case'=>$record['id'],'report'=>$draft['id']]),
                    'signUrl'=>route('appraisal.review.reports.sign', ['case'=>$record['id'],'report'=>$draft['id']])])
            @endif
        </x-ui.section>
    @endif
    @if($review['reports'])
        <x-ui.section :title="__('appraisal::review.reports')" :collapsible="true">
            @foreach($review['reports'] as $report)
                <article class="ui-detail-card">
                    <h3 class="ui-detail-heading">{{ __('appraisal::review.round', ['number'=>$report['round']]) }} · {{ __('appraisal::review.states.'.$report['state']) }}</h3>
                    <dl class="ui-detail-list">
                        @foreach(['conclusion','authenticity_result'] as $field)@if($report[$field])<div class="ui-detail-item"><dt>{{ __('appraisal::review.'.$field) }}</dt><dd>{{ __('appraisal::review.results.'.$report[$field]) }}</dd></div>@endif @endforeach
                        @if($report['valuation_rial'] !== null)<div class="ui-detail-item"><dt>{{ __('appraisal::review.valuation_rial') }}</dt><dd><bdi>{{ number_format($report['valuation_rial']) }}</bdi></dd></div>@endif
                        @foreach($report['answers'] as $answer)<div class="ui-detail-item"><dt>{{ $answer['label'] }} @if(filled($answer['unit'] ?? null))({{ $answer['unit'] }})@endif</dt><dd>{{ $answer['value'] }}</dd></div>@endforeach
                    </dl>
                    @if($report['public_note'])<p>{{ $report['public_note'] }}</p>@endif
                    @if($report['internal_note'])<h4>{{ __('appraisal::review.internal_note') }}</h4><p>{{ $report['internal_note'] }}</p>@endif
                    @if($report['signed_at'])<p>{{ __('appraisal::review.signed_at') }} <time datetime="{{ $report['signed_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($report['signed_at'])) }}</time></p>@endif
                </article>
            @endforeach
        </x-ui.section>
    @endif
    @if($review['negative'])
        <x-ui.section :title="__('appraisal::review.negative_title')">
            <p>{{ $review['negative']['reason'] }}</p>
            <p>{{ __('appraisal::review.appeal_until') }} <time datetime="{{ $review['negative']['appeal_until'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($review['negative']['appeal_until'])) }}</time></p>
            <p>{{ __('appraisal::review.negative_hint') }}</p>
        </x-ui.section>
    @endif
    @foreach($review['actions'] as $action)
        @if($action === 'open_commission') @continue @endif
        <x-ui.section :title="__('appraisal::review.actions.'.$action)">
            <form method="POST" action="{{ route('appraisal.review.act', ['case'=>$record['id']]) }}" class="ui-form-stack">
                @php
                    $context = 'review:'.$record['id'].':'.$action;
                    $recover = old('_review_context') === $context;
                @endphp
                @include('appraisal::review.tokens')
                <input type="hidden" name="action" value="{{ $action }}">
                @if($action === 'reassign_technical')
                    <x-ui.select name="assignee_id" :id="$context.'-expert'" :label="__('appraisal::intake.assignee')" required><option value="">{{ __('appraisal::definitions.choose') }}</option>@foreach($review['candidates'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($recover && (int)old('assignee_id') === $candidate['id'])>{{ $candidate['label'] }}</option>@endforeach</x-ui.select>
                    <x-ui.select name="evidence_basis" :id="$context.'-basis'" :label="__('appraisal::review.evidence_basis')" required><option value="new_visit">{{ __('appraisal::review.new_visit') }}</option><option value="existing" @selected($recover && old('evidence_basis') === 'existing')>{{ __('appraisal::review.existing_evidence') }}</option></x-ui.select>
                @endif
                @if($action !== 'finish_appraisal')<x-ui.textarea name="reason" :id="$context.'-reason'" :label="__('appraisal::review.reason')" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="8000" required />@endif
                <x-ui.button type="submit" :variant="$action === 'final_reject' ? 'danger' : 'primary'">{{ __('appraisal::review.actions.'.$action) }}</x-ui.button>
            </form>
        </x-ui.section>
    @endforeach
    @include('appraisal::review.commissions')
    @if($review['certificate'])
        <x-ui.section :title="__('appraisal::review.certificate')">
            <p><bdi>{{ $review['certificate']['number'] }}</bdi></p>
            <p>{{ __('appraisal::review.valuation_rial') }}: <bdi>{{ number_format($review['certificate']['valuation_rial']) }}</bdi></p>
            <x-ui.button :href="$review['certificate']['url']" variant="secondary">{{ __('appraisal::review.view_certificate') }}</x-ui.button>
            @if($record['lifecycle'] !== 'closed')<p class="field-hint">{{ ($record['contracts']['enabled'] ?? false) ? __('appraisal::contracts.next_service_hint') : __('appraisal::review.next_service_hint') }}</p>@endif
        </x-ui.section>
    @endif
@endif
