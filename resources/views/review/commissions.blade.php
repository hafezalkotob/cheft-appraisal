@if(in_array('open_commission', $review['actions'], true))
    <x-ui.section :title="__('appraisal::review.actions.open_commission')" :collapsible="true">
        <form method="POST" action="{{ route('appraisal.review.commissions.create', ['case'=>$record['id']]) }}" class="ui-form-stack">
            @php($context = 'commission:'.$record['id'].':create')
            @php($recover = old('_review_context') === $context)
            @include('appraisal::review.tokens')
            <x-ui.textarea name="reason" :id="$context.'-reason'" :label="__('appraisal::review.reason')" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="8000" required />
            <x-ui.select name="chair_id" :id="$context.'-chair'" :label="__('appraisal::review.chair')" required><option value="">{{ __('appraisal::definitions.choose') }}</option>@foreach($review['chair_candidates'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($recover && (int)old('chair_id') === $candidate['id'])>{{ $candidate['label'] }}</option>@endforeach</x-ui.select>
            <fieldset class="ui-form-stack"><legend>{{ __('appraisal::review.members_hint') }}</legend>
                @foreach($review['candidates'] as $candidate)<x-ui.checkbox name="member_ids[]" :id="$context.'-member-'.$candidate['id']" :value="$candidate['id']" :label="$candidate['label']" :checked="$recover && in_array($candidate['id'], old('member_ids', []))" />@endforeach
            </fieldset>
            <x-ui.button type="submit">{{ __('appraisal::review.actions.open_commission') }}</x-ui.button>
        </form>
    </x-ui.section>
@endif
@foreach($review['commissions'] as $commission)
    <x-ui.section :title="__('appraisal::review.commission_round', ['number'=>$commission['round']])">
        <p>{{ $commission['reason'] }}</p><p>{{ __('appraisal::review.states.'.$commission['state']) }}</p>
        @if($commission['editable'])
            @php($minutes = $commission['minutes'])
            <form method="POST" action="{{ route('appraisal.review.minutes.save', ['case'=>$record['id'], 'commission'=>$commission['id']]) }}" class="ui-form-stack" novalidate>
                @php($context = 'minutes:'.$commission['id'].':draft')
                @php($recover = old('_review_context') === $context)
                @include('appraisal::review.tokens')
                @php($data = $recover ? old() : ($minutes ?? []))
                @if($minutes)<input type="hidden" name="minutes_id" value="{{ $minutes['id'] }}"><input type="hidden" name="document_token" value="{{ $recover ? old('document_token', $minutes['document_token']) : $minutes['document_token'] }}">@endif
                <x-ui.textarea name="body" :id="$context.'-body'" :label="__('appraisal::review.minutes_body')" :value="$data['body'] ?? ''" :old-input="false" maxlength="10000" />
                @include('appraisal::review.result-fields')
                <p>{{ __('appraisal::review.minutes_hint') }}</p>
                @foreach($commission['members'] as $member)
                    @php($index = $loop->index)
                    @php($opinion = $recover ? old('members.'.$index.'.opinion', '') : ($member['opinion'] ?? ''))
                    <input type="hidden" name="members[{{ $index }}][user_id]" value="{{ $member['user_id'] }}">
                    <x-ui.select :name="'members['.$index.'][opinion]'" :id="$context.'-opinion-'.$index" :label="$member['label']"><option value="">{{ __('appraisal::definitions.choose') }}</option>@foreach(['positive','negative','inconclusive','abstain'] as $value)<option value="{{ $value }}" @selected($opinion === $value)>{{ __('appraisal::review.results.'.$value) }}</option>@endforeach</x-ui.select>
                    <x-ui.textarea :name="'members['.$index.'][note]'" :id="$context.'-note-'.$index" :label="__('appraisal::review.member_note')" :value="$recover ? old('members.'.$index.'.note', '') : ($member['note'] ?? '')" :old-input="false" maxlength="8000" />
                @endforeach
                <x-ui.button type="submit">{{ __('appraisal::intake.save_draft') }}</x-ui.button>
            </form>
            @if($minutes)
                @include('appraisal::review.signature', ['signContext'=>'minutes:'.$minutes['id'], 'challenge'=>$minutes['challenge'],
                    'codeUrl'=>route('appraisal.review.minutes.code', ['case'=>$record['id'],'commission'=>$commission['id'],'minutes'=>$minutes['id']]),
                    'signUrl'=>route('appraisal.review.minutes.sign', ['case'=>$record['id'],'commission'=>$commission['id'],'minutes'=>$minutes['id']])])
            @endif
        @else
            @if($commission['minutes'])<p>{{ $commission['minutes']['body'] }}</p>@endif
            <dl class="ui-detail-list">@foreach($commission['members'] as $member)<div class="ui-detail-item"><dt>{{ $member['label'] }}</dt><dd>{{ $member['opinion'] ? __('appraisal::review.results.'.$member['opinion']) : '—' }} @if($member['note']) · {{ $member['note'] }}@endif</dd></div>@endforeach</dl>
        @endif
    </x-ui.section>
@endforeach
