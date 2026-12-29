@php
    $values = $values ?? [];
    $messages = $messages ?? [];
    $idPrefix = $idPrefix ?? 'form';
@endphp
@foreach($snapshot['fields'] as $field)
    @php
        $key = $field['input_key'];
        $id = $idPrefix.'-'.$key;
        $name = 'answers['.$key.']';
        $value = $values[$key] ?? null;
        $scalarValue = is_scalar($value) ? (string)$value : '';
        $required = (bool)($field['required'] ?? false);
        $help = filled($field['presentation']['help'] ?? null) ? $field['presentation']['help'] : ($field['description'] ?? '');
        $hint = implode(' · ', array_filter([$help, $field['unit'] ?? ''], fn($text) => filled($text)));
        $error = $messages['answers.'.$key][0] ?? $messages['images.'.$key][0] ?? null;
        $errorId = $error ? $id.'-validation' : null;
    @endphp
    @if($field['type'] === 'separator')
        <h2 class="ui-detail-heading">{{ $field['label'] }}</h2>
    @elseif($field['type'] === 'textarea')
        <x-ui.textarea :id="$id" :name="$name" :label="$field['label']" :value="$scalarValue" :hint="$hint" :required="$required" :old-input="false" :show-error="false" :maxlength="$field['validation']['max_length'] ?? 10000" :placeholder="$field['presentation']['placeholder'] ?? ''" :aria-describedby="$errorId" />
    @elseif($field['type'] === 'image')
        @php
            $attachment = collect($record['images'] ?? [])->firstWhere('id', (int)$value);
        @endphp
        <fieldset class="ui-form-stack">
            <legend>{{ $field['label'] }} @if($required)<x-ui.required-mark />@endif</legend>
            @if($attachment)
                <a href="{{ $attachment['url'] }}" target="_blank" rel="noopener">{{ __('appraisal::intake.view_image') }}</a>
                <input type="hidden" name="{{ $name }}" value="{{ (int)$value }}">
                <x-ui.checkbox :id="$id.'-remove'" :name="'remove_images['.$key.']'" :label="__('appraisal::intake.remove_image')" />
            @endif
            <x-ui.input type="file" :id="$id" :name="'images['.$key.']'" accept="image/jpeg,image/png,image/webp" :label="$attachment ? __('appraisal::intake.replace_image') : $field['label']" :hint="$hint ?: __('appraisal::intake.image_help')" :show-error="false" :aria-describedby="$errorId" :disabled="($preview ?? false) || !is_array($record ?? null)" />
        </fieldset>
    @elseif(in_array($field['type'], ['select','multiselect','checkbox','switch'], true))
        <x-ui.select :id="$id" :name="$field['type'] === 'multiselect' ? $name.'[]' : $name" :label="$field['label']" :hint="$hint" :required="$required" :show-error="false" :multiple="$field['type'] === 'multiselect'" :aria-describedby="$errorId">
            @if($field['type'] !== 'multiselect')<option value="">{{ __('appraisal::definitions.choose') }}</option>@endif
            @if(in_array($field['type'], ['checkbox','switch'], true))
                <option value="1" @selected($scalarValue === '1')>{{ __('appraisal::definitions.yes') }}</option><option value="0" @selected($scalarValue === '0' || $value === false)>{{ __('appraisal::definitions.no') }}</option>
            @else
                @foreach($field['options'] as $option)<option value="{{ $option['key'] }}" @selected($field['type'] === 'multiselect' ? in_array($option['key'], is_array($value) ? $value : [], true) : $scalarValue === $option['key'])>{{ $option['label'] }}</option>@endforeach
            @endif
        </x-ui.select>
    @elseif($field['type'] === 'radio')
        <fieldset class="ui-form-stack" @if($errorId) aria-describedby="{{ $errorId }}" @endif>
            <legend>{{ $field['label'] }} @if($required)<x-ui.required-mark />@endif</legend>
            @foreach($field['options'] as $option)
                <label class="form-choice" for="{{ $id.'-'.$loop->index }}"><input type="radio" id="{{ $id.'-'.$loop->index }}" name="{{ $name }}" value="{{ $option['key'] }}" @checked($scalarValue === $option['key']) @required($required)><span>{{ $option['label'] }}</span></label>
            @endforeach
            @if($hint)<small class="field-hint">{{ $hint }}</small>@endif
        </fieldset>
    @else
        <x-ui.input :id="$id" :name="$name" :label="$field['label']" :value="$scalarValue" :hint="$hint" :required="$required" :old-input="false" :show-error="false" :type="in_array($field['type'], ['number','money']) ? 'number' : ($field['type'] === 'date' ? 'date' : 'text')" :step="$field['type'] === 'number' ? 'any' : ($field['type'] === 'money' ? '1' : null)" :min="$field['validation']['min'] ?? ($field['type'] === 'money' ? 0 : null)" :max="$field['validation']['max'] ?? null" :maxlength="$field['validation']['max_length'] ?? null" :placeholder="$field['presentation']['placeholder'] ?? ''" :aria-describedby="$errorId" />
    @endif
    @if($error)<p id="{{ $errorId }}" class="field-error" role="alert">{{ $error }}</p>@endif
@endforeach
