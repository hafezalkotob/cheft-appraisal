@extends('panel.layouts.panel')

@section('title', __('appraisal::ui.sms_title'))

@section('content')
    @include('appraisal::common', ['staff' => true])

    <div class="ap-module">
        <x-ui.page
            :title="__('appraisal::ui.sms_title')"
            :description="__('appraisal::ui.sms_intro')"
        >
            <p>{{ __('appraisal::ui.sms_uncertain_hint') }}</p>

            <x-ui.table :caption="__('appraisal::ui.sms_title')">
                <x-slot:head>
                    <tr>
                        <th scope="col">
                            {{ __('appraisal::ui.sms_event') }}
                        </th>
                        <th scope="col">
                            {{ __('appraisal::ui.case_number') }}
                        </th>
                        <th scope="col">
                            {{ __('appraisal::ui.mobile') }}
                        </th>
                        <th scope="col">
                            {{ __('appraisal::ui.status') }}
                        </th>
                        <th scope="col">
                            {{ __('appraisal::ui.attempts') }}
                        </th>
                        <th scope="col">
                            {{ __('appraisal::ui.actions') }}
                        </th>
                    </tr>
                </x-slot:head>

                @forelse ($messages as $message)
                    <tr>
                        <td>
                            @if (in_array($message->event, [
                                'submitted',
                                'information',
                                'result',
                            ], true))
                                {{ __('appraisal::ui.sms_event_'.$message->event) }}
                            @else
                                {{ $message->event }}
                            @endif
                        </td>

                        <td>
                            <bdi dir="ltr">
                                {{ $message->appraisalCase?->tracking ?? '—' }}
                            </bdi>
                        </td>

                        <td>
                            <bdi dir="ltr">
                                {{ \App\Support\MobileNumber::display($message->mobile) }}
                            </bdi>
                        </td>

                        <td>
                            @include('appraisal::message-status-badge', [
                                'status' => $message->status,
                            ])
                        </td>

                        <td>{{ $message->attempts }}</td>

                        <td>
                            @if (in_array(
                                $message->status,
                                ['failed', 'uncertain'],
                                true
                            ))
                                <div class="ui-row-actions">
                                    <form
                                        method="POST"
                                        action="{{ route(
                                            'panel.appraisal.messages.retry',
                                            $message
                                        ) }}"
                                    >
                                        @csrf

                                        <button
                                            type="submit"
                                            class="ui-row-action"
                                        >
                                            {{ __('appraisal::ui.retry') }}
                                        </button>
                                    </form>
                                </div>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            {{ __('appraisal::ui.empty_messages') }}
                        </td>
                    </tr>
                @endforelse
            </x-ui.table>

            <x-ui.pagination :paginator="$messages" />
        </x-ui.page>
    </div>
@endsection