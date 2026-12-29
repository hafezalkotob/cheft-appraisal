@php
    $context = 'case:'.$record['id'].':draft';
    $recover = old('_intake_context') === $context;
    $data = $recover ? old() : $record;
    $snapshot = $record['schema'];
    $values = is_array($data['answers'] ?? null) ? $data['answers'] : [];
    $messages = $recover ? $errors->getMessages() : [];
@endphp
<x-ui.section :title="__('appraisal::intake.draft_title')">
    <form method="POST" enctype="multipart/form-data" action="{{ route('appraisal.intake.save', ['case'=>$record['id']]) }}" class="ui-form-stack">
        @csrf
        <input type="hidden" name="_intake_context" value="{{ $context }}">
        <input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="case_version" value="{{ $recover ? old('case_version', $record['case_version']) : $record['case_version'] }}">
        <input type="hidden" name="form_token" value="{{ $recover ? old('form_token', $record['form_token']) : $record['form_token'] }}">
        <x-ui.input name="title" :label="__('appraisal::intake.artwork')" :value="$data['title'] ?? ''" :old-input="false" maxlength="200" />
        <x-ui.select name="capacity" :label="__('appraisal::intake.capacity')" required>
            @foreach(['owner','representative'] as $capacity)<option value="{{ $capacity }}" @selected(($data['capacity'] ?? 'owner') === $capacity)>{{ __('appraisal::intake.'.$capacity) }}</option>@endforeach
        </x-ui.select>
        @include('appraisal::definitions.answers', ['idPrefix'=>'request-'.$record['id']])
        <x-ui.select name="declared_price_known" :label="__('appraisal::intake.declared_price_known')" required>
            <option value="1" @selected((bool)($data['declared_price_known'] ?? false))>{{ __('appraisal::intake.price_known') }}</option>
            <option value="0" @selected(!(bool)($data['declared_price_known'] ?? false))>{{ __('appraisal::intake.price_unknown') }}</option>
        </x-ui.select>
        <x-ui.input name="declared_value_rial" type="number" min="0" step="1" :label="__('appraisal::intake.declared_value_rial')" :hint="__('appraisal::intake.price_hint')" :value="$data['declared_value_rial'] ?? ''" :old-input="false" />
        <p class="field-hint">{{ __('appraisal::intake.unknown_fee_hint') }}</p>
        <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::intake.save_draft') }}</x-ui.button></div>
    </form>
    @if($record['can_submit'])
        <form method="POST" action="{{ route('appraisal.intake.submit', ['case'=>$record['id']]) }}" class="ui-form-stack">
            @csrf<input type="hidden" name="case_version" value="{{ $record['case_version'] }}"><input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <p class="field-hint">{{ __('appraisal::intake.submit_saved_hint') }}</p>
            <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::intake.submit') }}</x-ui.button></div>
        </form>
    @endif
</x-ui.section>
