@extends('panel.layouts.panel')
@section('title', __('appraisal::definitions.title'))
@section('content')
<x-ui.page :title="__('appraisal::definitions.title')" :description="__('appraisal::definitions.description')">
    <x-slot:actions>
        @can('appraisal.settings')<x-ui.button :href="route('panel.appraisal.categories')" variant="secondary">{{ __('appraisal::definitions.category') }}</x-ui.button>@endcan
    </x-slot:actions>
    @include('appraisal::definitions.notices')
    <nav class="ui-form-actions" aria-label="{{ __('appraisal::definitions.title') }}">
        <x-ui.button :href="route('panel.appraisal.definitions.index', ['tab'=>'fields'])" :variant="$tab === 'fields' ? 'primary' : 'secondary'" :aria-current="$tab === 'fields' ? 'page' : null">{{ __('appraisal::definitions.bank') }}</x-ui.button>
        <x-ui.button :href="route('panel.appraisal.definitions.index', ['tab'=>'forms'])" :variant="$tab === 'forms' ? 'primary' : 'secondary'" :aria-current="$tab === 'forms' ? 'page' : null">{{ __('appraisal::definitions.forms') }}</x-ui.button>
    </nav>
    <form method="GET" action="{{ route('panel.appraisal.definitions.index') }}" class="ui-form-inline">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <x-ui.input name="q" :label="__('appraisal::definitions.search')" :value="$q" :old-input="false" maxlength="100" />
        <x-ui.button type="submit" variant="secondary">{{ __('appraisal::definitions.search_submit') }}</x-ui.button>
    </form>
    @if($tab === 'fields')
        <x-ui.section :title="__('appraisal::definitions.bank')">
            @forelse($fields as $item)
                <x-ui.record-row>
                    <a href="{{ route('panel.appraisal.definitions.fields.show', $item->id) }}">{{ $item->label }}</a>
                    <span> · {{ __('appraisal::definitions.types.'.$item->type) }} @if($item->unit) · {{ $item->unit }} @endif</span>
                    <x-ui.badge :variant="$item->active ? 'success' : 'secondary'">{{ __('appraisal::definitions.'.($item->active ? 'active' : 'inactive')) }}</x-ui.badge>
                    @can('appraisal.definitions.edit')
                        <x-slot:actions><x-ui.delete-action :action="route('panel.appraisal.definitions.fields.delete', $item->id)" :label="__('appraisal::definitions.delete_field', ['label'=>$item->label])" :description="__('appraisal::definitions.delete_field_hint', ['label'=>$item->label])" /></x-slot:actions>
                    @endcan
                </x-ui.record-row>
            @empty<p>{{ __('appraisal::definitions.empty_bank') }}</p>@endforelse
            {{ $fields->links() }}
        </x-ui.section>
        @can('appraisal.definitions.edit')
            <x-ui.section :title="__('appraisal::definitions.new_field')">
                @php
                    $data = old('_definition_context') === 'new-field' ? old() : ['active'=>true];
                    $editable = true;
                @endphp
                <form method="POST" action="{{ route('panel.appraisal.definitions.fields.store') }}" class="ui-form-stack">
                    @csrf<input type="hidden" name="_definition_context" value="new-field">
                    @include('appraisal::definitions.field-controls')
                    <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::definitions.save') }}</x-ui.button></div>
                </form>
            </x-ui.section>
        @endcan
    @else
        <x-ui.section :title="__('appraisal::definitions.forms')">
            @forelse($forms as $item)
                <x-ui.record-row>
                    <a href="{{ route('panel.appraisal.definitions.forms.show', $item->id) }}">{{ $item->title }}</a>
                    <span> · {{ __('appraisal::definitions.'.$item->scope) }} · {{ trans_choice('appraisal::definitions.field_count', $item->fields_count, ['count'=>$item->fields_count]) }}</span>
                    <x-ui.badge :variant="$item->active ? 'success' : 'secondary'">{{ __('appraisal::definitions.'.($item->active ? 'active' : 'inactive')) }}</x-ui.badge>
                    <p class="field-hint">{{ $item->categories->pluck('name')->implode('، ') ?: __('appraisal::definitions.no_categories') }}</p>
                    @can('appraisal.definitions.edit')
                        <x-slot:actions><x-ui.delete-action :action="route('panel.appraisal.definitions.forms.delete', $item->id)" :label="__('appraisal::definitions.delete_form', ['title'=>$item->title])" :description="__('appraisal::definitions.delete_form_hint', ['title'=>$item->title])" /></x-slot:actions>
                    @endcan
                </x-ui.record-row>
            @empty<p>{{ __('appraisal::definitions.empty_forms') }}</p>@endforelse
            {{ $forms->links() }}
        </x-ui.section>
        @can('appraisal.definitions.edit')
            <x-ui.section :title="__('appraisal::definitions.new_form')">
                @php
                    $recover = old('_definition_context') === 'new-form';
                @endphp
                <form method="POST" action="{{ route('panel.appraisal.definitions.forms.store') }}" class="ui-form-stack">
                    @csrf<input type="hidden" name="_definition_context" value="new-form">
                    <x-ui.input name="title" :label="__('appraisal::definitions.form_title')" :value="$recover ? old('title') : ''" :old-input="false" required maxlength="200" />
                    <x-ui.select name="scope" :label="__('appraisal::definitions.scope')" required>
                        @foreach(['applicant','expert'] as $scope)<option value="{{ $scope }}" @selected($recover && old('scope') === $scope)>{{ __('appraisal::definitions.'.$scope) }}</option>@endforeach
                    </x-ui.select>
                    <x-ui.select name="category_ids[]" :label="__('appraisal::definitions.categories')" :hint="__('appraisal::definitions.categories_hint')" multiple>
                        @foreach($categories as $category)<option value="{{ $category->id }}" @selected($recover && in_array($category->id, old('category_ids', [])))>{{ $category->name }}</option>@endforeach
                    </x-ui.select>
                    <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::definitions.new_form') }}</x-ui.button></div>
                </form>
            </x-ui.section>
        @endcan
    @endif
</x-ui.page>
@endsection
@push('scripts')<script src="{{ \App\Support\UiAssets::url('vendor/cheft-appraisal/definition-forms.js') }}" defer></script>@endpush
