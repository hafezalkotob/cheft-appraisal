<x-ui.select name="conclusion" :id="$context.'-conclusion'" :label="__('appraisal::review.conclusion')">
    <option value="">{{ __('appraisal::definitions.choose') }}</option>
    @foreach(['positive','negative'] as $value)<option value="{{ $value }}" @selected(($data['conclusion'] ?? '') === $value)>{{ __('appraisal::review.results.'.$value) }}</option>@endforeach
</x-ui.select>
<x-ui.select name="authenticity_result" :id="$context.'-authenticity'" :label="__('appraisal::review.authenticity_result')">
    <option value="">{{ __('appraisal::definitions.choose') }}</option>
    @foreach(['authentic','not_authentic','undetermined'] as $value)<option value="{{ $value }}" @selected(($data['authenticity_result'] ?? '') === $value)>{{ __('appraisal::review.results.'.$value) }}</option>@endforeach
</x-ui.select>
<x-ui.input name="valuation_rial" type="number" min="0" max="1000000000000" step="1" :id="$context.'-valuation'" :label="__('appraisal::review.valuation_rial')" :value="$data['valuation_rial'] ?? ''" :old-input="false" />
