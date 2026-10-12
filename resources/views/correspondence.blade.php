@php
    $activeConversation = in_array(
        $case->status,
        ['assigned', 'reviewing', 'needs_information'],
        true
    );

    $canSend = $activeConversation && (
        ! $staff
        || app(\Cheft\Appraisal\Services\Workflow::class)
            ->canReview(auth()->user(), $case)
    );

    $storeRoute = $staff
        ? 'panel.appraisal.correspondences.store'
        : 'appraisal.correspondences.store';

    $downloadRoute = $staff
        ? 'panel.appraisal.correspondence-files.download'
        : 'appraisal.correspondence-files.download';
@endphp

<section class="ap-card ap-correspondence">
    <h2 class="ap-corr-heading">
        {{ __('appraisal::correspondence.title') }}
    </h2>

    <div class="ap-corr-thread">
        @forelse ($case->correspondences as $message)
            <article @class([
                'ap-corr-message',
                'ap-corr-message-expert' => $message->sender_type === 'expert',
                'ap-corr-message-request' => $message->kind === 'information_request',
            ])>
                <header class="ap-corr-message-header">
                    <div class="ap-corr-author">
                        <strong>{{ $message->sender_name }}</strong>

                        <span class="ap-corr-role">
                            {{ __('appraisal::correspondence.'.(
                                $message->sender_type === 'expert'
                                    ? 'expert'
                                    : 'applicant'
                            )) }}
                        </span>
                    </div>

                    <time datetime="{{ $message->created_at->toIso8601String() }}">
                        {{ app(\App\Support\DatePresenter::class)
                            ->dateTime($message->created_at) }}
                    </time>
                </header>

                @if ($message->kind === 'information_request')
                    <p class="ap-corr-request-label">
                        {{ __('appraisal::correspondence.information_request') }}
                    </p>
                @endif

                <p class="ap-corr-body">{{ $message->body }}</p>

                @if ($message->files->isNotEmpty())
                    <ul class="ap-corr-files">
                        @foreach ($message->files as $file)
                            <li>
                                <a
                                    href="{{ route($downloadRoute, $file) }}"
                                    title="{{ $file->name }}"
                                >
                                    <span class="ap-corr-file-name">
                                        {{ $file->name }}
                                    </span>

                                    <bdi class="ap-corr-file-size" dir="ltr">
                                        {{ number_format($file->bytes / 1024, 0) }} KB
                                    </bdi>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </article>
        @empty
            <p class="ap-corr-empty">
                {{ __('appraisal::correspondence.empty') }}
            </p>
        @endforelse
    </div>

    @if ($canSend)
        <form
            class="ap-corr-form ui-form-stack"
            method="POST"
            enctype="multipart/form-data"
            action="{{ route($storeRoute, $case) }}"
            data-correspondence-form
            data-limit-text="{{ __('appraisal::correspondence.too_many_files') }}"
            data-size-text="{{ __('appraisal::correspondence.file_too_large') }}"
            data-remove-text="{{ __('appraisal::correspondence.remove_file') }}"
        >
            @csrf

            <h3>{{ __('appraisal::correspondence.new_message') }}</h3>

            <x-ui.textarea
                id="correspondence-body"
                name="body"
                :label="__('appraisal::correspondence.body')"
                :hint="__('appraisal::correspondence.attachment_hint')"
                :value="old('body', old('information_note', ''))"
                maxlength="10000"
                rows="5"
                required
            />

            <div
                class="ap-corr-drop"
                data-correspondence-drop
                tabindex="0"
                role="button"
                aria-label="{{ __('appraisal::correspondence.choose_files') }}"
            >
                {{ __('appraisal::correspondence.choose_files') }}

                <input
                    type="file"
                    name="attachments[]"
                    accept="image/jpeg,image/png,image/webp,application/pdf"
                    multiple
                    hidden
                    data-correspondence-input
                >
            </div>

            <ul
                class="ap-corr-selected-files"
                data-correspondence-files
            ></ul>

            <p
                class="ap-corr-file-error"
                data-correspondence-error
                role="alert"
            ></p>

            <div class="ui-form-actions">
                <x-ui.button type="submit">
                    {{ __('appraisal::correspondence.send') }}
                </x-ui.button>

                @if ($staff)
                    <x-ui.button
                        type="submit"
                        variant="secondary"
                        :formaction="route('panel.appraisal.information', $case)"
                    >
                        {{ __('appraisal::correspondence.request_information') }}
                    </x-ui.button>
                @endif
            </div>
        </form>
    @elseif ($case->status === 'finalized')
        <p class="ap-corr-help">
            {{ __('appraisal::correspondence.closed') }}
        </p>
    @elseif ($case->status === 'submitted')
        <p class="ap-corr-help">
            {{ __('appraisal::correspondence.waiting') }}
        </p>
    @endif
</section>