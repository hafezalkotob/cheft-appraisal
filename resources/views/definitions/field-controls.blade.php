<div class="ui-form-stack" data-bank-definition>
<x-ui.input id="bank-label" name="label" :label="__('appraisal::definitions.label')" :value="$data['label'] ?? ''" :old-input="false" :disabled="!$editable" required maxlength="200" />
<x-ui.input id="bank-code" name="code" :label="__('appraisal::definitions.code')" :hint="__('appraisal::definitions.code_hint')" :value="$data['code'] ?? ($field->code ?? '')" :old-input="false" :disabled="!$editable || isset($field)" :latin="true" maxlength="100" />
<x-ui.select id="bank-type" name="type" :label="__('appraisal::definitions.type')" :disabled="!$editable" required data-bank-type>
    @foreach($types as $type)<option value="{{ $type }}" @selected(($data['type'] ?? 'text') === $type)>{{ __('appraisal::definitions.types.'.$type) }}</option>@endforeach
</x-ui.select>
<x-ui.input id="bank-unit" name="unit" :label="__('appraisal::definitions.unit')" :value="$data['unit'] ?? ''" :old-input="false" :disabled="!$editable" maxlength="50" />
<x-ui.textarea id="bank-description" name="description" :label="__('appraisal::definitions.description_label')" :value="$data['description'] ?? ''" :old-input="false" :disabled="!$editable" rows="3" maxlength="10000" />
<div data-bank-choice-options><x-ui.textarea id="bank-options" name="options_text" :label="__('appraisal::definitions.options')" :hint="__('appraisal::definitions.options_hint')" :value="$data['options_text'] ?? ''" :old-input="false" :disabled="!$editable" rows="4" maxlength="30000" dir="auto" /></div>
    <p class="field-hint">{{ __('appraisal::definitions.limits_hint') }}</p>
    <div class="ui-form-stack" data-bank-number-limits>
        <x-ui.input name="minimum" type="number" step="any" :label="__('appraisal::definitions.minimum')" :value="$data['minimum'] ?? ''" :old-input="false" :disabled="!$editable" />
        <x-ui.input name="maximum" type="number" step="any" :label="__('appraisal::definitions.maximum')" :value="$data['maximum'] ?? ''" :old-input="false" :disabled="!$editable" />
    </div>
    <div data-bank-text-limits><x-ui.input name="max_length" type="number" min="1" max="10000" :label="__('appraisal::definitions.max_length')" :value="$data['max_length'] ?? ''" :old-input="false" :disabled="!$editable" /></div>
<x-ui.select name="active" :label="__('appraisal::definitions.status')" :disabled="!$editable"><option value="1" @selected($data['active'] ?? true)>{{ __('appraisal::definitions.active') }}</option><option value="0" @selected(!($data['active'] ?? true))>{{ __('appraisal::definitions.inactive') }}</option></x-ui.select>
</div>
