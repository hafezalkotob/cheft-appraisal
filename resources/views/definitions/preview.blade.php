@extends('panel.layouts.panel')
@section('title', __('appraisal::definitions.preview'))
@section('content')
<x-ui.page :title="__('appraisal::definitions.preview').' · '.$record->title" :description="__('appraisal::definitions.preview_hint')">
    <x-slot:actions><x-ui.button :href="route('panel.appraisal.definitions.forms.show', $record->id)" variant="secondary">{{ __('appraisal::definitions.open') }}</x-ui.button></x-slot:actions>
    <p>{{ __('appraisal::definitions.'.$record->scope) }} · <x-ui.badge>{{ __('appraisal::definitions.'.($record->active ? 'active' : 'inactive')) }}</x-ui.badge></p>
    @if($checked)<p role="status">{{ __('appraisal::definitions.checked') }}</p>@endif
    @if($messages)
        <div class="field-error" role="alert"><p>{{ __('appraisal::definitions.errors') }}</p><ul>
            @foreach($messages as $items)
                @foreach($items as $message)
                    <li>{{ $message }}</li>
                @endforeach
            @endforeach
        </ul></div>
    @endif
    <p class="field-hint">{{ __('appraisal::definitions.standard_fields') }}</p>
    <form method="POST" action="{{ route('panel.appraisal.definitions.forms.preview.check', $record->id) }}" class="ui-form-stack">
        @csrf
        @if($snapshot['fields'] === [])<p>{{ __('appraisal::definitions.preview_empty') }}</p>@endif
        @include('appraisal::definitions.answers', ['preview'=>true])
        <div class="ui-form-actions"><x-ui.button type="submit">{{ __('appraisal::definitions.check') }}</x-ui.button></div>
    </form>
</x-ui.page>
@endsection
