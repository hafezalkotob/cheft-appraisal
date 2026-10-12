@extends('panel.layouts.panel')

@section('title', __('appraisal::ui.passport_title', [
    'number' => $asset->number,
]))

@section('content')
    @include('appraisal::common', ['staff' => true])

    <article class="ap-module">
        <x-ui.page
            :title="__('appraisal::ui.passport_artwork')"
            :description="$asset->snapshot['title'] ?? ''"
        >
            <x-slot:actions>
                <div class="ui-form-actions ap-no-print">
                    <x-ui.button
                        type="button"
                        variant="secondary"
                        data-print
                    >
                        {{ __('appraisal::ui.print_passport') }}
                    </x-ui.button>

                    <x-ui.button
                        :href="route('panel.appraisal.assets')"
                        variant="secondary"
                    >
                        {{ __('appraisal::ui.back_to_assets') }}
                    </x-ui.button>
                </div>
            </x-slot:actions>

            <section class="ap-card">
                <dl class="ap-passport">
                    <dt>{{ __('appraisal::ui.asset_number') }}</dt>
                    <dd>
                        <bdi dir="ltr">{{ $asset->number }}</bdi>
                    </dd>

                    <dt>{{ __('appraisal::ui.source_case') }}</dt>
                    <dd>
                        <bdi dir="ltr">
                            {{ $asset->appraisalCase?->tracking ?? '—' }}
                        </bdi>
                    </dd>

                    <dt>{{ __('appraisal::ui.revision') }}</dt>
                    <dd>{{ $asset->report->revision }}</dd>

                    <dt>{{ __('appraisal::ui.expert') }}</dt>
                    <dd>{{ $asset->report->expert?->name ?: '—' }}</dd>

                    <dt>{{ __('appraisal::ui.signed_at') }}</dt>
                    <dd>
                        <bdi dir="ltr">
                            {{ app(\App\Support\DatePresenter::class)
                                ->dateTime($asset->report->signed_at) }}
                        </bdi>
                    </dd>

                    <dt>{{ __('appraisal::ui.entered_at') }}</dt>
                    <dd>
                        <bdi dir="ltr">
                            {{ app(\App\Support\DatePresenter::class)
                                ->dateTime($asset->entered_at) }}
                        </bdi>
                    </dd>

                    <dt>{{ __('appraisal::ui.storage_location') }}</dt>
                    <dd>{{ $asset->location ?: '—' }}</dd>
                </dl>

                @if (filled($asset->note))
                    <h2>{{ __('appraisal::ui.asset_note') }}</h2>
                    <p class="ap-pre">{{ $asset->note }}</p>
                @endif
            </section>

            @foreach (\Cheft\Appraisal\Fields::all() as $group)
                @php
                    $visibleFields = [];

                    foreach ($group['fields'] as $key => $field) {
                        if (filled($asset->snapshot[$key] ?? null)) {
                            $visibleFields[$key] = $field;
                        }
                    }
                @endphp

                @if ($visibleFields !== [])
                    <section class="ap-card">
                        <h2>{{ $group['label'] }}</h2>

                        <dl class="ap-passport">
                            @foreach ($visibleFields as $key => $field)
                                <dt>{{ $field[0] }}</dt>

                                <dd class="ap-pre">
                                    {{ \Cheft\Appraisal\Fields::display(
                                        $key,
                                        $asset->snapshot[$key]
                                    ) }}
                                </dd>
                            @endforeach
                        </dl>
                    </section>
                @endif
            @endforeach

            @include('appraisal::images', [
                'case' => $asset->appraisalCase,
                'staff' => true,
                'editable' => false,
            ])
        </x-ui.page>
    </article>
@endsection