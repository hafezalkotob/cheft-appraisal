@extends('panel.layouts.panel')
@section('title', __('appraisal::intake.create_title'))
@section('content')
<x-ui.page :title="__('appraisal::intake.create_title')" :description="__('appraisal::intake.create_description')">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.index')" variant="secondary">{{ __('appraisal::intake.back') }}</x-ui.button></x-slot:actions>
    @include('appraisal::intake.notices')
    @if($categories === [])
        <p>{{ __('appraisal::intake.no_categories') }}</p>
    @else
        <form method="POST" action="{{ route('appraisal.intake.store') }}" class="ui-form-stack">
            @csrf
            <input type="hidden" name="_intake_context" value="new-request">
            <input type="hidden" name="operation_key" value="{{ old('_intake_context') === 'new-request' ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
            <x-ui.select name="category_id" :label="__('appraisal::intake.category')" required>
                <option value="">{{ __('appraisal::intake.choose') }}</option>
                @foreach($categories as $category)<option value="{{ $category['id'] }}" @selected(old('_intake_context') === 'new-request' && (string)old('category_id') === (string)$category['id'])>{{ $category['name'] }}</option>@endforeach
            </x-ui.select>
            <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::intake.start') }}</x-ui.button></div>
        </form>
    @endif
</x-ui.page>
@endsection
