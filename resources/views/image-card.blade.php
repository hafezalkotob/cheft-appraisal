@php
    $cardImages = $case->media->where('category', $category);

    $requiredCard = in_array(
        $category,
        \Cheft\Appraisal\ImageCategories::required(),
        true
    );

    $hasImages = $cardImages->isNotEmpty();

    $mediaRoute = $staff
        ? 'panel.appraisal.media'
        : 'appraisal.media';
@endphp

<section
    @class([
        'ap-upload-card',
        'has-images' => $hasImages,
    ])
    data-image-card="{{ $category }}"
    data-required="{{ $requiredCard ? 'true' : 'false' }}"
    data-count-template="{{ __('appraisal::images.count') }}"
    data-empty-text="{{ __('appraisal::images.empty') }}"
    data-missing-text="{{ __('appraisal::images.missing') }}"
    data-completed-text="{{ __('appraisal::images.completed') }}"
    data-choose-text="{{ __('appraisal::images.choose') }}"
    data-more-text="{{ __('appraisal::images.add_more') }}"
    data-primary-text="{{ __('appraisal::images.set_primary') }}"
>
    <header class="ap-upload-card-header">
        <div class="ap-upload-card-intro">
            <h3>
                {{ \Cheft\Appraisal\ImageCategories::label($category) }}
            </h3>

            <p class="ap-upload-hint">
                {{ __('appraisal::images.hints.'.$category) }}
            </p>
        </div>

        <div class="ap-upload-card-meta">
            <span @class([
                'ap-upload-badge',
                'ap-upload-badge-required' => $requiredCard,
            ])>
                {{ __('appraisal::images.'.(
                    $requiredCard ? 'required' : 'optional'
                )) }}
            </span>

            @if ($requiredCard)
                <span
                    class="ap-upload-completed"
                    data-image-completed
                    @unless ($hasImages) hidden @endunless
                >
                    {{ __('appraisal::images.completed') }}
                </span>
            @endif

            <span class="ap-upload-count" data-image-count>
                {{ $hasImages
                    ? __('appraisal::images.count', [
                        'count' => $cardImages->count(),
                    ])
                    : __('appraisal::images.empty') }}
            </span>
        </div>
    </header>

    <div class="ap-card-gallery" data-gallery>
        @foreach ($cardImages as $media)
            <figure @class([
                'ap-photo-card',
                'is-primary' => $media->is_primary,
            ]) data-media="{{ $media->id }}">
                <a
                    class="ap-photo-preview"
                    href="{{ route($mediaRoute, $media) }}"
                    target="_blank"
                    rel="noopener"
                >
                    <img
                        src="{{ route($mediaRoute, [
                            'media' => $media->id,
                            'thumb' => 1,
                        ]) }}"
                        alt="{{ $media->name }}"
                        loading="lazy"
                    >

                    @if ($media->is_primary)
                        <span class="ap-photo-primary">
                            {{ __('appraisal::ui.primary_image') }}
                        </span>
                    @endif
                </a>

                <figcaption>
                    <span class="ap-image-name" title="{{ $media->name }}">
                        {{ $media->name }}
                    </span>
                </figcaption>

                @if ($editable)
                    <div class="ap-photo-actions">
                        @if ($category === 'front' && ! $media->is_primary)
                            <button
                                type="button"
                                class="ap-photo-action"
                                data-image-action="primary"
                                data-url="{{ route('appraisal.media.primary', $media) }}"
                            >
                                {{ __('appraisal::images.set_primary') }}
                            </button>
                        @endif

                        <button
                            type="button"
                            class="ap-photo-action ap-photo-action-danger"
                            data-image-action="delete"
                            data-url="{{ route('appraisal.media.delete', $media) }}"
                            aria-label="{{ __('appraisal::ui.delete_image') }}: {{ $media->name }}"
                        >
                            <svg
                                viewBox="0 0 24 24"
                                width="15"
                                height="15"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6M14 10v6" />
                            </svg>

                            {{ __('appraisal::ui.delete_image') }}
                        </button>
                    </div>
                @endif
            </figure>
        @endforeach
    </div>

    @if ($editable)
        <div
            class="ap-upload-zone"
            data-dropzone
            tabindex="0"
            role="button"
            aria-label="{{ __('appraisal::images.choose') }} — {{ \Cheft\Appraisal\ImageCategories::label($category) }}"
        >
            <span class="ap-upload-plus" aria-hidden="true">+</span>

            <strong data-upload-label>
                {{ __('appraisal::images.'.(
                    $hasImages ? 'add_more' : 'choose'
                )) }}
            </strong>

            <span class="ap-upload-zone-hint">
                {{ __('appraisal::images.drop') }}
            </span>

            <input
                type="file"
                accept="image/jpeg,image/png,image/webp"
                multiple
                hidden
                data-file-input
            >
        </div>

        <progress
            data-progress
            max="100"
            value="0"
            aria-label="{{ \Cheft\Appraisal\ImageCategories::label($category) }}"
            hidden
        ></progress>

        <p
            class="ap-upload-status"
            data-upload-status
            role="status"
            aria-live="polite"
        ></p>

        <x-ui.button
            type="button"
            variant="secondary"
            data-retry
            hidden
        >
            {{ __('appraisal::images.retry') }}
        </x-ui.button>
    @endif
</section>