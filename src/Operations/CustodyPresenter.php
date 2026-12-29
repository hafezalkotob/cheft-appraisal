<?php

namespace Cheft\Appraisal\Operations;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\ReleaseAuthorization;

/** Explicit UI projection: the custody ledger and its actors never reach Blade as models. */
final class CustodyPresenter
{
    public function __construct(private readonly CaseAccess $access, private readonly CustodyService $custody) {}

    public function view(CaseFile $case, int $actorId): array
    {
        $run = $case->mainRun;
        $supports = in_array($run?->definition?->runtime_contract, [OperationsRuntime::CONTRACT, 'ravi.review.v1', 'ravi.contract.v1'], true);
        $owner = (int) $case->user_id === $actorId;
        $allowed = fn (string $ability): bool => ! $owner && $this->access->isAllowed($actorId, 'appraisal.cases.view', $case)
            && $this->access->isAllowed($actorId, $ability, $case);
        $identity = $owner || $allowed('appraisal.cases.identity.view');
        $sessions = [];
        $canReceive = $supports && $run !== null && $case->artwork_id !== null && $allowed('appraisal.custody.receive')
            && ! CustodySession::where('artwork_id', $case->artwork_id)->whereNull('closed_at')->exists()
            && $case->artwork?->active_custody_session_id === null;
        $reviewersNeeded = $canReceive;
        foreach (CustodySession::where('origin_case_id', $case->id)->orderByDesc('id')->get() as $session) {
            $view = $this->custody->viewSession((int) $session->id, $actorId);
            $custodian = (int) $session->custodian_id === $actorId || $allowed('appraisal.cases.supervise') || $allowed('appraisal.workflow.override_assignment');
            $held = $session->state === 'held' && $session->closed_at === null
                && CustodyMovement::where('custody_session_id', $session->id)->where('kind', 'receipt')->exists();
            $authorizations = [];
            foreach (ReleaseAuthorization::where('custody_session_id', $session->id)->where('state', 'active')->orderByDesc('id')->get() as $authorization) {
                $authorizations[] = [
                    'id' => (int) $authorization->id, 'state' => $authorization->state, 'kind' => $authorization->kind,
                    'valid_until' => $authorization->valid_until?->toIso8601String(),
                    'expired' => $authorization->valid_until === null || $authorization->valid_until->lt(now()),
                    'recipient' => $identity ? $authorization->recipient_snapshot : null,
                    'reason' => $identity ? $authorization->reason : null,
                    'can_release' => $supports && $held && $custodian && $allowed('appraisal.custody.release') && $authorization->kind === 'final' && $authorization->used_at === null,
                    'can_revoke' => $supports && $allowed('appraisal.custody.authorize_release') && $authorization->used_at === null,
                ];
            }
            $canOpen = $supports && $custodian && $allowed('appraisal.custody.discrepancy.manage');
            foreach ($view['discrepancies'] as &$discrepancy) {
                $assignment = $session->discrepancies->firstWhere('id', $discrepancy['id']);
                $discrepancy['can_resolve'] = $supports && $discrepancy['state'] === 'open' && $allowed('appraisal.custody.discrepancy.manage')
                    && ((int) $assignment?->assigned_to === $actorId || $allowed('appraisal.workflow.override_assignment'));
            }
            unset($discrepancy);
            $view['can_authorize'] = $supports && $held && $authorizations === [] && $allowed('appraisal.custody.authorize_release');
            $view['can_open_discrepancy'] = $canOpen;
            $view['authorizations'] = $authorizations;
            $reviewersNeeded = $reviewersNeeded || $canOpen || collect($authorizations)->contains('can_release', true);
            $sessions[] = $view;
        }
        $reviewers = $reviewersNeeded ? $this->access->candidateUsers('appraisal.custody.discrepancy.manage')->where('id', '<>', $case->user_id)->orderBy('id')->get()
            ->filter(fn (User $user): bool => $this->access->candidateAllowed($user, 'appraisal.cases.view', $case)
                && $this->access->candidateAllowed($user, 'appraisal.custody.discrepancy.manage', $case))
            ->map(fn (User $user): array => ['id' => (int) $user->id, 'label' => $user->name ?: '#'.$user->id])->values()->all() : [];

        return [
            'can_receive' => $canReceive, 'run_version' => (int) ($run?->lock_version ?? 0),
            'sessions' => $sessions, 'reviewers' => $reviewers,
        ];
    }
}
