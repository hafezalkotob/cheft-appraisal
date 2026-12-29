@csrf
<input type="hidden" name="_custody_context" value="{{ $context }}">
<input type="hidden" name="run_version" value="{{ $recover ? old('run_version', $custody['run_version']) : $custody['run_version'] }}">
<input type="hidden" name="operation_key" value="{{ $recover ? old('operation_key', (string) \Illuminate\Support\Str::uuid()) : (string) \Illuminate\Support\Str::uuid() }}">
