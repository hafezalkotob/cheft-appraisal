<fieldset class="ui-form-grid ui-detail-card" data-definition-row>
    <legend>{{ __('appraisal::definitions.form_field') }}</legend>
    <div class="ui-form-wide">
    <x-ui.select :id="'bank-field-'.$index" :name="'fields['.$index.'][field_id]'" :label="__('appraisal::definitions.form_field')" :disabled="!$editable" data-bank-choice>
        <option value="">{{ __('appraisal::definitions.choose') }}</option>
        @foreach($bank as $choice)<option value="{{ $choice->id }}" @selected((string)($row['field_id'] ?? '') === (string)$choice->id)>{{ $choice->label }} · {{ __('appraisal::definitions.types.'.$choice->type) }} @if($choice->unit) · {{ $choice->unit }} @endif</option>@endforeach
    </x-ui.select>
    </div>
    <input type="hidden" name="fields[{{ $index }}][required]" value="0">
    <x-ui.checkbox :id="'required-'.$index" :name="'fields['.$index.'][required]'" :label="__('appraisal::definitions.required')" :checked="!empty($row['required'])" :disabled="!$editable" />
    <x-ui.input :id="'position-'.$index" :name="'fields['.$index.'][position]'" :label="__('appraisal::definitions.position')" type="number" min="0" max="10000" :value="$row['position'] ?? (is_numeric($index) ? $index : 0)" :old-input="false" :disabled="!$editable" />
    <x-ui.section :title="__('appraisal::definitions.additional_help')" :collapsible="true" class="ui-form-wide">
        <x-ui.input :id="'help-'.$index" :name="'fields['.$index.'][help]'" :label="__('appraisal::definitions.help')" :value="$row['help'] ?? ''" :old-input="false" :disabled="!$editable" maxlength="1000" />
        <x-ui.input :id="'placeholder-'.$index" :name="'fields['.$index.'][placeholder]'" :label="__('appraisal::definitions.placeholder')" :value="$row['placeholder'] ?? ''" :old-input="false" :disabled="!$editable" maxlength="200" />
    </x-ui.section>
    @if($editable)
        <input type="hidden" name="fields[{{ $index }}][remove]" value="0" data-definition-removed>
        <div class="ui-form-actions"><x-ui.button type="button" variant="danger" data-definition-remove data-ui-dialog-open="definition-remove-row-dialog">{{ __('appraisal::definitions.remove') }}</x-ui.button></div>
        <noscript><x-ui.checkbox :id="'remove-'.$index" :name="'fields['.$index.'][remove]'" :label="__('appraisal::definitions.remove')" /></noscript>
    @endif
</fieldset>
