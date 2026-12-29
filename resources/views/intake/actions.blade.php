@if($record['stage'] && $record['actions'] !== [])
    <x-ui.section :title="__('appraisal::intake.next_action')">
        @foreach($record['actions'] as $action)
            @php
                $needsAssignee = in_array($action, ['assign_intake','assign_technical'], true);
                $candidates = $record['candidates'][$action === 'assign_technical' ? 'technical' : 'intake'] ?? [];
                $needsReason = in_array($action, ['assign_intake','assign_technical','negative','appeal','reconsider','final_reject','withdraw'], true);
                $context = 'case:'.$record['id'].':action:'.$action;
                $recover = old('_intake_context') === $context;
            @endphp
            <form method="POST" action="{{ route('appraisal.intake.act', ['case'=>$record['id']]) }}" class="ui-form-stack">
                @csrf
                <input type="hidden" name="_intake_context" value="{{ $context }}"><input type="hidden" name="action" value="{{ $action }}">
                <input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $record['stage']['run_version']) : $record['stage']['run_version'] }}">
                <input type="hidden" name="step_version" value="{{ $recover ? old('step_version', $record['stage']['step_version']) : $record['stage']['step_version'] }}">
                <input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
                <h3 class="ui-detail-heading">{{ __('appraisal::intake.actions.'.$action) }}</h3>
                @if($action === 'negative')<p class="field-hint">{{ __('appraisal::intake.negative_hint') }}</p>@endif
                @if($action === 'final_reject')<p class="field-hint">{{ __('appraisal::intake.final_reject_hint') }}</p>@endif
                @if($action === 'withdraw')<p class="field-hint">{{ __('appraisal::intake.withdraw_hint') }}</p>@endif
                @if($needsAssignee)
                    <x-ui.select :name="'assignee_id'" :id="'assignee-'.$action" :label="__('appraisal::intake.choose_assignee')" required :disabled="$candidates === []">
                        <option value="">{{ __('appraisal::intake.choose') }}</option>
                        @foreach($candidates as $candidate)<option value="{{ $candidate['id'] }}" @selected($recover && (string)old('assignee_id') === (string)$candidate['id'])>{{ $candidate['label'] }}</option>@endforeach
                    </x-ui.select>
                    @if($candidates === [])<p>{{ __('appraisal::intake.no_assignees') }}</p>@endif
                @endif
                @if($needsReason)<x-ui.textarea name="reason" :id="'reason-'.$action" :label="__('appraisal::intake.reason')" :hint="__('appraisal::intake.reason_hint')" :value="$recover ? old('reason', '') : ''" :old-input="false" maxlength="10000" required />@endif
                <div class="ui-form-actions"><x-ui.button type="submit" :variant="$action === 'final_reject' ? 'danger' : 'secondary'" :disabled="$needsAssignee && $candidates === []">{{ __('appraisal::intake.actions.'.$action) }}</x-ui.button></div>
            </form>
        @endforeach
    </x-ui.section>
@endif
