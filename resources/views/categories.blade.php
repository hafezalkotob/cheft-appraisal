@extends('panel.layouts.panel')
@section('title', __('appraisal::flow.categories'))
@section('content')
<x-ui.page :title="__('appraisal::flow.categories')">
    <x-slot:actions>
        <x-ui.button :href="route('panel.appraisal.categories')" variant="secondary">{{ __('appraisal::flow.new_category') }}</x-ui.button>
        @can('appraisal.definitions.view')<x-ui.button :href="route('panel.appraisal.definitions.index')" variant="secondary">{{ __('appraisal::definitions.title') }}</x-ui.button>@endcan
    </x-slot:actions>
    <x-ui.section :title="__('appraisal::flow.category')">
        <p>{{ __('appraisal::definitions.category_form_hint') }}</p>
        <form method="POST" action="{{ route('panel.appraisal.categories.save', $category->exists ? $category : []) }}" class="ui-form-stack">
            @csrf
            <x-ui.input name="name" :label="__('appraisal::flow.name')" :value="old('name', $category->name)" required maxlength="150" />
            <x-ui.input name="slug" :label="__('appraisal::flow.slug')" :hint="__('appraisal::flow.slug_hint')" :value="old('slug', $category->slug)" maxlength="150" dir="auto" />
            <x-ui.select name="active" :label="__('appraisal::flow.active')"><option value="1" @selected(old('active',$category->active))>{{ __('appraisal::flow.active') }}</option><option value="0" @selected(!old('active',$category->active))>{{ __('appraisal::flow.inactive') }}</option></x-ui.select>
            @can('appraisal.cases.assign')<x-ui.select name="expert_ids[]" :label="__('appraisal::flow.experts')" multiple>@foreach($experts as $expert)<option value="{{ $expert->id }}" @selected(in_array($expert->id, old('expert_ids', $selectedExperts)))>{{ $expert->displayName() }}</option>@endforeach</x-ui.select>@endcan
            <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::flow.save') }}</x-ui.button></div>
        </form>
    </x-ui.section>
    @forelse($categories as $item)
        <x-ui.record-row>
            <a href="{{ route('panel.appraisal.categories', ['edit'=>$item->id]) }}">{{ $item->name }}</a> · {{ $item->forms_count }} {{ __('appraisal::definitions.forms') }}
            <bdi dir="auto">{{ $item->slug }}</bdi>
            <x-slot:actions>
                <x-ui.row-action :href="route('panel.appraisal.categories', ['edit'=>$item->id])" icon="edit">{{ __('appraisal::flow.edit') }}</x-ui.row-action>
                <x-ui.delete-action :action="route('panel.appraisal.categories.delete', $item)" :label="__('appraisal::flow.delete_category', ['name'=>$item->name])" :description="__('appraisal::flow.delete_category_hint', ['name'=>$item->name])" />
            </x-slot:actions>
        </x-ui.record-row>
    @empty<p>{{ __('appraisal::flow.no_categories') }}</p>@endforelse
</x-ui.page>
@endsection
