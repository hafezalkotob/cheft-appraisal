<?php

namespace Cheft\Appraisal\Review;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\CommissionMember;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A commission records an explicit collective finding; no automatic majority decision. */
final class CommissionService
{
    public function __construct(private readonly CaseAccess $access, private readonly SignatureChallenges $signatures) {}

    public function create(int $caseId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $operationKey, array $input): Commission
    {
        Operations::key($operationKey);
        if (array_diff(array_keys($input), ['reason', 'chair_id', 'members'])) {
            throw ValidationException::withMessages(['input' => 'Unknown commission fields are not accepted.']);
        }
        $fingerprint = Operations::fingerprint(['command' => 'commission.create', 'case_id' => $caseId, 'actor_id' => $actorId, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedRunVersion, $expectedStepVersion, $operationKey, $input, $fingerprint): Commission {
            [$case, $run, $step] = ReviewWork::lock($caseId);
            ReviewWork::staff($case, $step, $actorId, 'appraisal.commissions.manage', false);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return Commission::where('case_id', $case->id)->findOrFail($event->data['result']['commission_id'] ?? null);
            }
            ReviewWork::active($case, $run, $step, ['technical.negative_decision', 'technical.appeal_review', 'technical.result_review']);
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            if (Commission::where('case_id', $case->id)->whereNotIn('state', ['completed', 'cancelled'])->exists()) {
                throw new DomainException('Another commission is still unfinished.');
            }
            $reason = $this->text($input['reason'] ?? null, 'reason', 10000, true);
            $chairId = $this->identifier($input['chair_id'] ?? null, 'chair_id');
            $members = $input['members'] ?? null;
            if (! is_array($members) || ! array_is_list($members) || count($members) < 2 || count($members) > 30) {
                throw ValidationException::withMessages(['members' => 'Select between two and thirty distinct qualified members.']);
            }
            $selected = [];
            foreach ($members as $entry) {
                if (! is_array($entry) || array_diff(array_keys($entry), ['user_id', 'source_report_id'])) {
                    throw ValidationException::withMessages(['members' => 'Invalid commission member.']);
                }
                $id = $this->identifier($entry['user_id'] ?? null, 'members');
                if (array_key_exists($id, $selected)) {
                    throw ValidationException::withMessages(['members' => 'Each commission member must be selected once.']);
                }
                $this->eligible($case, $id);
                $sourceId = isset($entry['source_report_id']) && $entry['source_report_id'] !== '' ? $this->identifier($entry['source_report_id'], 'source_report_id') : null;
                if ($sourceId !== null) {
                    $source = ReportVersion::where('case_id', $case->id)->where('run_id', $run->id)->where('author_id', $id)->where('state', 'signed')->whereNotNull('signed_at')->findOrFail($sourceId);
                    if (! $source->signature()->where('user_id', $id)->exists()) {
                        throw new DomainException('A source report requires its author signature.');
                    }
                }
                $selected[$id] = $sourceId;
            }
            if (! array_key_exists($chairId, $selected) || ! $this->access->isAllowed($chairId, 'appraisal.commissions.sign', $case, $step)
                || ! $this->access->isAllowed($chairId, 'appraisal.workflow.advance', $case, $step)) {
                throw ValidationException::withMessages(['chair_id' => 'The chair must be a selected member with current signing and workflow permission.']);
            }
            $decision = Decision::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id, 'actor_id' => $actorId,
                'type' => 'review.open_commission', 'reason' => $reason, 'context' => ['chair_id' => $chairId, 'member_ids' => array_keys($selected)],
                'decided_at' => now(), 'operation_key' => 'commission:decision:'.hash('sha256', $operationKey),
            ]);
            $commission = Commission::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'sequence_no' => (int) Commission::where('case_id', $case->id)->max('sequence_no') + 1,
                'created_by' => $actorId, 'chair_id' => $chairId, 'reason' => $reason, 'state' => 'active', 'source_decision_id' => $decision->id,
            ]);
            foreach ($selected as $id => $sourceId) {
                CommissionMember::create(['commission_id' => $commission->id, 'user_id' => $id, 'source_report_id' => $sourceId]);
            }
            ReviewWork::advance($case, $run, $step, $actorId, 'open_commission', $operationKey, ['commission_id' => (int) $commission->id, 'decision_id' => (int) $decision->id, 'reason' => $reason], $chairId);
            Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'commission.created', $operationKey, $fingerprint, ['commission_id' => (int) $commission->id]);

            return $commission->refresh();
        }, 3);
    }

    public function saveMinutes(int $caseId, int $commissionId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $operationKey, array $input): CommissionMinutes
    {
        Operations::key($operationKey);
        if (array_diff(array_keys($input), ['minutes_id', 'document_token', 'body', 'conclusion', 'authenticity_result', 'valuation_rial', 'members'])) {
            throw ValidationException::withMessages(['input' => 'Unknown minutes fields are not accepted.']);
        }
        $fingerprint = Operations::fingerprint(['command' => 'commission.minutes.save', 'case_id' => $caseId, 'commission_id' => $commissionId, 'actor_id' => $actorId, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $commissionId, $actorId, $expectedRunVersion, $expectedStepVersion, $operationKey, $input, $fingerprint): CommissionMinutes {
            [$case, $run, $step] = ReviewWork::lock($caseId);
            $commission = Commission::where('case_id', $case->id)->where('run_id', $run->id)->lockForUpdate()->findOrFail($commissionId);
            $this->chair($case, $commission, $actorId, $step);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return CommissionMinutes::where('commission_id', $commission->id)->findOrFail($event->data['result']['minutes_id'] ?? null);
            }
            ReviewWork::active($case, $run, $step, ['commission.minutes']);
            $this->currentCommission($run->id, $commission);
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            $minutes = $commission->minutes()->reorder()->orderByDesc('version_no')->lockForUpdate()->first();
            if ($minutes) {
                if ($minutes->state !== 'draft' || $minutes->signed_at !== null) {
                    throw new DomainException('Signed minutes are immutable.');
                }
                if ((int) ($input['minutes_id'] ?? 0) !== (int) $minutes->id || ! is_string($input['document_token'] ?? null)
                    || ! hash_equals($this->digest($commission, $minutes), $input['document_token'])) {
                    throw ValidationException::withMessages(['document_token' => 'The minutes changed; reload before saving.']);
                }
            } elseif (! empty($input['minutes_id']) || ! empty($input['document_token'])) {
                throw ValidationException::withMessages(['document_token' => 'No draft exists for that document token.']);
            }
            $body = $this->text($input['body'] ?? null, 'body', 10000);
            $content = DocumentContent::validate([
                'conclusion' => $input['conclusion'] ?? null, 'authenticity_result' => $input['authenticity_result'] ?? null,
                'valuation_rial' => $input['valuation_rial'] ?? null, 'public_note' => $body,
            ], false);
            $snapshot = $this->snapshot($case, $commission, $actorId, $input['members'] ?? null);
            $attributes = [
                'commission_id' => $commission->id, 'body' => $body ?? '', 'conclusion' => $content['conclusion'],
                'authenticity_result' => $content['authenticity_result'], 'valuation_rial' => $content['valuation_rial'],
                'member_snapshot' => $snapshot,
            ];
            if ($minutes === null) {
                $minutes = new CommissionMinutes($attributes + ['version_no' => 1, 'state' => 'draft']);
            } else {
                $minutes->forceFill($attributes);
            }
            $minutes->content_digest = $this->digest($commission, $minutes);
            $minutes->save();
            Operations::bump($case, $run);
            Operations::record($case, $run, $step, $actorId, 'commission.minutes_saved', $operationKey, $fingerprint, ['commission_id' => (int) $commission->id, 'minutes_id' => (int) $minutes->id]);

            return $minutes->refresh();
        }, 3);
    }

    public function requestSignature(int $caseId, int $commissionId, int $minutesId, int $actorId, string $sessionId, int $expectedRunVersion, int $expectedStepVersion): SignatureChallenge
    {
        return $this->signatures->request($caseId, 'minutes', $minutesId, $actorId, $sessionId,
            function (CaseFile $case) use ($commissionId, $minutesId, $actorId, $expectedRunVersion, $expectedStepVersion): array {
                [$lockedCase, $run, $step, $commission, $minutes] = $this->prepare($case->id, $commissionId, $minutesId, $actorId);
                Operations::expect($run->lock_version, $expectedRunVersion, 'run');
                Operations::expect($step->lock_version, $expectedStepVersion, 'step');

                return $this->capacity($lockedCase, $commission, $minutes);
            });
    }

    public function sign(int $caseId, int $commissionId, int $minutesId, int $actorId, string $sessionId, string $challengeId, string $code, string $operationKey): Signature
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['command' => 'commission.minutes.sign', 'case_id' => $caseId, 'commission_id' => $commissionId, 'minutes_id' => $minutesId,
            'actor_id' => $actorId, 'session' => $this->signatures->sessionHash($sessionId), 'challenge_id' => $challengeId]);
        $prepared = null;

        return $this->signatures->confirm($caseId, 'minutes', $minutesId, $actorId, $sessionId, $challengeId, $code,
            function (CaseFile $case) use ($commissionId, $minutesId, $actorId, $operationKey, $fingerprint, &$prepared): array {
                if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                    $commission = Commission::where('case_id', $case->id)->lockForUpdate()->findOrFail($commissionId);
                    $this->chair($case, $commission, $actorId);
                    $minutes = CommissionMinutes::where('commission_id', $commission->id)->lockForUpdate()->findOrFail($minutesId);
                    if ((int) ($event->data['result']['minutes_id'] ?? 0) !== $minutesId || $minutes->state !== 'signed') {
                        throw new DomainException('The recorded operation does not match these minutes.');
                    }

                    return $this->capacity($case, $commission, $minutes);
                }
                $prepared = $this->prepare($case->id, $commissionId, $minutesId, $actorId);

                return $this->capacity($prepared[0], $prepared[3], $prepared[4]);
            }, function (Signature $signature) use ($actorId, $operationKey, $fingerprint, &$prepared): void {
                if ($prepared === null) {
                    throw new DomainException('A finalized signing operation cannot be executed again.');
                }
                [$case, $run, $step, $commission, $minutes] = $prepared;
                $minutes->forceFill(['state' => 'signed', 'signed_at' => $signature->signed_at])->save();
                $commission->forceFill(['state' => 'completed'])->save();
                app(ResultService::class)->signedMinutes($minutes, $actorId, $operationKey);
                Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'commission.minutes_signed', $operationKey, $fingerprint,
                    ['commission_id' => (int) $commission->id, 'minutes_id' => (int) $minutes->id, 'signature_id' => (int) $signature->id]);
            });
    }

    /** Public only for explicit presentation of a draft concurrency token. */
    public function digest(Commission $commission, CommissionMinutes $minutes): string
    {
        return DocumentContent::digest([
            'type' => 'commission_minutes', 'case_id' => (int) $commission->case_id, 'run_id' => (int) $commission->run_id,
            'commission_id' => (int) $commission->id, 'sequence_no' => (int) $commission->sequence_no, 'chair_id' => (int) $commission->chair_id,
            'reason' => $commission->reason, 'source_decision_id' => (int) $commission->source_decision_id,
            'version_no' => (int) $minutes->version_no, 'body' => $minutes->body,
            'conclusion' => $minutes->conclusion, 'authenticity_result' => $minutes->authenticity_result,
            'valuation_rial' => $minutes->valuation_rial, 'member_snapshot' => $minutes->member_snapshot,
        ]);
    }

    private function prepare(int $caseId, int $commissionId, int $minutesId, int $actorId): array
    {
        [$case, $run, $step] = ReviewWork::lock($caseId);
        ReviewWork::active($case, $run, $step, ['commission.minutes']);
        $commission = Commission::where('case_id', $case->id)->where('run_id', $run->id)->lockForUpdate()->findOrFail($commissionId);
        $this->chair($case, $commission, $actorId, $step);
        $this->currentCommission($run->id, $commission);
        $minutes = CommissionMinutes::where('commission_id', $commission->id)->lockForUpdate()->findOrFail($minutesId);
        if ($minutes->state !== 'draft' || $minutes->signed_at !== null || $minutes->signature()->exists()
            || (int) $commission->minutes()->max('version_no') !== (int) $minutes->version_no) {
            throw new DomainException('Only the current unsigned minutes can be signed.');
        }
        DocumentContent::validate(['conclusion' => $minutes->conclusion, 'authenticity_result' => $minutes->authenticity_result,
            'valuation_rial' => $minutes->valuation_rial, 'public_note' => $minutes->body], true);
        $this->text($minutes->body, 'body', 10000, true);
        $entries = array_map(fn (array $member): array => ['user_id' => $member['user_id'], 'opinion' => $member['opinion'], 'note' => $member['note']], $minutes->member_snapshot['members'] ?? []);
        $snapshot = $this->snapshot($case, $commission, $actorId, $entries);
        foreach ($snapshot['members'] as $member) {
            if ($member['opinion'] === null) {
                throw ValidationException::withMessages(['members' => 'Record an explicit opinion for every commission member.']);
            }
        }
        if (! hash_equals(DocumentContent::digest($snapshot), DocumentContent::digest($minutes->member_snapshot))
            || ! is_string($minutes->content_digest) || ! hash_equals($minutes->content_digest, $this->digest($commission, $minutes))) {
            throw new DomainException('The minutes or their member snapshot changed; save the draft again.');
        }

        return [$case, $run, $step, $commission, $minutes];
    }

    private function capacity(CaseFile $case, Commission $commission, CommissionMinutes $minutes): array
    {
        return ['digest' => $this->digest($commission, $minutes), 'capacity' => [
            'type' => 'commission_chair', 'case_id' => (int) $case->id, 'run_id' => (int) $commission->run_id,
            'commission_id' => (int) $commission->id, 'chair_id' => (int) $commission->chair_id,
            'member_ids' => array_column($minutes->member_snapshot['members'] ?? [], 'user_id'),
        ]];
    }

    private function currentCommission(int $runId, Commission $commission): void
    {
        if ($commission->state !== 'active' || (int) Commission::where('run_id', $runId)->max('sequence_no') !== (int) $commission->sequence_no) {
            throw new DomainException('This commission is no longer the current active commission.');
        }
    }

    private function chair(CaseFile $case, Commission $commission, int $actorId, ?StepInstance $step = null): void
    {
        if ($actorId !== (int) $commission->chair_id || (int) $case->user_id === $actorId
            || ! $this->access->isAllowed($actorId, 'appraisal.commissions.sign', $case, $step)
            || ! $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step)
            || ! $commission->members()->where('user_id', $actorId)->exists()) {
            throw new AuthorizationException('Only the currently authorized commission chair may record or sign these minutes.');
        }
        $this->eligible($case, $actorId);
        if ($step && (int) $step->assigned_to !== $actorId) {
            throw new AuthorizationException('The current commission task is not assigned to its chair.');
        }
    }

    private function snapshot(CaseFile $case, Commission $commission, int $actorId, mixed $entries): array
    {
        $members = $commission->members()->orderBy('user_id')->lockForUpdate()->get();
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) !== $members->count()) {
            throw ValidationException::withMessages(['members' => 'Include each selected commission member explicitly.']);
        }
        $opinions = [];
        foreach ($entries as $entry) {
            if (! is_array($entry) || array_diff(array_keys($entry), ['user_id', 'opinion', 'note'])) {
                throw ValidationException::withMessages(['members' => 'Invalid member opinion.']);
            }
            $id = $this->identifier($entry['user_id'] ?? null, 'members');
            $opinion = $entry['opinion'] ?? null;
            $opinion = $opinion === '' ? null : $opinion;
            if (isset($opinions[$id]) || ! $members->contains('user_id', $id) || ! in_array($opinion, [null, 'positive', 'negative', 'inconclusive', 'abstain'], true)) {
                throw ValidationException::withMessages(['members' => 'Member opinions must match the selected members exactly.']);
            }
            $opinions[$id] = ['opinion' => $opinion, 'note' => $this->text($entry['note'] ?? null, 'members', 10000)];
        }
        $snapshot = [];
        foreach ($members as $member) {
            $user = $this->eligible($case, (int) $member->user_id);
            $opinion = $opinions[(int) $member->user_id];
            $snapshot[] = [
                'user_id' => (int) $member->user_id, 'name' => (string) $user->name, 'source_report_id' => $member->source_report_id === null ? null : (int) $member->source_report_id,
                'opinion' => $opinion['opinion'], 'note' => $opinion['note'], 'recorded_by' => $actorId,
            ];
            if ($member->opinion !== $opinion['opinion'] || $member->note !== $opinion['note'] || (int) $member->recorded_by !== $actorId) {
                $member->forceFill($opinion + ['recorded_by' => $actorId])->save();
            }
        }

        return ['commission_reason' => $commission->reason, 'chair_id' => (int) $commission->chair_id, 'members' => $snapshot];
    }

    private function eligible(CaseFile $case, int $userId): User
    {
        $user = User::find($userId);
        if (! $user || $userId === (int) $case->user_id || $user->isRestricted()
            || ! CategoryExpert::where('category_id', $case->category_id)->where('user_id', $userId)->where('active', true)->exists()
            || ! $this->access->isAllowed($userId, 'appraisal.technical.review', $case)
            || ! $this->access->isAllowed($userId, 'appraisal.cases.view', $case)) {
            throw ValidationException::withMessages(['members' => 'Every commission member must be an active qualified technical expert.']);
        }

        return $user;
    }

    private function identifier(mixed $value, string $field): int
    {
        if ((! is_int($value) && (! is_string($value) || ! ctype_digit($value))) || (int) $value < 1 || (string) (int) $value !== (string) $value) {
            throw ValidationException::withMessages([$field => 'A valid identifier is required.']);
        }

        return (int) $value;
    }

    private function text(mixed $value, string $field, int $maximum, bool $required = false): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw ValidationException::withMessages([$field => 'Plain text is required.']);
        }
        $value = $value === null ? null : trim($value);
        if (($required && ($value === null || $value === '')) || ($value !== null && mb_strlen($value) > $maximum)) {
            throw ValidationException::withMessages([$field => 'Provide a complete explanation within the allowed length.']);
        }

        return $value === '' ? null : $value;
    }
}
