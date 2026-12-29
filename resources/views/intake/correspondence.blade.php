<x-ui.section :title="__('appraisal::intake.tickets')">
    <p class="field-hint">{{ __('appraisal::intake.documents_hint') }}</p>
    @forelse($record['tickets'] as $ticket)
        <x-ui.record-row><a href="{{ $ticket['url'] }}">{{ $ticket['subject'] }}</a> · {{ __('tickets.'.$ticket['status']) }} @if($ticket['blocking']) · {{ __('appraisal::intake.blocking_information') }} @endif</x-ui.record-row>
    @empty<p>{{ __('appraisal::intake.no_tickets') }}</p>@endforelse
    @foreach($record['information'] as $item)
        <x-ui.section :title="__('appraisal::intake.information_requests')">
            <p>{{ __('appraisal::intake.information_states.'.$item['state']) }}</p>
            <a href="{{ $item['ticket_url'] }}">{{ __('appraisal::intake.open_ticket') }}</a>
            @if(filled($item['last_message_body'] ?? null))<p class="ui-detail-content">{{ $item['last_message_body'] }}</p>@endif
            @if($item['can_review'] && $record['stage'])
                <p class="field-hint">{{ __('appraisal::intake.information_review_hint') }}</p>
                <form method="POST" action="{{ route('appraisal.intake.information.review', ['case'=>$record['id'], 'information'=>$item['id']]) }}" class="ui-form-stack">
                    @csrf<input type="hidden" name="run_version" value="{{ $record['stage']['run_version'] }}"><input type="hidden" name="last_message_id" value="{{ $item['last_message_id'] }}"><input type="hidden" name="operation_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="ui-form-actions"><x-ui.button type="submit" name="sufficient" value="1">{{ __('appraisal::intake.information_sufficient') }}</x-ui.button><x-ui.button type="submit" name="sufficient" value="0" variant="secondary">{{ __('appraisal::intake.information_insufficient') }}</x-ui.button></div>
                </form>
            @endif
        </x-ui.section>
    @endforeach
    @if($record['can_ticket'] && $record['stage'])
        @php
            $context = 'case:'.$record['id'].':ticket';
            $recover = old('_intake_context') === $context;
        @endphp
        <form method="POST" action="{{ route('appraisal.intake.ticket', ['case'=>$record['id']]) }}" class="ui-form-stack">
            @csrf<input type="hidden" name="_intake_context" value="{{ $context }}"><input type="hidden" name="origin_id" value="{{ $record['stage']['step_id'] }}"><input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $record['stage']['run_version']) : $record['stage']['run_version'] }}"><input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
            <x-ui.input name="subject" id="case-ticket-subject" :label="__('appraisal::intake.ticket_subject')" :value="$recover ? old('subject', '') : ''" :old-input="false" maxlength="200" required />
            <x-ui.textarea name="body" id="case-ticket-body" :label="__('appraisal::intake.ticket_body')" :value="$recover ? old('body', '') : ''" :old-input="false" maxlength="10000" required />
            <input type="hidden" name="blocking" value="0"><x-ui.checkbox name="blocking" id="case-ticket-blocking" :label="__('appraisal::intake.ticket_blocking')" :checked="$recover && (bool)old('blocking')" />
            <p class="field-hint">{{ __('appraisal::intake.ticket_hint') }}</p>
            <div class="ui-form-actions"><x-ui.button type="submit" variant="secondary">{{ __('appraisal::intake.send_ticket') }}</x-ui.button></div>
        </form>
    @endif
</x-ui.section>
