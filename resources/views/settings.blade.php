<x-ui.section :title="__('appraisal::ui.settings_title')">
    <p>{{ __('appraisal::definitions.category_form_hint') }}</p>
    <div class="ui-form-actions">
        <x-ui.button :href="route('panel.appraisal.categories')" variant="secondary">{{ __('appraisal::flow.categories') }}</x-ui.button>
        @can('appraisal.definitions.view')<x-ui.button :href="route('panel.appraisal.definitions.index')" variant="secondary">{{ __('appraisal::definitions.title') }}</x-ui.button>@endcan
    </div>
    <form method="POST" action="{{ route('panel.appraisal.settings') }}" class="ui-form-stack">
        @csrf
        <x-ui.input name="max_images" type="number" min="1" max="30" :label="__('appraisal::ui.settings_max_images')" :value="$settings['max_images'] ?? config('appraisal.max_images')" required />
        <x-ui.input name="max_image_kb" type="number" min="512" max="51200" :label="__('appraisal::ui.settings_max_image_kb')" :value="$settings['max_image_kb'] ?? config('appraisal.max_image_kb')" required />
        <x-ui.input name="registration_fee" type="number" min="0" :label="__('appraisal::flow.registration_fee')" :value="$settings['registration_fee'] ?? 0" required />
        <x-ui.input name="visit_fee" type="number" min="0" :label="__('appraisal::flow.visit_fee')" :value="$settings['visit_fee'] ?? 0" required />
        <div class="ui-form-actions"><x-ui.button type="submit" :disabled="!$canUpdate">{{ __('appraisal::flow.save') }}</x-ui.button></div>
    </form>
</x-ui.section>
