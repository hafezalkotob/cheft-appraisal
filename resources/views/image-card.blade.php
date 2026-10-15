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
    $uploaderItems = $cardImages->map(fn ($media) => [
        'id' => $media->id,
        'name' => $media->name,
        'size' => (int) $media->bytes,
        'mime' => $media->mime,
        'url' => route($mediaRoute, $media),
        'previewUrl' => route($mediaRoute, ['media' => $media->id, 'thumb' => 1]),
        'primary' => (bool) $media->is_primary,
        'data' => $editable ? [
            'deleteUrl' => route('appraisal.media.delete', $media),
            'primaryUrl' => route('appraisal.media.primary', $media),
        ] : [],
    ])->values()->all();
@endphp

<section
    @class([
        'ap-upload-card',
        'ui-upload-field',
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
            <h3 class="ui-upload-field__label">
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

    <x-ui.file-uploader
        :id="'appraisal-images-'.$category"
        :label="\Cheft\Appraisal\ImageCategories::label($category)"
        :limits="__('appraisal::ui.image_limits', ['count' => $maxImages, 'size' => round($maxImageKb / 1024, 2)])"
        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
        :max-files="$maxImages"
        :max-bytes="$maxImageKb * 1024"
        :items="$uploaderItems"
        :read-only="! $editable"
        :hide-heading="true"
    />
</section>
