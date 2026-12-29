<?php

namespace Cheft\Appraisal\Operations;

use App\Models\User;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\Artwork;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\ReleaseAuthorization;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A physical custody ledger. Main-work completion never creates or removes a movement. */
final class CustodyService
{
    private const OPEN = ['ready', 'waiting', 'in_progress', 'suspended'];

    public function __construct(private readonly CaseAccess $access) {}

    public function receive(int $caseId, int $actorId, int $expectedRunVersion, string $key, array $data): CustodyMovement
    {
        $facts = $this->facts($data, true);
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.receive', 'case_id' => $caseId, 'actor_id' => $actorId, 'data' => $facts]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedRunVersion, $key, $facts, $fingerprint): CustodyMovement {
            [$case, $run, $artwork] = $this->lockCase($caseId);
            $this->authorize($actorId, 'appraisal.custody.receive', $case);
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return CustodyMovement::findOrFail($event->data['result']['movement_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if ($artwork->active_custody_session_id !== null || CustodySession::where('artwork_id', $artwork->id)->whereNull('closed_at')->exists()) {
                throw new DomainException('The artwork already has an open custody session. Reuse its receipt.');
            }
            $session = CustodySession::create([
                'artwork_id' => $artwork->id, 'origin_case_id' => $case->id, 'received_at' => $facts['occurred_at'],
                'current_location' => $facts['location'], 'custodian_id' => $actorId, 'state' => 'held',
            ]);
            $artwork->forceFill(['active_custody_session_id' => $session->id])->save();
            $movement = $this->movement($session, $actorId, 'receipt', $key, $facts);
            $discrepancy = $facts['condition']['has_discrepancy']
                ? $this->discrepancy($case, $run, $session, $actorId, (int) $facts['discrepancy_assignee_id'], $facts['discrepancy_description'], $movement, $key)
                : null;
            Operations::bump($case, $run);
            Operations::record($case, $run, null, $actorId, 'custody.received', $key, $fingerprint,
                ['movement_id' => $movement->id, 'custody_session_id' => $session->id, 'discrepancy_id' => $discrepancy?->id]);

            return $movement;
        }, 3);
    }

    public function authorizeRelease(int $sessionId, int $actorId, int $expectedRunVersion, string $key, array $data): ReleaseAuthorization
    {
        $data = Validator::make($data, [
            'kind' => ['sometimes', 'in:final'],
            'recipient_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'recipient' => ['required', 'array:name,reference'], 'recipient.name' => ['required', 'string', 'max:150'],
            'recipient.reference' => ['required', 'string', 'max:150'], 'reason' => ['required', 'string', 'max:10000'],
            'valid_until' => ['required', 'date'],
        ])->validate();
        $data['recipient'] = $this->party($data['recipient']);
        $data['valid_until'] = CarbonImmutable::parse($data['valid_until'])->utc()->toIso8601String();
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.authorize_release', 'session_id' => $sessionId, 'actor_id' => $actorId, 'data' => $data]);

        return DB::transaction(function () use ($sessionId, $actorId, $expectedRunVersion, $key, $data, $fingerprint): ReleaseAuthorization {
            [$case, $run, , $session] = $this->lockSession($sessionId);
            $this->authorize($actorId, 'appraisal.custody.authorize_release', $case);
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return ReleaseAuthorization::findOrFail($event->data['result']['authorization_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            $this->held($session);
            if (CarbonImmutable::parse($data['valid_until'])->lte(now())) {
                throw ValidationException::withMessages(['valid_until' => 'The release authorization must expire in the future.']);
            }
            if (ReleaseAuthorization::where('custody_session_id', $session->id)->where('state', 'active')->exists()) {
                throw new DomainException('An active release authorization already exists; revoke it before replacing it.');
            }
            $authorization = ReleaseAuthorization::create([
                'custody_session_id' => $session->id, 'kind' => 'final', 'authorized_by' => $actorId,
                'recipient_user_id' => $data['recipient_user_id'] ?? null, 'recipient_snapshot' => $data['recipient'],
                'reason' => trim($data['reason']), 'valid_until' => $data['valid_until'], 'state' => 'active',
            ]);
            $side = $this->side($case, $run, 'custody.return_coordination', (int) $session->custodian_id,
                ['custody_session_id' => $session->id, 'authorization_id' => $authorization->id], $key);
            Operations::bump($case, $run);
            Operations::record($case, $run, $side, $actorId, 'custody.release_authorized', $key, $fingerprint,
                ['authorization_id' => $authorization->id, 'custody_session_id' => $session->id]);

            return $authorization;
        }, 3);
    }

    public function revokeRelease(int $authorizationId, int $actorId, int $expectedRunVersion, string $key, string $reason): ReleaseAuthorization
    {
        $reason = $this->text($reason, 'reason');
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.revoke_release', 'authorization_id' => $authorizationId, 'actor_id' => $actorId, 'reason' => $reason]);

        return DB::transaction(function () use ($authorizationId, $actorId, $expectedRunVersion, $key, $reason, $fingerprint): ReleaseAuthorization {
            $reference = ReleaseAuthorization::findOrFail($authorizationId);
            [$case, $run, , $session] = $this->lockSession((int) $reference->custody_session_id);
            $this->authorize($actorId, 'appraisal.custody.authorize_release', $case);
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return ReleaseAuthorization::findOrFail($event->data['result']['authorization_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            $authorization = ReleaseAuthorization::query()->lockForUpdate()->findOrFail($authorizationId);
            if ($authorization->state !== 'active' || $authorization->used_at !== null) {
                throw new DomainException('Only an unused active authorization can be revoked.');
            }
            $authorization->forceFill(['state' => 'revoked'])->save();
            $this->finishSides($run, 'custody.return_coordination', ['authorization_id' => $authorization->id], 'cancelled', ['reason' => $reason]);
            Operations::bump($case, $run);
            Operations::record($case, $run, null, $actorId, 'custody.release_revoked', $key, $fingerprint,
                ['authorization_id' => $authorization->id, 'custody_session_id' => $session->id], ['reason' => $reason]);

            return $authorization;
        }, 3);
    }

    public function release(int $sessionId, int $authorizationId, int $actorId, int $expectedRunVersion, string $key, array $data): CustodyMovement
    {
        $facts = $this->facts($data, false);
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.release', 'session_id' => $sessionId, 'authorization_id' => $authorizationId, 'actor_id' => $actorId, 'data' => $facts]);

        return DB::transaction(function () use ($sessionId, $authorizationId, $actorId, $expectedRunVersion, $key, $facts, $fingerprint): CustodyMovement {
            [$case, $run, $artwork, $session] = $this->lockSession($sessionId);
            $this->authorize($actorId, 'appraisal.custody.release', $case);
            $this->custodian($actorId, $case, $session);
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return CustodyMovement::findOrFail($event->data['result']['movement_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            $this->held($session);
            $authorization = ReleaseAuthorization::query()->where('custody_session_id', $session->id)->lockForUpdate()->findOrFail($authorizationId);
            if ($authorization->kind !== 'final' || $authorization->state !== 'active' || $authorization->used_at !== null
                || $authorization->valid_until === null
                || $authorization->valid_until->lt($facts['occurred_at'])
                || CarbonImmutable::parse($facts['occurred_at'])->lt($authorization->created_at)
                || CarbonImmutable::parse($facts['occurred_at'])->lt($session->received_at)) {
                throw new DomainException('A current unused final-release authorization is required.');
            }
            if ($this->party($authorization->recipient_snapshot) !== $facts['receiver']) {
                throw ValidationException::withMessages(['receiver' => 'The actual recipient must match the authorized recipient.']);
            }
            $movement = $this->movement($session, $actorId, 'final_return', $key, $facts, $authorization);
            $authorization->forceFill(['state' => 'used', 'used_at' => $facts['occurred_at']])->save();
            $session->forceFill(['state' => 'returned', 'closed_at' => $facts['occurred_at'], 'current_location' => $facts['location']])->save();
            if ((int) $artwork->active_custody_session_id !== (int) $session->id) {
                throw new DomainException('The artwork custody pointer no longer matches this session.');
            }
            $artwork->forceFill(['active_custody_session_id' => null])->save();
            $this->finishSides($run, 'custody.return_coordination', ['custody_session_id' => $session->id], 'completed', ['movement_id' => $movement->id]);
            $discrepancy = $facts['condition']['has_discrepancy']
                ? $this->discrepancy($case, $run, $session, $actorId, (int) $facts['discrepancy_assignee_id'], $facts['discrepancy_description'], $movement, $key)
                : null;
            Operations::bump($case, $run);
            Operations::record($case, $run, null, $actorId, 'custody.returned', $key, $fingerprint,
                ['movement_id' => $movement->id, 'custody_session_id' => $session->id, 'discrepancy_id' => $discrepancy?->id]);

            return $movement;
        }, 3);
    }

    public function openDiscrepancy(int $sessionId, int $actorId, int $expectedRunVersion, string $key, array $data): CustodyDiscrepancy
    {
        $data = Validator::make($data, [
            'description' => ['required', 'string', 'max:10000'], 'assigned_to' => ['required', 'integer'],
            'movement_id' => ['nullable', 'integer'],
        ])->validate();
        $data['description'] = $this->text($data['description'], 'description');
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.open_discrepancy', 'session_id' => $sessionId, 'actor_id' => $actorId, 'data' => $data]);

        return DB::transaction(function () use ($sessionId, $actorId, $expectedRunVersion, $key, $data, $fingerprint): CustodyDiscrepancy {
            [$case, $run, , $session] = $this->lockSession($sessionId);
            $this->authorize($actorId, 'appraisal.custody.discrepancy.manage', $case);
            $this->custodian($actorId, $case, $session);
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return CustodyDiscrepancy::findOrFail($event->data['result']['discrepancy_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            $movement = isset($data['movement_id']) ? CustodyMovement::where('custody_session_id', $session->id)->findOrFail($data['movement_id']) : null;
            $discrepancy = $this->discrepancy($case, $run, $session, $actorId, (int) $data['assigned_to'], $data['description'], $movement, $key);
            Operations::bump($case, $run);
            Operations::record($case, $run, null, $actorId, 'custody.discrepancy_opened', $key, $fingerprint,
                ['discrepancy_id' => $discrepancy->id, 'custody_session_id' => $session->id]);

            return $discrepancy;
        }, 3);
    }

    /** Administrative review only: this never rewrites physical evidence or settles legal/financial liability. */
    public function resolveDiscrepancy(int $discrepancyId, int $actorId, int $expectedRunVersion, string $key, string $resolution): CustodyDiscrepancy
    {
        $resolution = $this->text($resolution, 'resolution');
        Operations::key($key);
        $fingerprint = Operations::fingerprint(['operation' => 'custody.resolve_discrepancy', 'discrepancy_id' => $discrepancyId, 'actor_id' => $actorId, 'resolution' => $resolution]);

        return DB::transaction(function () use ($discrepancyId, $actorId, $expectedRunVersion, $key, $resolution, $fingerprint): CustodyDiscrepancy {
            $reference = CustodyDiscrepancy::findOrFail($discrepancyId);
            [$case, $run] = $this->lockSession((int) $reference->custody_session_id);
            $this->authorize($actorId, 'appraisal.custody.discrepancy.manage', $case);
            $discrepancy = CustodyDiscrepancy::query()->lockForUpdate()->findOrFail($discrepancyId);
            if ((int) $discrepancy->assigned_to !== $actorId && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case)) {
                throw new AuthorizationException('This discrepancy is assigned to another reviewer.');
            }
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return CustodyDiscrepancy::findOrFail($event->data['result']['discrepancy_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if ($discrepancy->state !== 'open') {
                throw new DomainException('The discrepancy review is already complete.');
            }
            $discrepancy->forceFill(['state' => 'resolved', 'resolution' => $resolution, 'resolved_by' => $actorId, 'resolved_at' => now()])->save();
            $this->finishSides($run, 'custody.discrepancy_review', ['custody_discrepancy_id' => $discrepancy->id], 'completed', ['resolution' => $resolution]);
            Operations::bump($case, $run);
            Operations::record($case, $run, null, $actorId, 'custody.discrepancy_reviewed', $key, $fingerprint,
                ['discrepancy_id' => $discrepancy->id], ['resolution' => $resolution]);

            return $discrepancy;
        }, 3);
    }

    /** Presentation exposes physical party snapshots only under the independent identity permission. */
    public function viewSession(int $sessionId, int $actorId): array
    {
        $session = CustodySession::with(['originCase', 'movements', 'discrepancies'])->findOrFail($sessionId);
        $case = $session->originCase;
        $owner = (int) $case->user_id === $actorId;
        $account = User::find($actorId);
        $scoped = $this->access->canView($actorId, $case) || (int) $session->custodian_id === $actorId
            || $session->discrepancies->contains(fn ($item): bool => (int) $item->assigned_to === $actorId);
        if ($account === null || $account->isRestricted() || (! $owner && (! $scoped || ! $this->access->isAllowed($actorId, 'appraisal.cases.view', $case)))) {
            throw new AuthorizationException('This custody record is outside your scope.');
        }
        $identity = $owner || $this->access->isAllowed($actorId, 'appraisal.cases.identity.view', $case);

        return [
            'id' => (int) $session->id, 'case_id' => (int) $case->id, 'state' => $session->state,
            'received_at' => $session->received_at->toIso8601String(), 'closed_at' => $session->closed_at?->toIso8601String(),
            'location' => $session->current_location,
            'movements' => $session->movements->map(fn (CustodyMovement $movement): array => [
                'id' => (int) $movement->id, 'kind' => $movement->kind, 'receipt_no' => $movement->receipt_no,
                'occurred_at' => $movement->occurred_at->toIso8601String(), 'condition' => $movement->condition_snapshot,
                'giver' => $identity ? $movement->giver_snapshot : null, 'receiver' => $identity ? $movement->receiver_snapshot : null,
                'confirmation' => $identity ? $movement->receiver_confirmation : null,
            ])->all(),
            'discrepancies' => $session->discrepancies->map(fn (CustodyDiscrepancy $item): array => [
                'id' => (int) $item->id, 'movement_id' => $item->movement_id, 'state' => $item->state,
                'description' => $item->description, 'resolution' => $item->resolution, 'resolved_at' => $item->resolved_at?->toIso8601String(),
            ])->all(),
        ];
    }

    private function lockCase(int $caseId): array
    {
        $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
        if ($case->main_run_id === null || $case->artwork_id === null) {
            throw new DomainException('A submitted case and its artwork are required for custody.');
        }
        $run = WorkflowRun::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($case->main_run_id);
        $artwork = Artwork::query()->lockForUpdate()->findOrFail($case->artwork_id);

        return [$case, $run, $artwork];
    }

    private function lockSession(int $id): array
    {
        $reference = CustodySession::findOrFail($id);
        [$case, $run, $artwork] = $this->lockCase((int) $reference->origin_case_id);
        $session = CustodySession::query()->where('artwork_id', $artwork->id)->lockForUpdate()->findOrFail($id);

        return [$case, $run, $artwork, $session];
    }

    private function authorize(int $actorId, string $ability, CaseFile $case): void
    {
        if ((int) $case->user_id === $actorId || ! $this->access->isAllowed($actorId, 'appraisal.cases.view', $case)
            || ! $this->access->isAllowed($actorId, $ability, $case)) {
            throw new AuthorizationException('This custody operation requires its independent permission.');
        }
    }

    private function custodian(int $actorId, CaseFile $case, CustodySession $session): void
    {
        if ((int) $session->custodian_id !== $actorId && ! $this->access->isAllowed($actorId, 'appraisal.cases.supervise', $case)
            && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case)) {
            throw new AuthorizationException('Only the custodian or an authorized supervisor can register this movement.');
        }
    }

    private function held(CustodySession $session): void
    {
        if ($session->closed_at !== null || $session->state !== 'held'
            || ! CustodyMovement::where('custody_session_id', $session->id)->where('kind', 'receipt')->exists()) {
            throw new DomainException('An actual received and currently held custody session is required.');
        }
    }

    private function facts(array $data, bool $incoming): array
    {
        $data = Validator::make($data, [
            'occurred_at' => ['required', 'date', 'before_or_equal:now'], 'location' => ['required', 'string', 'max:255'],
            'from_location' => ['nullable', 'string', 'max:255'],
            'giver' => ['required', 'array:name,reference'], 'giver.name' => ['required', 'string', 'max:150'], 'giver.reference' => ['required', 'string', 'max:150'],
            'receiver' => ['required', 'array:name,reference'], 'receiver.name' => ['required', 'string', 'max:150'], 'receiver.reference' => ['required', 'string', 'max:150'],
            'confirmation' => ['required', 'array:method,reference,statement,confirmed_at'],
            'confirmation.method' => ['required', 'in:signed_receipt,witnessed_refusal'],
            'confirmation.reference' => ['required', 'string', 'max:255'], 'confirmation.statement' => ['required', 'string', 'max:10000'],
            'confirmation.confirmed_at' => ['required', 'date', 'before_or_equal:now'],
            'condition' => ['required', 'array:description,has_discrepancy'], 'condition.description' => ['required', 'string', 'max:10000'],
            'condition.has_discrepancy' => ['required', 'boolean'],
            'discrepancy_assignee_id' => ['required_if:condition.has_discrepancy,1', 'nullable', 'integer'],
            'discrepancy_description' => ['required_if:condition.has_discrepancy,1', 'nullable', 'string', 'max:10000'],
        ])->validate();
        $data['giver'] = $this->party($data['giver']);
        $data['receiver'] = $this->party($data['receiver']);
        $data['location'] = $this->text($data['location'], 'location');
        $data['condition']['description'] = $this->text($data['condition']['description'], 'condition.description');
        $data['condition']['has_discrepancy'] = (bool) $data['condition']['has_discrepancy'];
        foreach (['reference', 'statement'] as $name) {
            $data['confirmation'][$name] = $this->text($data['confirmation'][$name], 'confirmation.'.$name);
        }
        $data['occurred_at'] = CarbonImmutable::parse($data['occurred_at'])->utc()->toIso8601String();
        $data['confirmation']['confirmed_at'] = CarbonImmutable::parse($data['confirmation']['confirmed_at'])->utc()->toIso8601String();
        if (CarbonImmutable::parse($data['confirmation']['confirmed_at'])->lt($data['occurred_at'])) {
            throw ValidationException::withMessages(['confirmation.confirmed_at' => 'Confirmation cannot precede the physical handover.']);
        }
        if ($incoming && $data['confirmation']['method'] !== 'signed_receipt') {
            throw ValidationException::withMessages(['confirmation.method' => 'The receiving custodian must explicitly acknowledge the incoming receipt.']);
        }
        if ($data['condition']['has_discrepancy']) {
            $data['discrepancy_description'] = $this->text((string) ($data['discrepancy_description'] ?? ''), 'discrepancy_description');
            if (empty($data['discrepancy_assignee_id'])) {
                throw ValidationException::withMessages(['discrepancy_assignee_id' => 'An explicit discrepancy reviewer is required.']);
            }
        }

        return $data;
    }

    private function party(array $data): array
    {
        return ['name' => $this->text((string) ($data['name'] ?? ''), 'party.name'), 'reference' => $this->text((string) ($data['reference'] ?? ''), 'party.reference')];
    }

    private function text(string $value, string $field): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 10000) {
            throw ValidationException::withMessages([$field => 'An explicit nonempty record is required.']);
        }

        return $value;
    }

    private function movement(CustodySession $session, int $actorId, string $kind, string $key, array $facts, ?ReleaseAuthorization $authorization = null): CustodyMovement
    {
        return CustodyMovement::create([
            'custody_session_id' => $session->id, 'release_authorization_id' => $authorization?->id, 'kind' => $kind,
            'receipt_no' => 'RAVI-'.($kind === 'receipt' ? 'IN' : 'OUT').'-'.CarbonImmutable::parse($facts['occurred_at'])->format('Ymd').'-'.str_replace('-', '', (string) Str::uuid()),
            'from_location' => $kind === 'receipt' ? ($facts['from_location'] ?? null) : $session->current_location,
            'to_location' => $facts['location'], 'giver_snapshot' => $facts['giver'], 'receiver_snapshot' => $facts['receiver'],
            'receiver_confirmation' => $facts['confirmation'], 'condition_snapshot' => $facts['condition'],
            'occurred_at' => $facts['occurred_at'], 'recorded_by' => $actorId, 'operation_key' => $key,
        ]);
    }

    private function discrepancy(CaseFile $case, WorkflowRun $run, CustodySession $session, int $actorId, int $assignedTo, string $description, ?CustodyMovement $movement, string $key): CustodyDiscrepancy
    {
        $this->authorize($assignedTo, 'appraisal.custody.discrepancy.manage', $case);
        $discrepancy = CustodyDiscrepancy::create([
            'custody_session_id' => $session->id, 'movement_id' => $movement?->id, 'opened_by' => $actorId,
            'assigned_to' => $assignedTo, 'description' => $description, 'state' => 'open',
        ]);
        $this->side($case, $run, 'custody.discrepancy_review', $assignedTo,
            ['custody_session_id' => $session->id, 'custody_discrepancy_id' => $discrepancy->id], $key);

        return $discrepancy;
    }

    private function side(CaseFile $case, WorkflowRun $run, string $code, int $assignedTo, array $result, string $key): StepInstance
    {
        $definition = WorkflowStep::where('workflow_version_id', $run->workflow_version_id)->where('code', $code)->first();
        if ($definition === null || $definition->scope !== 'custody_actual' || ($definition->policy['is_primary'] ?? null) !== false
            || $definition->handler_key !== 'ravi.custody' || (int) $definition->handler_version !== 1) {
            throw new DomainException('This workflow version does not support the required custody work.');
        }

        return StepInstance::create([
            'run_id' => $run->id, 'workflow_version_id' => $run->workflow_version_id, 'step_definition_id' => $definition->id,
            'assigned_to' => $assignedTo, 'followup_user_id' => $case->supervisor_id ?? $assignedTo,
            'waiting_party' => 'staff', 'state' => 'ready', 'entered_at' => now(),
            'creation_key' => 'custody:'.hash('sha256', $key.':'.$code), 'result' => $result,
        ]);
    }

    private function finishSides(WorkflowRun $run, string $code, array $match, string $state, array $result): void
    {
        $sides = StepInstance::where('run_id', $run->id)->whereIn('state', self::OPEN)
            ->whereHas('definition', fn ($query) => $query->where('scope', 'custody_actual')->where('code', $code))->lockForUpdate()->get();
        foreach ($sides as $side) {
            foreach ($match as $name => $value) {
                if ((int) ($side->result[$name] ?? 0) !== (int) $value) {
                    continue 2;
                }
            }
            $side->forceFill(['state' => $state, 'ended_at' => now(), 'result' => array_merge($side->result ?? [], $result), 'lock_version' => (int) $side->lock_version + 1])->save();
        }
    }
}
