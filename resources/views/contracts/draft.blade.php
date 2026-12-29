<x-ui.section :title="__('appraisal::contracts.draft')">
    <p>{{ __('appraisal::contracts.draft_hint') }}</p>
    @if($draft['can_edit'])
        @php($draftContext = 'contract:draft:'.($draft['id'] ?? 'new'))
        @php($recoverDraft = old('_review_context') === $draftContext)
        <form method="POST" action="{{ route('appraisal.contracts.save', ['case'=>$record['id']]) }}" class="ui-form-stack">
            @include('appraisal::review.tokens', ['context'=>$draftContext])
            @if($draft['id'])<input type="hidden" name="contract_id" value="{{ $draft['id'] }}"><input type="hidden" name="document_token" value="{{ $recoverDraft ? old('document_token', $draft['document_token']) : $draft['document_token'] }}">@endif
            <x-ui.textarea name="body" id="contract-body" :label="__('appraisal::contracts.body')" rows="16" :old-input="false" :value="$recoverDraft ? old('body', $draft['body']) : $draft['body']" />
            <div class="ui-form-grid">
                @foreach(['reserve_price_rial', 'commission_percent', 'settlement_days', 'duration_days'] as $field)
                    <x-ui.input type="number" :name="'terms['.$field.']'" :id="'contract-'.$field" :label="__('appraisal::contracts.fields.'.$field)" :step="$field === 'commission_percent' ? '0.0001' : '1'" min="0" :old-input="false" :value="$recoverDraft ? old('terms.'.$field, $draft['commercial'][$field] ?? '') : ($draft['commercial'][$field] ?? '')" />
                @endforeach
            </div>
            <x-ui.textarea name="terms[special_terms]" id="contract-special-terms" :label="__('appraisal::contracts.fields.special_terms')" :old-input="false" :value="$recoverDraft ? old('terms.special_terms', $draft['commercial']['special_terms'] ?? '') : ($draft['commercial']['special_terms'] ?? '')" />
            <x-ui.button type="submit">{{ __('appraisal::contracts.save_draft') }}</x-ui.button>
        </form>
    @endif
    @if($draft['verification'])<p role="status">{{ __('appraisal::contracts.capacity_verified') }}</p>@endif
    @if($draft['can_verify'])
        <details @if(! $draft['verification']) open @endif><summary>{{ __('appraisal::contracts.verify_capacity') }}</summary>
            <form method="POST" action="{{ route('appraisal.contracts.capacity', ['case'=>$record['id'], 'contract'=>$draft['id']]) }}" class="ui-form-stack">
                @include('appraisal::review.tokens', ['context'=>'contract:capacity:'.$draft['id']])
                <input type="hidden" name="capacity" value="{{ $draft['capacity'] }}">
                <p>{{ __('appraisal::intake.'.$draft['capacity']) }}</p>
                @if($draft['capacity'] === 'representative')<x-ui.input name="principal_name" id="contract-principal" :label="__('appraisal::contracts.principal_name')" required />@endif
                <x-ui.input name="evidence_reference" id="contract-evidence" :label="__('appraisal::contracts.evidence_reference')" required />
                <x-ui.textarea name="note" id="contract-capacity-note" :label="__('appraisal::contracts.verification_note')" required />
                <x-ui.button type="submit" variant="secondary">{{ __('appraisal::contracts.verify_capacity') }}</x-ui.button>
            </form>
        </details>
    @endif
    @if($draft['can_offer'] && $draft['verification'])
        <form method="POST" action="{{ route('appraisal.contracts.offer', ['case'=>$record['id'], 'contract'=>$draft['id']]) }}" class="ui-form-stack">
            @include('appraisal::review.tokens', ['context'=>'contract:offer:'.$draft['id']])
            <x-ui.select name="ravi_signer_id" id="contract-ravi-signer" :label="__('appraisal::contracts.ravi_signer')" required>
                <option value="">{{ __('appraisal::contracts.select_signer') }}</option>
                @foreach($contracts['signers'] as $signer)<option value="{{ $signer['id'] }}">{{ $signer['name'] }}</option>@endforeach
            </x-ui.select>
            <x-ui.button type="submit">{{ __('appraisal::contracts.offer') }}</x-ui.button>
        </form>
    @endif
</x-ui.section>
