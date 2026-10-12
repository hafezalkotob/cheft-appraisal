<div class="ap-detail-sections">
    @foreach (\Cheft\Appraisal\ApplicantFields::all() as $group)
        @php
            $singleField = count($group['fields']) === 1;

            $pairedRows = ! in_array(
                'textarea',
                array_column($group['fields'], 'type'),
                true
            );
        @endphp

        <section @class([
            'ap-card',
            'ap-detail-card',
            'ap-detail-card-single' => $singleField,
        ])>
            <h2 class="ap-detail-heading">
                {{ $group['label'] }}
            </h2>

            <dl @class([
                'ap-detail-list',
                'ap-detail-list-paired' => $pairedRows,
            ])>
                @foreach ($group['fields'] as $key => $field)
                    @php
                        $rawValue = $case->declared[$key] ?? null;

                        $isEmpty = $rawValue === null || $rawValue === '';

                        $isMoney = $field['type'] === 'money';

                        $displayValue = \Cheft\Appraisal\ApplicantFields::display(
                            $key,
                            $rawValue
                        );

                        if ($key === 'owner_mobile') {
                            $displayValue = \App\Support\MobileNumber::display(
                                is_scalar($rawValue)
                                    ? (string) $rawValue
                                    : null
                            );
                        }

                        if ($isMoney && ! $isEmpty && is_numeric($rawValue)) {
                            $decimals = str_contains(
                                (string) $rawValue,
                                '.'
                            ) ? 2 : 0;

                            $displayValue = number_format(
                                (float) $rawValue,
                                $decimals,
                                '.',
                                ','
                            );
                        }

                        $valueDirection = $isMoney || in_array(
                            $key,
                            [
                                'owner_mobile',
                                'owner_email',
                                'owner_national_id',
                            ],
                            true
                        ) ? 'ltr' : 'auto';
                    @endphp

                    <div @class([
                        'ap-detail-item',
                        'ap-detail-item-wide' => $field['type'] === 'textarea',
                        'ap-detail-item-empty' => $isEmpty,
                    ])>
                        <dt @class([
                            'ap-detail-label',
                            'ap-detail-label-hidden' => $singleField,
                        ])>
                            {{ $field['label'] }}
                        </dt>

                        <dd class="ap-detail-value"><bdi dir="{{ $valueDirection }}">{{ $displayValue }}</bdi>@if ($isMoney && ! $isEmpty) <span class="ap-money-unit">{{ __('appraisal::applicant.currency') }}</span>@endif</dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach
</div>