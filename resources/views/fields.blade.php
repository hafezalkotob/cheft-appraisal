@foreach (\Cheft\Appraisal\Fields::all() as $group)
    <fieldset class="ap-card">
        <legend>{{ $group['label'] }}</legend>

        <div class="ui-form-grid">
            @foreach ($group['fields'] as $key => $field)
                @php
                    $fieldId = $formId.'-'.$key;
                    $fieldName = 'fields['.$key.']';
                    $defaultValue = $values[$key] ?? '';

                    $selectedValue = old(
                        'fields.'.$key,
                        $defaultValue
                    );
                @endphp

                <div @class([
                    'ui-form-item',
                    'ui-form-wide' => $field[1] === 'textarea',
                ])>
                    @if ($field[1] === 'textarea')
                        <x-ui.textarea
                            :id="$fieldId"
                            :name="$fieldName"
                            :label="$field[0]"
                            :value="$defaultValue"
                            maxlength="10000"
                            rows="3"
                        />
                    @elseif ($field[1] === 'select')
                        <x-ui.select
                            :id="$fieldId"
                            :name="$fieldName"
                            :label="$field[0]"
                        >
                            <option value="">
                                {{ __('appraisal::ui.not_selected') }}
                            </option>

                            @foreach ($field[2] as $option => $label)
                                <option
                                    value="{{ $option }}"
                                    @selected(
                                        is_scalar($selectedValue)
                                        && (string) $selectedValue
                                            === (string) $option
                                    )
                                >
                                    {{ $label }}
                                </option>
                            @endforeach
                        </x-ui.select>
                    @elseif (in_array($field[1], ['number', 'decimal']))
                        <x-ui.input
                            :id="$fieldId"
                            :name="$fieldName"
                            type="number"
                            :label="$field[0]"
                            :value="$defaultValue"
                            min="0"
                            :max="$field[1] === 'decimal'
                                ? 1000000000
                                : 1000000"
                            :step="$field[1] === 'decimal' ? 'any' : '1'"
                        />
                    @else
                        <x-ui.input
                            :id="$fieldId"
                            :name="$fieldName"
                            :label="$field[0]"
                            :value="$defaultValue"
                            maxlength="255"
                            :required="$key === 'title'"
                        />
                    @endif
                </div>
            @endforeach
        </div>
    </fieldset>
@endforeach