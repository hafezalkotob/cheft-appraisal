<?php

namespace Cheft\Appraisal\Intake;

use Cheft\Appraisal\Models\Next\CaseEvent;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use DomainException;
use Illuminate\Validation\ValidationException;

/** Shared database-only command rules; callers hold the case lock before writing. */
final class Operations
{
    public static function key(string $key): void
    {
        if (strlen($key) > 100 || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/', $key)) {
            throw ValidationException::withMessages(['operation_key' => 'A stable operation key is required.']);
        }
    }

    public static function fingerprint(array $payload): string
    {
        $canonical = function (mixed $value, int $depth = 0) use (&$canonical): mixed {
            if ($depth > 20 || is_object($value) || is_resource($value)) {
                throw ValidationException::withMessages(['input' => 'Only bounded JSON data is accepted.']);
            }
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }
                foreach ($value as $key => $item) {
                    $value[$key] = $canonical($item, $depth + 1);
                }
            }

            return $value;
        };
        try {
            $json = json_encode($canonical($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['input' => 'Invalid JSON input.']);
        }
        if (strlen($json) > 262144) {
            throw ValidationException::withMessages(['input' => 'The input is too large.']);
        }

        return hash('sha256', $json);
    }

    public static function lockRun(int $runId): array
    {
        $reference = WorkflowRun::findOrFail($runId);
        $case = CaseFile::query()->lockForUpdate()->findOrFail($reference->case_id);
        $run = WorkflowRun::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($runId);

        return [$case, $run];
    }

    public static function lockStep(int $id): array
    {
        $reference = StepInstance::findOrFail($id);
        [$case, $run] = self::lockRun((int) $reference->run_id);
        $step = StepInstance::query()->where('run_id', $run->id)->lockForUpdate()->findOrFail($id);

        return [$case, $run, $step];
    }

    public static function expect(mixed $actual, int $expected, string $name = 'record'): void
    {
        if ($expected < 0 || (int) $actual !== $expected) {
            throw ValidationException::withMessages(['version' => 'The '.$name.' changed; reload before retrying.']);
        }
    }

    public static function replay(CaseFile $case, string $key, string $fingerprint): ?CaseEvent
    {
        $event = CaseEvent::query()->where('operation_key', $key)->first();
        if ($event && ((int) $event->case_id !== (int) $case->id || ! hash_equals($fingerprint, (string) ($event->data['fingerprint'] ?? '')))) {
            throw new DomainException('This operation key belongs to a different request.');
        }

        return $event;
    }

    public static function record(CaseFile $case, ?WorkflowRun $run, ?StepInstance $step, int $actorId, string $kind, string $key, string $fingerprint, array $result, array $metadata = []): CaseEvent
    {
        return CaseEvent::create([
            'case_id' => $case->id, 'run_id' => $run?->id, 'step_instance_id' => $step?->id,
            'actor_id' => $actorId, 'sequence_no' => (int) CaseEvent::where('case_id', $case->id)->max('sequence_no') + 1,
            'kind' => $kind, 'operation_key' => $key, 'occurred_at' => now(),
            'data' => ['fingerprint' => $fingerprint, 'result' => $result, 'metadata' => $metadata],
        ]);
    }

    public static function bump(CaseFile $case, ?WorkflowRun $run = null): void
    {
        if ($run) {
            $run->forceFill(['lock_version' => (int) $run->lock_version + 1])->save();
        }
        $case->forceFill(['lock_version' => (int) $case->lock_version + 1])->save();
    }
}
