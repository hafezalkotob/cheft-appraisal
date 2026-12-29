@extends('panel.layouts.panel')
@section('title', $form->title)
@section('content')
@php
    $editable = auth()->user()->can('appraisal.definitions.edit');
    $recover = old('_definition_context') === 'form:'.$form->id;
    $data = $recover ? old() : ['title'=>$form->title, 'description'=>$form->description, 'active'=>$form->active, 'category_ids'=>$form->categories->modelKeys()];
    $rows = $recover ? old('fields', []) : $form->fields->sortBy('position')->filter(fn($row) => $row->field && $row->field->active && !$row->field->trashed())->map(fn($row) => [
        'field_id'=>$row->field_id, 'required'=>$row->required, 'position'=>$row->position,
        'help'=>$row->presentation['help'] ?? '', 'placeholder'=>$row->presentation['placeholder'] ?? '',
    ])->values()->all();
    $rows = array_values(array_filter($rows, fn($row) => empty($row['remove'])));
    if ($editable && $rows === []) { $rows[] = []; }
    $token = $recover ? old('edit_token', $editToken) : $editToken;
@endphp
<x-ui.page :title="$form->title" :description="__('appraisal::definitions.form_hint')">
    <x-slot:actions>
        <x-ui.button :href="route('panel.appraisal.definitions.forms.preview', $form->id)" variant="secondary">{{ __('appraisal::definitions.preview') }}</x-ui.button>
        <x-ui.button :href="route('panel.appraisal.definitions.index', ['tab'=>'forms'])" variant="secondary">{{ __('appraisal::definitions.back') }}</x-ui.button>
        @can('appraisal.definitions.edit')<x-ui.delete-action :action="route('panel.appraisal.definitions.forms.delete', $form->id)" :label="__('appraisal::definitions.delete_form', ['title'=>$form->title])" :description="__('appraisal::definitions.delete_form_hint', ['title'=>$form->title])" />@endcan
    </x-slot:actions>
    @include('appraisal::definitions.notices')
    <p>{{ __('appraisal::definitions.scope') }}: {{ __('appraisal::definitions.'.$form->scope) }}</p>
    <form method="POST" action="{{ route('panel.appraisal.definitions.forms.save', $form->id) }}" class="ui-form-stack" data-definition-editor>
        @csrf<input type="hidden" name="edit_token" value="{{ $token }}"><input type="hidden" name="_definition_context" value="form:{{ $form->id }}">
        <x-ui.section :title="__('appraisal::definitions.form_settings')">
            <x-ui.input name="title" :label="__('appraisal::definitions.form_title')" :value="$data['title'] ?? ''" :old-input="false" :disabled="!$editable" required maxlength="200" />
            <x-ui.textarea name="description" :label="__('appraisal::definitions.description_label')" :value="$data['description'] ?? ''" :old-input="false" :disabled="!$editable" rows="3" maxlength="10000" />
            <x-ui.select name="active" :label="__('appraisal::definitions.status')" :disabled="!$editable"><option value="1" @selected($data['active'] ?? true)>{{ __('appraisal::definitions.active') }}</option><option value="0" @selected(!($data['active'] ?? true))>{{ __('appraisal::definitions.inactive') }}</option></x-ui.select>
            <x-ui.select name="category_ids[]" :label="__('appraisal::definitions.categories')" :hint="__('appraisal::definitions.categories_hint')" :disabled="!$editable" multiple>
                @foreach($categories as $category)<option value="{{ $category->id }}" @selected(in_array($category->id, $data['category_ids'] ?? []))>{{ $category->name }}</option>@endforeach
            </x-ui.select>
        </x-ui.section>
        <x-ui.section :title="__('appraisal::definitions.form_fields')">
            <p class="field-hint">{{ __('appraisal::definitions.standard_fields') }}</p>
            @if($bank->isEmpty())<p>{{ __('appraisal::definitions.bank_first') }} <a href="{{ route('panel.appraisal.definitions.index', ['tab'=>'fields']) }}">{{ __('appraisal::definitions.bank') }}</a></p>@endif
            <div class="ui-form-stack" data-definition-rows>
                @foreach($rows as $index => $row)@include('appraisal::definitions.form-row')@endforeach
            </div>
            @if($editable)
                <template data-definition-template>@include('appraisal::definitions.form-row', ['index'=>'__ROW__', 'row'=>[]])</template>
                <div class="ui-form-actions"><x-ui.button type="button" variant="secondary" data-definition-add>{{ __('appraisal::definitions.add_row') }}</x-ui.button></div>
            @endif
        </x-ui.section>
        @if($editable)<div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::definitions.save') }}</x-ui.button></div>@endif
    </form>
    @can('appraisal.definitions.edit')
        <form method="POST" action="{{ route('panel.appraisal.definitions.forms.clone', $form->id) }}">@csrf<x-ui.button type="submit" variant="secondary">{{ __('appraisal::definitions.clone') }}</x-ui.button></form>
    @endcan
</x-ui.page>
@endsection
@push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-appraisal/definition-forms.js') }}" defer></script>@endpush
@push('ui-dialogs')
    <x-ui.dialog id="definition-remove-row-dialog" :title="__('appraisal::definitions.remove')">
        <p>{{ __('appraisal::definitions.remove_hint') }}</p>
        <div class="ui-form-actions">
            <x-ui.button type="button" variant="danger" data-definition-confirm-remove data-ui-dialog-close>{{ __('appraisal::definitions.remove') }}</x-ui.button>
            <x-ui.button type="button" variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button>
        </div>
    </x-ui.dialog>
@endpush
