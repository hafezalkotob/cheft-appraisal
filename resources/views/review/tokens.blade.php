@php($recover = old('_review_context') === $context)
@csrf
<input type="hidden" name="_review_context" value="{{ $context }}">
<input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $record['stage']['run_version']) : $record['stage']['run_version'] }}">
<input type="hidden" name="step_version" value="{{ $recover ? old('step_version', $record['stage']['step_version']) : $record['stage']['step_version'] }}">
<input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
