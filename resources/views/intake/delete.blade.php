@if($record['can_delete'] ?? false)
    <x-ui.button type="button" variant="danger" :data-ui-dialog-open="'case-delete-'.$record['id']">{{ __('appraisal::intake.delete_request') }}</x-ui.button>
    @push('ui-dialogs')
        <x-ui.dialog :id="'case-delete-'.$record['id']" :title="__('appraisal::intake.delete_request')">
            <p>{{ __('appraisal::intake.delete_hint', ['tracking' => $record['tracking']]) }}</p>
            <form method="POST" action="{{ route('appraisal.intake.destroy', ['case' => $record['id']]) }}" class="ui-form-stack">
                @csrf @method('DELETE')
                <input type="hidden" name="confirmed" value="1">
                <input type="hidden" name="case_version" value="{{ $record['case_version'] }}">
                <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="ui-form-actions">
                    <x-ui.button type="submit" variant="danger">{{ __('appraisal::intake.delete_request') }}</x-ui.button>
                    <x-ui.button type="button" variant="secondary" data-ui-dialog-close>{{ __('accounts.cancel') }}</x-ui.button>
                </div>
            </form>
        </x-ui.dialog>
    @endpush
    <noscript>
        <form method="POST" action="{{ route('appraisal.intake.destroy', ['case' => $record['id']]) }}" class="ui-form-stack">
            @csrf @method('DELETE')
            <input type="hidden" name="case_version" value="{{ $record['case_version'] }}">
            <input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <x-ui.checkbox name="confirmed" :id="'case-delete-confirm-'.$record['id']" :label="__('appraisal::intake.delete_confirm')" required />
            <x-ui.button type="submit" variant="danger">{{ __('appraisal::intake.delete_request') }}</x-ui.button>
        </form>
    </noscript>
@endif
