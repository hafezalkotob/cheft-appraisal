@extends($staff ? 'panel.layouts.panel' : 'appraisal::layout')

@php
    $isAssignedList = $staff
        && request()->routeIs('panel.appraisal.assigned');

    $caseListTitle = __('appraisal::ui.'.(
        $staff
            ? ($isAssignedList ? 'assigned_cases' : 'manage_cases')
            : 'my_requests'
    ));
@endphp

@section('title', $caseListTitle)

@section($staff ? 'content' : 'appraisal-content')
    @include('appraisal::common')

    <div class="ap-module">
        <x-ui.page :title="$caseListTitle">
            <x-slot:actions>
                @if ($staff)
                    @if (
                        app(\Cheft\Appraisal\Services\CaseTrash::class)
                            ->canViewTrash(auth()->user())
                    )
                        <x-ui.button
                            :href="route('panel.appraisal.trash.index')"
                            variant="secondary"
                        >
                            {{ __('appraisal::trash.title') }}
                        </x-ui.button>
                    @endif
                @else
                    <form
                        method="POST"
                        action="{{ route('appraisal.create') }}"
                    >
                        @csrf

                        <x-ui.button type="submit">
                            {{ __('appraisal::ui.create_artwork') }}
                        </x-ui.button>
                    </form>
                @endif
            </x-slot:actions>

            @if ($staff)
                <form
                    method="GET"
                    action="{{ route(
                        $isAssignedList
                            ? 'panel.appraisal.assigned'
                            : 'panel.appraisal.index'
                    ) }}"
                    class="ap-case-filters ui-form-toolbar"
                >
                    <x-ui.input
                        id="appraisal-search"
                        name="q"
                        type="search"
                        :label="__('appraisal::ui.tracking')"
                        :value="request('q')"
                        :old-input="false"
                        maxlength="100"
                        dir="ltr"
                    />

                    <x-ui.select
                        id="appraisal-status"
                        name="status"
                        :label="__('appraisal::ui.status')"
                    >
                        <option value="">
                            {{ __('appraisal::ui.all_statuses') }}
                        </option>

                        @foreach ([
                            'submitted',
                            'assigned',
                            'reviewing',
                            'needs_information',
                            'finalized',
                        ] as $status)
                            <option
                                value="{{ $status }}"
                                @selected(request('status') === $status)
                            >
                                {{ __('appraisal::ui.status_'.$status) }}
                            </option>
                        @endforeach
                    </x-ui.select>

                    <x-ui.button type="submit" variant="secondary">
                        {{ __('appraisal::ui.search') }}
                    </x-ui.button>
                </form>
            @endif

            <x-ui.table :caption="$caseListTitle">
                <x-slot:head>
                    <tr>
                        <th scope="col">
                            {{ __('appraisal::ui.case_number') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.artwork_name') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.status') }}
                        </th>

                        @if ($staff)
                            <th scope="col">
                                {{ __('appraisal::ui.applicant') }}
                            </th>

                            <th scope="col">
                                {{ __('appraisal::ui.expert') }}
                            </th>
                        @endif

                        <th scope="col">
                            {{ __('appraisal::ui.date') }}
                        </th>

                        <th scope="col">
                            {{ __('appraisal::ui.actions') }}
                        </th>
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

                        @if ($staff)
                            <td>
                                {{ $item->user?->name
                                    ?: $item->user?->mobile
                                    ?: '—' }}
                            </td>

                            <td>
                                @php
                                    $expertDisplayName = trim(
                                        ($item->expert?->first_name ?? '')
                                        .' '.
                                        ($item->expert?->last_name ?? '')
                                    );

                                    $expertDisplayName = $item->expert?->name
                                        ?: $expertDisplayName;
                                @endphp

                                {{ $item->expert
                                    ? (
                                        $expertDisplayName
                                        ?: \App\Support\MobileNumber::display(
                                            $item->expert->mobile
                                        )
                                    )
                                    : __('appraisal::ui.unassigned') }}
                            </td>
                        @endif

                        <td>
                            <bdi dir="ltr">
                                {{ app(\App\Support\DatePresenter::class)
                                    ->dateTime($item->created_at) }}
                            </bdi>
                        </td>

                        <td>
                            <div class="ui-row-actions">
                                <a
                                    class="ui-row-action"
                                    href="{{ route(
                                        $staff
                                            ? 'panel.appraisal.show'
                                            : 'appraisal.show',
                                        $item
                                    ) }}"
                                >
                                    {{ __('appraisal::ui.open_case') }}
                                </a>

                                @include('appraisal::trash-button', [
                                    'case' => $item,
                                    'staff' => $staff,
                                ])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $staff ? 7 : 5 }}">
                            {{ __('appraisal::ui.empty_cases') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            <x-ui.pagination :paginator="$cases" />
        </x-ui.page>
    </div>
@endsection