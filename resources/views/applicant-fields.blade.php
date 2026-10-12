@foreach (\Cheft\Appraisal\ApplicantFields::all() as $group)
    @php
        $singleField = count($group['fields']) === 1;
    @endphp

    <fieldset class="ap-card">
        @unless ($singleField)
            <legend>{{ $group['label'] }}</legend>
        @endunless

        <div class="ui-form-grid">
            @foreach ($group['fields'] as $key => $field)
                @php
                    $fieldId = 'declared-'.$key;
                    $fieldName = 'fields['.$key.']';
                    $defaultValue = $values[$key] ?? '';

                    $selectedValue = old(
                        'fields.'.$key,
                        $defaultValue
                    );

                    $fieldLabel = $singleField
                        ? $group['label']
                        : $field['label'];

                    if ($field['type'] === 'money') {
                        $fieldLabel .= ' ('
                            .__('appraisal::applicant.currency')
                            .')';
                    }

                    $fieldLabel .= $field['required'] ? ' *' : '';
                @endphp

                <div @class([
                    'ui-form-item',
                    'ui-form-wide' => $singleField
                        || $field['type'] === 'textarea',
                ])>
                    @if ($field['type'] === 'textarea')
                        <x-ui.textarea
                            :id="$fieldId"
                            :name="$fieldName"
                            :label="$fieldLabel"
                            :value="$defaultValue"
                            :required="$field['required']"
                            maxlength="10000"
                            rows="4"
                        />
                    @elseif ($field['type'] === 'select')
                        <x-ui.select
                            :id="$fieldId"
                            :name="$fieldName"
                            :label="$fieldLabel"
                            :required="$field['required']"
                        >
                            <option value="">
                                {{ __('appraisal::ui.not_selected') }}
                            </option>

                            @foreach ($field['options'] as $option => $label)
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
                    @elseif ($field['type'] === 'money')
                        <x-ui.input
                            :id="$fieldId"
                            :name="$fieldName"
                            type="text"
                            :label="$fieldLabel"
                            :value="$defaultValue"
                            :required="$field['required']"
                            inputmode="numeric"
                            dir="ltr"
                            maxlength="19"
                            autocomplete="off"
                            data-money-input
                        />
                    @else
                        <x-ui.input
                            :id="$fieldId"
                            :name="$fieldName"
                            :type="$field['type']"
                            :label="$fieldLabel"
                            :value="$defaultValue"
                            :required="$field['required']"
                            maxlength="255"
                        />
                    @endif
                </div>
            @endforeach
        </div>
    </fieldset>
@endforeach