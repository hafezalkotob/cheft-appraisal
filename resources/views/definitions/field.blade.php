@extends('panel.layouts.panel')
@section('title', $field->label)
@section('content')
@php
    $editable = auth()->user()->can('appraisal.definitions.edit');
    $recover = old('_definition_context') === 'field:'.$field->id;
    $data = $recover ? old() : [
        'label'=>$field->label, 'type'=>$field->type, 'unit'=>$field->unit, 'description'=>$field->description, 'active'=>$field->active,
        'options_text'=>collect($field->options ?? [])->map(fn($option) => $option['key'].' | '.$option['label'])->implode("\n"),
        'minimum'=>$field->validation['min'] ?? '', 'maximum'=>$field->validation['max'] ?? '', 'max_length'=>$field->validation['max_length'] ?? '',
    ];
    $token = $recover ? old('edit_token', $editToken) : $editToken;
@endphp
<x-ui.page :title="$field->label">
    <x-slot:actions>
        <x-ui.button :href="route('panel.appraisal.definitions.index', ['tab'=>'fields'])" variant="secondary">{{ __('appraisal::definitions.back') }}</x-ui.button>
        @can('appraisal.definitions.edit')<x-ui.delete-action :action="route('panel.appraisal.definitions.fields.delete', $field->id)" :label="__('appraisal::definitions.delete_field', ['label'=>$field->label])" :description="__('appraisal::definitions.delete_field_hint', ['label'=>$field->label])" />@endcan
    </x-slot:actions>
    @include('appraisal::definitions.notices')
    <x-ui.section :title="__('appraisal::definitions.edit_field')">
        <p class="field-hint">{{ __('appraisal::definitions.field_shared_hint') }}</p>
        <form method="POST" action="{{ route('panel.appraisal.definitions.fields.save', $field->id) }}" class="ui-form-stack">
            @csrf<input type="hidden" name="edit_token" value="{{ $token }}"><input type="hidden" name="_definition_context" value="field:{{ $field->id }}">
            @include('appraisal::definitions.field-controls')
            @if($editable)<div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::definitions.save') }}</x-ui.button></div>@endif
        </form>
    </x-ui.section>
</x-ui.page>
@endsection
@push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-appraisal/definition-forms.js') }}" defer></script>@endpush
