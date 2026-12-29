<?php

namespace Cheft\Appraisal\Intake;

use App\Models\User;
use Cheft\Appraisal\Forms\AnswerStore;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\Artwork;
use Cheft\Appraisal\Models\Next\CaseEvent;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\WorkflowDefinition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\ChargeService;
use Cheft\Appraisal\Services\FileCleanup;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CaseService
{
    public function __construct(private readonly CaseAccess $access, private readonly WorkflowEngine $engine, private readonly FormSchema $schema) {}

    public function create(int $actorId, int $categoryId, string $operationKey): CaseFile
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'case.create', 'actor_id' => $actorId, 'category_id' => $categoryId]);

        return DB::transaction(function () use ($actorId, $categoryId, $operationKey, $fingerprint): CaseFile {
            // Serialize same-applicant creation so retry cannot create a second artwork/case.
            $user = User::query()->lockForUpdate()->findOrFail($actorId);
            $this->activeApplicant($user);
            if ($event = CaseEvent::where('operation_key', $operationKey)->first()) {
                $case = CaseFile::query()->lockForUpdate()->findOrFail($event->case_id);
                $this->owner($case, $actorId);
                Operations::replay($case, $operationKey, $fingerprint);

                return $case;
            }
            $category = CategoryRecord::query()->lockForUpdate()->findOrFail($categoryId);
            if (! $category->active) {
                throw ValidationException::withMessages(['category_id' => 'This category is inactive.']);
            }
            $selectedForm = $category->activeForm('applicant');
            if (! $selectedForm) {
                throw ValidationException::withMessages(['category_id' => __('appraisal::intake.applicant_form_required')]);
            }
            $form = $this->form((int) $selectedForm->id, 'applicant');
            $selectedExpertForm = $category->activeForm('expert');
            $expertForm = $selectedExpertForm ? $this->form((int) $selectedExpertForm->id, 'expert') : null;
            $workflow = WorkflowDefinition::where('code', IntakeRuntime::WORKFLOW)->firstOrFail();
            $version = WorkflowVersion::findOrFail($workflow->active_version_id);
            IntakeRuntime::assertVersion($version);
            $this->supervisor($version);
            $artwork = Artwork::create(['public_id' => (string) Str::uuid(), 'category_id' => $categoryId, 'display_title' => 'Untitled']);
            $case = CaseFile::create([
                'user_id' => $actorId, 'tracking' => strtoupper(Str::random(16)), 'category_id' => $categoryId,
                'artwork_id' => $artwork->id, 'applicant_form_id' => $form->id, 'expert_form_id' => $expertForm?->id,
                'initial_workflow_version_id' => $version->id, 'supervisor_id' => $version->policy_snapshot['supervisor_id'],
                'lock_version' => 0,
            ]);
            $submission = ApplicantSubmission::create([
                'case_id' => $case->id, 'form_id' => $form->id, 'version_no' => 1,
                'title' => '', 'capacity' => 'owner', 'declared_price_known' => false, 'declared_value_rial' => null,
                'state' => 'draft',
            ]);
            app(AnswerStore::class)->save($submission, FormSchema::forForm($form), []);
            $case->forceFill(['current_submission_id' => $submission->id])->save();
            Operations::record($case, null, null, $actorId, 'case.draft_created', $operationKey, $fingerprint, ['case_id' => $case->id]);

            return $case->refresh();
        }, 3);
    }

    public function saveDraft(int $caseId, int $actorId, int $expectedCaseVersion, string $operationKey, array $data, array $uploads = [], array $removeImages = []): CaseFile
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'case.save', 'case_id' => $caseId, 'actor_id' => $actorId, 'data' => $data, 'uploads' => array_map(fn ($file) => hash_file('sha256', $file->getRealPath()), $uploads), 'remove_images' => $removeImages]);

        $paths = [];
        try {
            return DB::transaction(function () use ($caseId, $actorId, $expectedCaseVersion, $operationKey, $data, $fingerprint, $uploads, $removeImages, &$paths): CaseFile {
                $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
                $this->owner($case, $actorId);
                if (Operations::replay($case, $operationKey, $fingerprint)) {
                    return $case;
                }
                Operations::expect($case->lock_version, $expectedCaseVersion, 'case');
                $submission = ApplicantSubmission::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($case->current_submission_id);
                if ($case->main_run_id !== null || $submission->state !== 'draft') {
                    throw new DomainException('Only an unprepared draft may be edited.');
                }
                if (array_diff(array_keys($data), ['title', 'capacity', 'declared_price_known', 'declared_value_rial', 'answers', 'form_token'])) {
                    throw ValidationException::withMessages(['input' => 'Unknown draft fields.']);
                }
                $data = Validator::make($data, [
                    'title' => ['nullable', 'string', 'max:200'], 'capacity' => ['required', Rule::in(['owner', 'representative'])],
                    'declared_price_known' => ['required', 'boolean'], 'declared_value_rial' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
                    'answers' => ['present', 'array'],
                    'form_token' => ['required', 'string', 'size:64'],
                ])->validate();
                $definition = $submission->answer_schema;
                if (! hash_equals(FormSchema::token($definition), $data['form_token'])) {
                    throw ValidationException::withMessages(['form_token' => __('appraisal::definitions.stale_editor')]);
                }
                $data['title'] = trim($data['title'] ?? '');
                $data['declared_price_known'] = (bool) $data['declared_price_known'];
                $data['declared_value_rial'] = $data['declared_price_known'] ? ($data['declared_value_rial'] ?? null) : null;
                // The storage invariant requires a known price to have a number, including in drafts.
                if ($data['declared_price_known'] && $data['declared_value_rial'] === null) {
                    throw ValidationException::withMessages(['declared_value_rial' => 'Enter the declared price or choose unknown.']);
                }
                $answers = $this->schema->answers($definition, $data['answers'], false);
                $answers = app(FormImages::class)->merge($case, $definition, $answers, $uploads, $removeImages, $paths);
                unset($data['answers'], $data['form_token']);
                $submission->fill($data)->save();
                app(AnswerStore::class)->save($submission, $definition, $answers);
                $case->artwork->forceFill(['display_title' => $data['title'] ?: 'Untitled'])->save();
                Operations::bump($case);
                Operations::record($case, null, null, $actorId, 'case.draft_saved', $operationKey, $fingerprint, ['submission_id' => $submission->id]);

                return $case->refresh();
            });
        } catch (\Throwable $exception) {
            if ($paths !== []) {
                $cleanup = app(FileCleanup::class);
                $cleanup->enqueue(config('appraisal.disk'), $paths);
                $cleanup->run(count($paths));
            }
            throw $exception;
        }
    }

    public function submit(int $caseId, int $actorId, int $expectedCaseVersion, string $operationKey): CaseFile
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'case.submit', 'case_id' => $caseId, 'actor_id' => $actorId]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedCaseVersion, $operationKey, $fingerprint): CaseFile {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            $this->owner($case, $actorId);
            if (Operations::replay($case, $operationKey, $fingerprint)) {
                return $case;
            }
            Operations::expect($case->lock_version, $expectedCaseVersion, 'case');
            $submission = ApplicantSubmission::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($case->current_submission_id);
            if ($case->main_run_id !== null || $submission->state !== 'draft') {
                throw new DomainException('This draft has already been prepared or submitted.');
            }
            Validator::make($submission->attributesToArray(), ['title' => ['required', 'string', 'max:200']])->validate();
            $this->schema->answers($submission->answer_schema, $submission->answers, true);
            app(FormImages::class)->validateReferences($case, $submission->answer_schema, $submission->answers);
            if (! $case->category?->active) {
                throw ValidationException::withMessages(['category_id' => 'The selected category is inactive.']);
            }
            $version = WorkflowVersion::findOrFail($case->initial_workflow_version_id);
            IntakeRuntime::assertVersion($version);
            $supervisor = $this->supervisor($version);
            $submission->forceFill(['prepared_at' => now(), 'state' => $submission->declared_price_known ? 'submitted' : 'prepared', 'submitted_at' => $submission->declared_price_known ? now() : null])->save();
            if (! $submission->declared_price_known) {
                Operations::bump($case);
                if (in_array($version->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true)) {
                    app(ChargeService::class)->prepareAppraisal((int) $case->id, $actorId,
                        (int) $case->lock_version, 'initial-fee:'.hash('sha256', $operationKey));
                    $case->refresh();
                }
                Operations::record($case, null, null, $actorId, 'case.awaiting_appraisal_fee', $operationKey, $fingerprint, ['submission_id' => $submission->id]);

                return $case->refresh();
            }
            $case->forceFill(['submitted_at' => now()])->save();
            $run = $this->engine->startMain((int) $case->id, IntakeRuntime::WORKFLOW, $actorId, (int) $case->lock_version,
                'intake:start:'.hash('sha256', $operationKey), ['assigned_to' => $supervisor, 'followup_user_id' => $supervisor, 'waiting_party' => 'staff'], (int) $version->id, true);
            $case->refresh();
            Operations::record($case, $run, null, $actorId, 'case.submitted', $operationKey, $fingerprint, ['run_id' => $run->id, 'submission_id' => $submission->id]);

            return $case;
        }, 3);
    }

    public function act(int $caseId, int $actorId, string $action, array $input, int $expectedRunVersion, int $expectedStepVersion, string $operationKey): CaseFile
    {
        if ($action === 'withdraw') {
            throw ValidationException::withMessages(['action' => 'Withdrawal review will be connected with the independent financial and custody services.']);
        }
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'case.act', 'case_id' => $caseId, 'actor_id' => $actorId, 'action' => $action, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $actorId, $action, $input, $expectedRunVersion, $expectedStepVersion, $operationKey, $fingerprint): CaseFile {
            $reference = CaseFile::findOrFail($caseId);
            if (! $reference->main_run_id) {
                throw new DomainException('The request must be finally submitted first.');
            }
            [$case, $run] = Operations::lockRun((int) $reference->main_run_id);
            $owner = $this->access->owns($actorId, $case);
            $ability = IntakeRuntime::ABILITY[$action] ?? throw ValidationException::withMessages(['action' => 'Unsupported action.']);
            if ($owner) {
                $this->owner($case, $actorId);
                if (! in_array($action, ['appeal', 'withdraw'], true)) {
                    throw new AuthorizationException;
                }
            } else {
                $this->access->authorizeStaff($actorId, $ability, $case);
            }
            if (Operations::replay($case, $operationKey, $fingerprint)) {
                return $case;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            $step = $run->primaryStep()->lockForUpdate()->firstOrFail();
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            if ($run->lifecycle !== 'active') {
                throw new DomainException('This execution must be active.');
            }
            $definition = $step->definition;
            if (! in_array($action, IntakeRuntime::ACTIONS[$definition->code] ?? [], true)) {
                throw ValidationException::withMessages(['action' => 'This action is unavailable in the current step.']);
            }
            if (in_array($action, ['approve', 'negative'], true) && (int) $step->assigned_to !== $actorId
                && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step)) {
                throw new AuthorizationException;
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if (! in_array($action, ['ready_intake', 'approve'], true) && ($reason === '' || mb_strlen($reason) > 8000)) {
                throw ValidationException::withMessages(['reason' => 'A clear reason is required.']);
            }
            $version = $run->definition;
            IntakeRuntime::assertVersion($version);
            $supervisor = $this->supervisor($version);
            $assignment = ['assigned_to' => $supervisor, 'followup_user_id' => $supervisor, 'waiting_party' => 'staff'];
            $engineInput = [];
            $context = [];
            $type = match ($action) {
                'negative' => 'intake_negative', 'approve' => 'intake_approved', 'final_reject' => 'final_rejection',
                default => $action,
            };
            if (in_array($action, ['assign_intake', 'assign_technical'], true)) {
                $typeOfExpert = $action === 'assign_technical' ? 'technical' : 'intake';
                $assignee = filter_var($input['assignee_id'] ?? null, FILTER_VALIDATE_INT);
                if (! in_array($assignee, array_column($this->access->candidates($case, $typeOfExpert), 'id'), true)) {
                    throw ValidationException::withMessages(['assignee_id' => 'Choose an active qualified expert with the required permission.']);
                }
                $assignment['assigned_to'] = $assignee;
                $assignment['waiting_party'] = 'expert';
                if ($action === 'assign_technical') {
                    if (! $case->expert_form_id) {
                        $category = CategoryRecord::withTrashed()->lockForUpdate()->findOrFail($case->category_id);
                        $expertForm = $category->activeForm('expert');
                        if (! $expertForm) {
                            throw ValidationException::withMessages(['form_id' => __('appraisal::intake.expert_form_required')]);
                        }
                        $case->forceFill(['expert_form_id' => $expertForm->id])->save();
                    }
                    $form = $this->form((int) $case->expert_form_id, 'expert');
                    $mission = ReviewMission::create([
                        'case_id' => $case->id, 'run_id' => $run->id, 'category_id' => $case->category_id,
                        'form_id' => $form->id, 'submission_id' => $case->current_submission_id,
                        'expert_id' => $assignee, 'assigned_by' => $actorId, 'type' => 'technical',
                        'sequence_no' => (int) ReviewMission::where('case_id', $case->id)->max('sequence_no') + 1,
                        'reason' => $reason, 'assigned_at' => now(),
                    ]);
                    $assignment['mission_id'] = $mission->id;
                    $engineInput['mission_id'] = (int) $mission->id;
                }
            }
            if ($action === 'negative') {
                $context = ['appeal_until' => now()->addHours((int) $version->policy_snapshot['appeal_hours'])->toIso8601String(), 'reviewer_id' => (int) $step->assigned_to];
            }
            if (in_array($action, ['appeal', 'reconsider', 'final_reject'], true)) {
                $negative = Decision::where('step_instance_id', $step->origin_instance_id)->where('type', 'intake_negative')->latest('id')->firstOrFail();
                $deadline = $negative->context['appeal_until'] ?? null;
                if (! is_string($deadline) || ($action === 'appeal' && now()->gt($deadline)) || ($action === 'final_reject' && now()->lte($deadline))) {
                    throw ValidationException::withMessages(['action' => 'The announced appeal period does not permit this action.']);
                }
                $context['source_decision_id'] = (int) $negative->id;
                if ($action !== 'final_reject') {
                    $requestKey = 'appeal:'.hash('sha256', $negative->id.':'.$actorId.':'.preg_replace('/\s+/u', ' ', $reason));
                    $request = ActionRequest::where('request_key', $requestKey)->first();
                    if ($request) {
                        throw ValidationException::withMessages(['reason' => 'This reconsideration reason has already been recorded.']);
                    }
                    $request = ActionRequest::create([
                        'case_id' => $case->id, 'run_id' => $run->id, 'origin_instance_id' => $step->id,
                        'requested_by' => $actorId, 'source_decision_id' => $negative->id, 'type' => 'intake_appeal',
                        'reason' => $reason, 'request_key' => $requestKey,
                    ]);
                    $reviewer = (int) ($negative->context['reviewer_id'] ?? 0);
                    if (! in_array($reviewer, array_column($this->access->candidates($case, 'intake'), 'id'), true)) {
                        // Keep the request and a follow-up assignment step rather than inventing a substitute.
                        $engineInput['reassign_required'] = true;
                    } else {
                        $assignment['assigned_to'] = $reviewer;
                        $assignment['waiting_party'] = 'expert';
                    }
                    $engineInput['action_request_id'] = (int) $request->id;
                }
            }
            $decision = Decision::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id, 'actor_id' => $actorId,
                'type' => $type, 'reason' => $reason ?: ($action === 'approve' ? 'Accepted for technical appraisal' : 'Ready for intake assignment'),
                'context' => $context, 'decided_at' => now(), 'operation_key' => 'decision:'.hash('sha256', $operationKey),
                'action_request_id' => $engineInput['action_request_id'] ?? null,
            ]);
            if (in_array($action, ['approve', 'negative'], true) && $definition->code === 'intake.appeal_review') {
                $request = ActionRequest::where('run_id', $run->id)->where('state', 'open')->where('type', 'intake_appeal')->latest('id')->lockForUpdate()->firstOrFail();
                $request->forceFill(['state' => 'resolved', 'resolved_decision_id' => $decision->id, 'resolved_at' => now()])->save();
            }
            $engineInput['decision_id'] = (int) $decision->id;
            if ($action === 'final_reject' || $action === 'withdraw') {
                $engineInput['closure_reason'] = $action === 'final_reject' ? 'rejected' : 'withdrawn';
            }
            $this->engine->transition((int) $step->id, $action, $engineInput, $actorId, $expectedRunVersion, $expectedStepVersion,
                'intake:act:'.hash('sha256', $operationKey), $assignment, $owner);
            $case->refresh();
            Operations::record($case, $run->refresh(), $step, $actorId, 'case.action_recorded', $operationKey, $fingerprint, ['decision_id' => (int) $decision->id, 'run_id' => (int) $run->id]);

            return $case;
        }, 3);
    }

    /** Called under genuine core settlement; an unavailable service never erases the paid fact. */
    public function finalizePaidSubmission(Charge $reference): bool
    {
        try {
            return DB::transaction(function () use ($reference): bool {
                $case = CaseFile::query()->lockForUpdate()->findOrFail($reference->case_id);
                $charge = Charge::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($reference->id);
                $submission = ApplicantSubmission::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($case->current_submission_id);
                $order = $charge->settledOrder;
                if ($charge->type !== 'appraisal' || $charge->state !== 'paid' || ! $order || $order->status !== 'paid' || $order->paid_at === null || ! $order->attempts()->where('status', 'paid')->exists()
                    || $order->purpose !== AppraisalChargePurpose::PURPOSE
                    || (int) $order->user_id !== (int) $case->user_id || (int) $order->total !== (int) $charge->amount_rial
                    || (int) $order->subtotal !== (int) $charge->amount_rial || $order->credit !== 0 || $order->tax !== 0
                    || (int) ($order->details['case_id'] ?? 0) !== (int) $case->id || (int) ($order->details['charge_id'] ?? 0) !== (int) $charge->id
                    || (int) ($order->details['submission_id'] ?? 0) !== (int) $submission->id || ($order->details['service'] ?? null) !== 'appraisal'
                    || ($order->details['currency'] ?? null) !== 'IRR' || ($order->details['tariff_digest'] ?? null) !== Operations::fingerprint($charge->tariff_snapshot)
                    || ! hash_equals((string) $charge->checkout_key, (string) $order->checkout_key)
                    || (int) $charge->payer_id !== (int) $case->user_id || (int) $charge->submission_id !== (int) $submission->id
                    || ! ChargeOrder::where('charge_id', $charge->id)->where('payment_order_id', $order->id)->exists()) {
                    return false;
                }
                if ($case->main_run_id !== null) {
                    return $submission->state === 'submitted' && $case->mainRun->lifecycle !== 'closed' && (int) $case->mainRun->workflow_version_id === (int) $case->initial_workflow_version_id;
                }
                if ($submission->state !== 'prepared' || $submission->declared_price_known || $case->submitted_at !== null) {
                    return false;
                }
                $this->owner($case, (int) $case->user_id);
                $version = WorkflowVersion::findOrFail($case->initial_workflow_version_id);
                IntakeRuntime::assertVersion($version);
                $supervisor = $this->supervisor($version);
                $submission->forceFill(['state' => 'submitted', 'submitted_at' => now()])->save();
                $case->forceFill(['submitted_at' => now()])->save();
                $run = $this->engine->startMain((int) $case->id, IntakeRuntime::WORKFLOW, (int) $case->user_id, (int) $case->lock_version,
                    'paid-start:'.$charge->id, ['assigned_to' => $supervisor, 'followup_user_id' => $supervisor, 'waiting_party' => 'staff'], (int) $version->id, true);
                Operations::record($case, $run, null, (int) $case->user_id, 'case.paid_submission', 'paid-submission:'.$charge->id,
                    Operations::fingerprint(['charge_id' => (int) $charge->id]), ['charge_id' => $charge->id, 'run_id' => $run->id]);

                return true;
            }, 3);
        } catch (DomainException|AuthorizationException|ValidationException) {
            return false;
        }
    }

    public function qualify(int $categoryId, int $expertId, int $actorId, bool $active): void
    {
        if (! $this->access->isAllowed($actorId, 'appraisal.cases.assign')) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($categoryId, $expertId, $actorId, $active): void {
            CategoryRecord::query()->lockForUpdate()->findOrFail($categoryId);
            User::findOrFail($expertId);
            if ($active && ! $this->access->isAllowed($expertId, 'appraisal.technical.review')) {
                throw ValidationException::withMessages(['expert_id' => 'This account has no technical review permission.']);
            }
            $record = CategoryExpert::where('category_id', $categoryId)->where('user_id', $expertId)->first();
            if ($record) {
                $record->forceFill(['active' => $active])->save();
            } else {
                CategoryExpert::create(['category_id' => $categoryId, 'user_id' => $expertId, 'added_by' => $actorId, 'active' => $active]);
            }
        }, 3);
    }

    private function form(int $id, string $scope): Form
    {
        $form = Form::withTrashed()->lockForUpdate()->findOrFail($id);
        if ($form->scope !== $scope) {
            throw new DomainException('The selected form does not match its audience.');
        }

        return $form;
    }

    private function owner(CaseFile $case, int $actorId): void
    {
        if (! $this->access->owns($actorId, $case) || $case->applicant_form_id === null) {
            throw new AuthorizationException;
        }
        $this->activeApplicant(User::findOrFail($actorId));
    }

    private function activeApplicant(User $user): void
    {
        if ($user->trashed() || $user->isRestricted() || ! $user->mobile_verified_at || ! $user->mobile) {
            throw new AuthorizationException('A verified active account is required.');
        }
    }

    private function supervisor(WorkflowVersion $version): int
    {
        $id = (int) ($version->policy_snapshot['supervisor_id'] ?? 0);
        if (! $this->access->isAllowed($id, 'appraisal.cases.supervise') || ! $this->access->isAllowed($id, 'appraisal.cases.view')) {
            throw ValidationException::withMessages(['supervisor' => 'Configure an active authorized follow-up supervisor.']);
        }

        return $id;
    }
}
