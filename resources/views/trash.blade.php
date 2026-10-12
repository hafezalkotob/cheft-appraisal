@extends('panel.layouts.panel')

@section('title', __('appraisal::trash.title'))

@section('content')
    @include('appraisal::common')

    <div class="ap-module">
        <x-ui.page :title="__('appraisal::trash.title')">
            <x-slot:actions>
                <x-ui.button
                    :href="route('panel.appraisal.index')"
                    variant="secondary"
                >
                    {{ __('appraisal::trash.back') }}
                </x-ui.button>
            </x-slot:actions>

            <x-ui.table :caption="__('appraisal::trash.title')">
                <x-slot:head>
                    <tr>
                        <th>{{ __('appraisal::ui.case_number') }}</th>
                        <th>{{ __('appraisal::ui.artwork_name') }}</th>
                        <th>{{ __('appraisal::ui.status') }}</th>
                        <th>{{ __('appraisal::trash.deleted_at') }}</th>
                        <th>{{ __('appraisal::ui.actions') }}</th>
                    </tr>
                </x-slot:head>

                @forelse ($cases as $item)
                    <tr>
                        <td>
                            <bdi dir="ltr">
                                {{ $item->tracking }}
                            </bdi>
                        </td>

                        <td>
                            {{ $item->declared['title']
                                ?? __('appraisal::ui.new_draft') }}
                        </td>

                        <td>
                            @include('appraisal::status-badge', [
                                'status' => $item->status,
                            ])
                        </td>

                        <td>
                            {{ app(\App\Support\DatePresenter::class)
                                ->dateTime($item->deleted_at) }}
                        </td>

                        <td>
                            @if (app(\Cheft\Appraisal\Services\CaseTrash::class)->canRestore(
                                auth()->user(),
                                $item
                            ))
                                <form
                                    method="POST"
                                    action="{{ route(
                                        'panel.appraisal.trash.restore',
                                        $item
                                    ) }}"
                                    data-confirm="{{ __('appraisal::trash.confirm_restore') }}"
                                >
                                    @csrf

                                    <x-ui.button
                                        type="submit"
                                        variant="secondary"
                                    >
                                        {{ __('appraisal::trash.restore') }}
                                    </x-ui.button>
                                </form>
                            @endif

                            @if (app(\Cheft\Appraisal\Services\CaseTrash::class)->canForceDelete(
                                auth()->user(),
                                $item
                            ))
                                <form
                                    method="POST"
                                    action="{{ route('panel.appraisal.trash.force-delete', $item) }}"
                                    data-confirm="{{ __('appraisal::trash.confirm_force_delete') }}"
                                >
                                    @csrf
                                    @method('DELETE')

                                    <button
                                        type="submit"
                                        class="ui-row-action ui-row-action-danger"
                                    >
                                        {{ __('appraisal::trash.force_delete') }}
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            {{ __('appraisal::trash.empty') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            <x-ui.pagination :paginator="$cases" />
        </x-ui.page>
    </div>
@endsection