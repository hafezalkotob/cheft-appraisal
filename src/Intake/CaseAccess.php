<?php

namespace Cheft\Appraisal\Intake;

use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets;
use Cheft\Appraisal\Contracts\ContractPresenter;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Operations\ChargePresenter;
use Cheft\Appraisal\Operations\CustodyPresenter;
use Cheft\Appraisal\Operations\VisitPresenter;
use Cheft\Appraisal\Operations\WithdrawalPresenter;
use Cheft\Appraisal\Review\ReviewPresenter;
use Cheft\Appraisal\Workflow\GateWorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Record scope and explicit presentation; Eloquent case/user objects never reach the new views. */
final class CaseAccess
{
    public function __construct(private readonly WorkflowAuthorizer $authorizer) {}

    public function owns(int $actorId, CaseFile $case): bool
    {
        return (int) $case->user_id === $actorId;
    }

    public function isAllowed(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): bool
    {
        $user = User::find($actorId);
        if ($user === null || $user->isRestricted()) {
            return false;
        }
        try {
            if (! $this->authorizer->knownAbility($ability)) {
                return false;
            }
            $this->authorizer->authorize($actorId, $ability, $case, $step);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    public function query(int $actorId, bool $ownOnly = false): Builder
    {
        $query = CaseFile::query()->whereNotNull('applicant_form_id');
        if ($ownOnly || ! $this->isAllowed($actorId, 'appraisal.cases.view')) {
            return $query->where('user_id', $actorId);
        }

        return $query->where(function (Builder $scope) use ($actorId): void {
            $scope->where('user_id', $actorId)->orWhere(function (Builder $staff) use ($actorId): void {
                $assigned = fn (Builder $steps) => $steps->whereIn('state', ['ready', 'waiting', 'in_progress', 'suspended'])
                    ->where(fn (Builder $person) => $person->where('assigned_to', $actorId)->orWhere('followup_user_id', $actorId));
                $staff->where(function (Builder $submitted) use ($actorId, $assigned): void {
                    $submitted->whereNotNull('main_run_id');
                    if ($this->isAllowed($actorId, 'appraisal.cases.supervise') || $this->isAllowed($actorId, 'appraisal.custody.receive') || $this->isAllowed($actorId, 'appraisal.custody.authorize_release')) {
                        return;
                    }
                    $submitted->where(function (Builder $work) use ($actorId, $assigned): void {
                        $work->whereHas('runs.steps', $assigned)
                            ->orWhereHas('missions', fn (Builder $mission) => $mission->where('expert_id', $actorId))
                            ->orWhereExists(function ($members) use ($actorId): void {
                                $members->selectRaw('1')->from('appraisal_commission_members as review_members')
                                    ->join('appraisal_commissions as review_commissions', 'review_commissions.id', '=', 'review_members.commission_id')
                                    ->whereColumn('review_commissions.case_id', 'appraisal_cases.id')->where('review_members.user_id', $actorId);
                            })
                            ->orWhereHas('artwork.custodySessions', fn (Builder $session) => $session->where('custodian_id', $actorId)->whereColumn('origin_case_id', 'appraisal_cases.id'))
                            ->orWhereHas('artwork.custodySessions', fn (Builder $session) => $session->whereColumn('origin_case_id', 'appraisal_cases.id')->whereHas('discrepancies', fn (Builder $item) => $item->where('assigned_to', $actorId)));
                        if ($this->isAllowed($actorId, 'appraisal.contracts.prepare') || $this->isAllowed($actorId, 'appraisal.contracts.offer')) {
                            $work->orWhereHas('runs.steps', fn (Builder $steps) => $steps->where('followup_user_id', $actorId)->whereHas('definition', fn (Builder $definition) => $definition->where('phase_code', 'contract')));
                        }
                        if ($this->isAllowed($actorId, 'appraisal.contracts.sign')) {
                            $work->orWhereHas('runs.steps', fn (Builder $steps) => $steps->where('assigned_to', $actorId)->whereHas('definition', fn (Builder $definition) => $definition->where('code', 'contract.ravi_signature')));
                            $work->orWhereExists(function ($signatures) use ($actorId): void {
                                $signatures->selectRaw('1')->from('appraisal_signatures as contract_signatures')
                                    ->join('appraisal_contract_versions as signed_contracts', 'signed_contracts.id', '=', 'contract_signatures.contract_id')
                                    ->whereColumn('signed_contracts.case_id', 'appraisal_cases.id')->where('contract_signatures.party', 'ravi')->where('contract_signatures.user_id', $actorId);
                            });
                        }
                    });
                });
                if ($this->isAllowed($actorId, 'appraisal.financial.reconcile')) {
                    $staff->orWhereHas('runs.steps', function (Builder $step) use ($actorId): void {
                        $step->whereIn('state', ['ready', 'waiting', 'in_progress', 'suspended'])
                            ->whereHas('definition', fn (Builder $definition) => $definition->where('scope', 'financial_reconciliation'));
                        if (! $this->isAllowed($actorId, 'appraisal.cases.supervise') && ! $this->isAllowed($actorId, 'appraisal.workflow.override_assignment')) {
                            $step->where(fn (Builder $person) => $person->where('assigned_to', $actorId)->orWhere('followup_user_id', $actorId));
                        }
                    });
                }
            });
        });
    }

    public function canView(int $actorId, CaseFile $case): bool
    {
        return $case->applicant_form_id !== null && $this->query($actorId)->whereKey($case->id)->exists();
    }

    public function authorizeStaff(int $actorId, string $ability, CaseFile $case, ?StepInstance $step = null): void
    {
        if ($this->owns($actorId, $case) || ! $this->canView($actorId, $case) || ! $this->isAllowed($actorId, $ability, $case, $step)) {
            throw new AuthorizationException('This case operation is outside your assigned scope.');
        }
    }

    public function canDelete(int $actorId, CaseFile $case): bool
    {
        return $this->isAllowed($actorId, 'appraisal.cases.delete', $case)
            && $this->canView($actorId, $case);
    }

    public function candidates(CaseFile $case, string $type): array
    {
        $ability = $type === 'technical' ? 'appraisal.technical.review' : 'appraisal.intake.review';
        $users = $this->candidateUsers($ability)->where('id', '<>', $case->user_id)->orderBy('id');
        if ($type === 'technical') {
            $users->whereIn('id', CategoryExpert::query()->where('category_id', $case->category_id)->where('active', true)->select('user_id'));
        }

        return $users->get()->filter(fn (User $user): bool => $this->candidateAllowed($user, $ability, $case)
            && $this->candidateAllowed($user, 'appraisal.cases.view', $case))->map(fn (User $user): array => [
                'id' => (int) $user->id, 'label' => $user->name ?: '#'.$user->id,
            ])->values()->all();
    }

    /** Presentation only: load eligible core roles in bulk; commands still authorize fresh records. */
    public function candidateUsers(string $ability): Builder
    {
        $query = User::query();
        if ($this->authorizer instanceof GateWorkflowAuthorizer) {
            $query->whereNull('restricted_at')->with('role.permissions')->whereHas('role', fn (Builder $role) => $role
                ->where('name', Role::SUPER_ADMIN)
                ->orWhereHas('permissions', fn (Builder $permission) => $permission->where('name', $ability)));
        }

        return $query;
    }

    public function candidateAllowed(User $user, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): bool
    {
        if ($user->trashed() || $user->isRestricted()) {
            return false;
        }
        if ($this->authorizer instanceof GateWorkflowAuthorizer) {
            return $this->authorizer->knownAbility($ability) && Gate::forUser($user)->allows($ability, [$case, $step]);
        }

        return $this->isAllowed((int) $user->id, $ability, $case, $step);
    }

    public function view(int $caseId, int $actorId): array
    {
        $case = $this->query($actorId)->with(['category', 'currentSubmission', 'mainRun'])->findOrFail($caseId);
        $submission = $case->currentSubmission;
        $run = $case->mainRun;
        $step = $run?->primary_step_instance_id ? StepInstance::with('definition')->findOrFail($run->primary_step_instance_id) : null;
        $owner = $this->owns($actorId, $case);
        $editable = $owner && $run === null && $submission?->state === 'draft';
        $blocked = $run && Hold::where('run_id', $run->id)->whereNull('released_at')->where(fn (Builder $q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step?->id))->exists();
        $actions = [];
        $code = $step?->definition->code;
        $allowed = fn (string $ability): bool => ! $owner && $this->isAllowed($actorId, $ability, $case, $step);
        $assigned = $step && ((int) $step->assigned_to === $actorId || $this->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step));
        if ($run?->lifecycle === 'active' && ! $blocked) {
            if ($code === 'supervision.review' && $allowed('appraisal.cases.supervise')) {
                $actions[] = 'ready_intake';
            }
            if (in_array($code, ['intake.assignment', 'technical.assignment'], true) && $allowed('appraisal.cases.assign')) {
                $actions[] = $code === 'intake.assignment' ? 'assign_intake' : 'assign_technical';
            }
            if (in_array($code, ['intake.review', 'intake.appeal_review'], true) && $assigned && $allowed('appraisal.intake.review')) {
                array_push($actions, 'approve', 'negative');
            }
            if ($code === 'intake.negative_decision') {
                $latest = Decision::where('run_id', $run->id)->where('type', 'intake_negative')->latest('id')->first();
                $deadline = $latest?->context['appeal_until'] ?? null;
                if ($owner && is_string($deadline) && now()->lte($deadline)) {
                    $actions[] = 'appeal';
                }
                if ($allowed('appraisal.cases.reconsider')) {
                    $actions[] = 'reconsider';
                }
                if ($allowed('appraisal.cases.final_reject') && is_string($deadline) && now()->gt($deadline)) {
                    $actions[] = 'final_reject';
                }
            }
        }
        $identity = null;
        if ($owner || $allowed('appraisal.cases.identity.view')) {
            $applicant = $case->applicant;
            $identity = ['name' => $applicant?->name, 'mobile' => $applicant?->mobile];
        }
        $information = [];
        $tickets = [];
        if ($run) {
            $core = app(Tickets::class);
            $user = User::findOrFail($actorId);
            foreach (Ticket::where('source', 'appraisal-next')->where('reference', (string) $case->id)->orderByDesc('id')->get() as $ticket) {
                if (! $core->canAccess($user, $ticket)) {
                    continue;
                }
                $info = InformationRequest::where('ticket_id', $ticket->id)->first();
                $url = route('tickets.show', $ticket);
                $tickets[] = ['url' => $url, 'subject' => $ticket->subject, 'status' => $ticket->status, 'blocking' => $info !== null];
                if ($info) {
                    $message = $ticket->messages()->where('user_id', $case->user_id)->where('is_internal', false)->latest('id')->first();
                    $information[] = [
                        'id' => (int) $info->id, 'state' => $info->state, 'ticket_id' => (int) $ticket->id, 'ticket_url' => $url,
                        'requested_at' => $info->created_at?->toIso8601String(),
                        'can_review' => ! $owner && (int) $info->requested_by === $actorId && $allowed('appraisal.cases.information.review') && $info->state === 'response_review',
                        'last_message_id' => $message ? (int) $message->id : null, 'last_message_body' => $message?->body,
                    ];
                }
            }
        }

        $operationViews = [
            'withdrawal' => app(WithdrawalPresenter::class)->view($case, $actorId),
            'visit' => app(VisitPresenter::class)->view($case, $actorId),
            'custody' => app(CustodyPresenter::class)->view($case, $actorId),
            'charges' => app(ChargePresenter::class)->view($case, $actorId),
        ];
        $readyForVisit = ($operationViews['visit']['ready_to_schedule'] ?? false) === true;

        return [
            'id' => (int) $case->id, 'tracking' => $case->tracking, 'title' => $submission?->title ?? $case->title,
            'category_id' => (int) $case->category_id, 'category_name' => $case->category?->name,
            'capacity' => $submission?->capacity, 'declared_price_known' => $submission?->declared_price_known,
            'declared_value_rial' => $submission?->declared_value_rial, 'answers' => $submission?->answers ?? [],
            'schema' => $submission?->answer_schema ?? [], 'form_token' => FormSchema::token($submission?->answer_schema ?? []), 'case_version' => (int) $case->lock_version,
            'editable' => $editable, 'can_submit' => $editable, 'can_delete' => $this->canDelete($actorId, $case), 'payment_required' => $submission?->state === 'prepared' && ! $submission->declared_price_known,
            'identity' => $identity, 'can_ticket' => $run?->lifecycle === 'active' && $allowed('appraisal.cases.information.request'),
            'operations' => $operationViews,
            'operations_enabled' => in_array($run?->definition->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true),
            'review' => app(ReviewPresenter::class)->view($case, $actorId),
            'contracts' => app(ContractPresenter::class)->view($case, $actorId),
            'lifecycle' => $run?->lifecycle ?? 'draft', 'closure_reason' => $run?->closure_reason,
            'stage' => $this->stageView($case, $actorId, $step, $readyForVisit, (bool) $blocked),
            'actions' => $actions, 'candidates' => [
                'intake' => in_array('assign_intake', $actions, true) ? $this->candidates($case, 'intake') : [],
                'technical' => in_array('assign_technical', $actions, true) ? $this->candidates($case, 'technical') : [],
            ],
            'decisions' => Decision::where('case_id', $case->id)->whereIn('type', ['intake_negative', 'intake_approved', 'final_rejection', 'request_visit', 'choose_ravi', 'choose_ravi_held', 'choose_onsite', 'offer_quote', 'accept_quote', 'accept_included', 'revise_quote', 'schedule_visit', 'perform_visit', 'withdrawal_accepted', 'withdrawal_declined'])->orderBy('id')->get()->map(fn (Decision $decision): array => [
                'id' => (int) $decision->id, 'type' => $decision->type, 'reason' => $decision->reason,
                'decided_at' => $decision->decided_at->toIso8601String(), 'appeal_until' => $decision->context['appeal_until'] ?? null,
            ])->all(),
            'information' => $information, 'tickets' => $tickets,
            'images' => $case->media()->where('state', 'stored')->get()->map(fn ($media): array => [
                'id' => (int) $media->id, 'category' => FormImages::fields($submission?->answer_schema ?? [])[$media->form_input_key]['label'] ?? __('appraisal::definitions.types.image'), 'field_key' => $media->form_input_key,
                'url' => route('appraisal.intake.images.show', ['case' => $case->id, 'media' => $media->id]),
            ])->all(),
        ];
    }

    /** The list never builds forms, candidate selectors, tickets, reports or contract bodies. */
    public function listItem(CaseFile $case, int $actorId): array
    {
        if (! $this->canView($actorId, $case)) {
            throw new AuthorizationException('This case is outside your viewing scope.');
        }
        $submission = $case->currentSubmission;
        $run = $case->mainRun;
        $step = $run?->primaryStep;
        $blocked = $run && Hold::where('run_id', $run->id)->whereNull('released_at')
            ->where(fn (Builder $query) => $query->where('scope', 'main_service')->orWhere('target_instance_id', $step?->id))->exists();
        $readyForVisit = false;
        if (in_array($step?->definition->code, ['visit.customer_fee_due', 'custody.awaiting_receipt', 'visit.scheduling'], true)) {
            $readyForVisit = (app(VisitPresenter::class)->view($case, $actorId)['ready_to_schedule'] ?? false) === true;
        }

        return [
            'id' => (int) $case->id, 'tracking' => $case->tracking, 'title' => $submission?->title,
            'category_name' => $case->category?->name, 'case_version' => (int) $case->lock_version,
            'can_delete' => $this->canDelete($actorId, $case),
            'payment_required' => $submission?->state === 'prepared' && ! $submission->declared_price_known,
            'lifecycle' => $run?->lifecycle ?? 'draft', 'closure_reason' => $run?->closure_reason,
            'stage' => $this->stageView($case, $actorId, $step, $readyForVisit, (bool) $blocked),
        ];
    }

    private function stageView(CaseFile $case, int $actorId, ?StepInstance $step, bool $readyForVisit, bool $blocked): ?array
    {
        if (! $step) {
            return null;
        }
        $run = $case->mainRun;
        $code = $step->definition->code;
        $canIdentify = ! $this->owns($actorId, $case) && ($this->isAllowed($actorId, 'appraisal.cases.supervise', $case, $step)
            || $this->isAllowed($actorId, 'appraisal.cases.assign', $case, $step));

        return [
            'code' => $code, 'label' => $readyForVisit ? __('appraisal::operations.steps.visit.scheduling') : ($step->definition->policy['customer_label'] ?? ReviewPresenter::label('steps', $code)), 'phase' => $step->definition->phase_code,
            'waiting_party' => $readyForVisit ? 'staff' : $step->waiting_party, 'entered_at' => $step->entered_at->toIso8601String(),
            'assigned_label' => $canIdentify ? User::find($step->assigned_to)?->name : ((int) $step->assigned_to === $actorId ? __('appraisal::intake.you') : __('appraisal::intake.assigned_responsible')),
            'followup_label' => $canIdentify ? User::find($step->followup_user_id)?->name : __('appraisal::intake.followup_responsible'),
            'run_version' => (int) $run->lock_version, 'step_version' => (int) $step->lock_version,
            'step_id' => (int) $step->id, 'run_id' => (int) $run->id, 'lifecycle' => $run->lifecycle, 'blocked' => $blocked,
        ];
    }
}
