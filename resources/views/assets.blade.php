@extends('panel.layouts.panel')

@section('title', __('appraisal::ui.collection_assets'))

@section('content')
    @include('appraisal::common', ['staff' => true])

    <div class="ap-module">
        <x-ui.page :title="__('appraisal::ui.collection_assets')">
            <x-ui.table :caption="__('appraisal::ui.collection_assets')">
                <x-slot:head>
                    <tr>
                        <th scope="col">
                            {{ __('appraisal::ui.asset_number') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::fields.labels.title') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.storage_location') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.entered_at') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.actions') }}
                        </th>
                    </tr>
                </x-slot:head>

                @forelse ($assets as $asset)
                    <tr>
                        <td>
                            <bdi dir="ltr">{{ $asset->number }}</bdi>
                        </td>

                        <td>{{ $asset->snapshot['title'] ?? '—' }}</td>

                        <td>{{ $asset->location ?: '—' }}</td>

                        <td>
                            <bdi dir="ltr">
                                {{ app(\App\Support\DatePresenter::class)
                                    ->dateTime($asset->entered_at) }}
                            </bdi>
                        </td>

                        <td>
                            <div class="ui-row-actions">
                                <a
                                    class="ui-row-action"
                                    href="{{ route('panel.appraisal.asset', $asset) }}"
                                >
                                    {{ __('appraisal::ui.view_passport') }}
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            {{ __('appraisal::ui.empty_assets') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            <x-ui.pagination :paginator="$assets" />
        </x-ui.page>
    </div>
@endsection