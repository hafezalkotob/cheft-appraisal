@php
    $requiredCategories = \Cheft\Appraisal\ImageCategories::required();

    $optionalCategories = array_values(array_diff(
        \Cheft\Appraisal\ImageCategories::keys(),
        $requiredCategories
    ));

    $completedCount = count(array_filter(
        $requiredCategories,
        fn ($category) => $case->media
            ->where('category', $category)
            ->isNotEmpty()
    ));

    $maxImages = (int) \App\Models\Setting::valueFor(
        'appraisal',
        'max_images',
        (string) config('appraisal.max_images', 12)
    );

    $maxImageKb = (int) \App\Models\Setting::valueFor(
        'appraisal',
        'max_image_kb',
        (string) config('appraisal.max_image_kb', 20480)
    );

    $hasOptionalImages = $case->media
        ->whereIn('category', $optionalCategories)
        ->isNotEmpty();
@endphp

<section
    class="ap-card ap-image-upload"
    data-images
    data-max-files="{{ $maxImages }}"
    data-upload="{{ route('appraisal.upload', $case) }}"
    data-completion-template="{{ __('appraisal::images.completion') }}"
>
    <header class="ap-images-heading">
        <h2>{{ __('appraisal::ui.artwork_images') }}</h2>

        <p data-image-completion aria-live="polite">
            {{ __('appraisal::images.completion', [
                'count' => $completedCount,
                'total' => count($requiredCategories),
            ]) }}
        </p>
    </header>

    @if ($editable)
        <p class="ap-upload-hint">
            {{ __('appraisal::ui.image_limits', [
                'count' => $maxImages,
                'size' => round($maxImageKb / 1024, 2),
            ]) }}
        </p>

        <noscript>
            <x-ui.alert type="error">
                {{ __('appraisal::ui.upload_requires_js') }}
            </x-ui.alert>
        </noscript>
    @endif

    <div class="ap-upload-grid">
        @foreach ($requiredCategories as $category)
            @include('appraisal::image-card')
        @endforeach
    </div>

    <details
        class="ap-upload-additional"
        @if ($hasOptionalImages) open @endif
    >
        <summary>{{ __('appraisal::images.additional') }}</summary>

        <div class="ap-upload-grid">
            @foreach ($optionalCategories as $category)
                @include('appraisal::image-card')
            @endforeach
        </div>
    </details>
</section>