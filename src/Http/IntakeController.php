<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseDeletion;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\CaseTickets;
use Cheft\Appraisal\Intake\InformationService;
use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\WorkflowDefinition;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class IntakeController
{
    private const ACTIONS = ['ready_intake', 'assign_intake', 'approve', 'negative', 'appeal', 'reconsider', 'assign_technical', 'final_reject', 'withdraw'];

    private const STEPS = ['request.draft', 'request.fee_due', 'request.payment_pending', 'supervision.review', 'intake.assignment', 'intake.review', 'intake.negative_decision', 'intake.appeal_review', 'technical.assignment', 'technical.documents_review', 'info.awaiting_customer', 'info.response_review',
        'visit.method_selection', 'custody.awaiting_receipt', 'visit.customer_quote', 'visit.customer_fee_due', 'visit.scheduling', 'visit.physical_review', 'report.draft',
        'technical.negative_decision', 'technical.appeal_review', 'technical.result_review', 'commission.minutes', 'result.choice',
        'contract.draft', 'contract.customer_review', 'contract.ravi_signature', 'official.requested',
        'withdrawal.review', 'custody.return_coordination', 'custody.discrepancy_review', 'financial.reconciliation'];

    public function __construct(
        private readonly CaseService $cases,
        private readonly CaseAccess $access,
        private readonly CaseTickets $tickets,
        private readonly InformationService $information,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'step' => ['nullable', Rule::in(self::STEPS)],
            'mine' => ['sometimes', 'boolean'],
        ]);
        $staff = $request->user()->can('appraisal.cases.view');
        $ownOnly = ! $staff || $request->boolean('mine');
        $actorId = (int) $request->user()->id;
        $query = $this->access->query($actorId, $ownOnly);
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $query->where('tracking', 'like', '%'.$q.'%');
        }
        if (filled($filters['step'] ?? null)) {
            if ($filters['step'] === 'request.draft' || $filters['step'] === 'request.fee_due') {
                $query->whereNull('main_run_id')->whereHas('currentSubmission', fn ($query) => $query->where('state', $filters['step'] === 'request.draft' ? 'draft' : 'prepared'));
            } elseif ($filters['step'] === 'request.payment_pending') {
                $query->whereNull('main_run_id')->whereHas('charges', fn ($query) => $query->where('state', 'payment_pending'));
            } elseif (in_array($filters['step'], [...array_keys(OperationsRuntime::SIDES), 'official.requested'], true)) {
                $query->whereHas('runs.steps', fn ($query) => $query->whereIn('state', ['ready', 'waiting', 'in_progress', 'suspended'])->whereHas('definition', fn ($definition) => $definition->where('code', $filters['step'])));
            } else {
                $query->whereHas('mainRun.primaryStep.definition', fn ($query) => $query->where('code', $filters['step']));
            }
        }
        $records = $query->with(['category', 'currentSubmission', 'mainRun.primaryStep.definition', 'mainRun.definition'])
            ->orderByDesc('id')->paginate(20)->withQueryString()
            ->through(fn ($case): array => $this->access->listItem($case, $actorId));

        return view('appraisal::intake.index', ['records' => $records, 'staff' => $staff, 'ownOnly' => $ownOnly, 'q' => $q, 'stepFilter' => $filters['step'] ?? '', 'steps' => self::STEPS]);
    }

    public function create()
    {
        $workflow = WorkflowDefinition::where('code', IntakeRuntime::WORKFLOW)->first();
        $ready = in_array($workflow?->activeVersion?->runtime_contract, [IntakeRuntime::CONTRACT, 'ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true)
            && $workflow->activeVersion->state === 'published';
        $categories = CategoryRecord::query()->where('active', true)
            ->when(! $ready, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereHas('forms', fn ($query) => $query->where('appraisal_forms.scope', 'applicant')->where('appraisal_forms.active', true))
            ->orderBy('name')->get(['id', 'name'])->map->only(['id', 'name'])->all();

        return view('appraisal::intake.create', compact('categories'));
    }

    public function store(Request $request)
    {
        $data = $request->validate(['category_id' => ['required', 'integer', 'min:1'], 'operation_key' => ['required', 'uuid']]);
        $created = $this->execute(fn () => $this->cases->create((int) $request->user()->id, (int) $data['category_id'], $data['operation_key']));

        return to_route('appraisal.intake.show', ['case' => $created->id])->with('status', __('appraisal::intake.created'));
    }

    public function show(Request $request, int $case)
    {
        return view('appraisal::intake.show', ['record' => $this->access->view($case, (int) $request->user()->id)]);
    }

    public function destroy(Request $request, int $case, CaseDeletion $deletion)
    {
        $data = $request->validate([
            'case_version' => ['required', 'integer', 'min:0'],
            'operation_key' => ['required', 'uuid'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $this->execute(fn () => $deletion->delete($case, (int) $request->user()->id, (int) $data['case_version'], $data['operation_key']));

        return to_route('appraisal.intake.index')->with('status', __('appraisal::intake.deleted'));
    }

    public function save(Request $request, int $case)
    {
        $data = $request->validate([
            'case_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:200'], 'capacity' => ['required', Rule::in(['owner', 'representative'])],
            'declared_price_known' => ['required', 'boolean'], 'declared_value_rial' => ['nullable', 'integer', 'min:0'],
            'answers' => ['sometimes', 'array', 'max:100'],
            'form_token' => ['required', 'string', 'size:64'],
            'images' => ['sometimes', 'array', 'max:30'], 'images.*' => ['file'],
            'remove_images' => ['sometimes', 'array', 'max:100'], 'remove_images.*' => ['boolean'],
        ]);
        $payload = array_intersect_key($data, array_flip(['title', 'capacity', 'declared_price_known', 'declared_value_rial', 'answers', 'form_token']));
        $payload['answers'] ??= [];
        $this->execute(fn () => $this->cases->saveDraft($case, (int) $request->user()->id, (int) $data['case_version'], $data['operation_key'], $payload, $request->file('images', []), $data['remove_images'] ?? []));

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::intake.saved'));
    }

    public function submit(Request $request, int $case)
    {
        $data = $request->validate(['case_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid']]);
        $this->execute(fn () => $this->cases->submit($case, (int) $request->user()->id, (int) $data['case_version'], $data['operation_key']));

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::intake.submitted'));
    }

    public function act(Request $request, int $case)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)], 'run_version' => ['required', 'integer', 'min:0'],
            'step_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'],
            'assignee_id' => ['nullable', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:10000'],
        ]);
        $this->execute(fn () => $this->cases->act($case, (int) $request->user()->id, $data['action'], array_intersect_key($data, array_flip(['assignee_id', 'reason'])), (int) $data['run_version'], (int) $data['step_version'], $data['operation_key']));

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::intake.action_recorded'));
    }

    public function ticket(Request $request, int $case)
    {
        $record = $this->access->view($case, (int) $request->user()->id);
        abort_unless($record['can_ticket'] ?? false, 403);
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:10000'],
            'blocking' => ['required', 'boolean'], 'run_version' => ['required', 'integer', 'min:0'],
            'origin_id' => ['required', 'integer', 'min:1'], 'operation_key' => ['required', 'uuid'],
        ]);
        $this->execute(fn () => $this->tickets->open($case, (int) $data['origin_id'], (int) $request->user()->id, $data['subject'], $data['body'], (bool) $data['blocking'], (int) $data['run_version'], $data['operation_key']));

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::intake.ticket_created'));
    }

    public function reviewInformation(Request $request, int $case, int $information)
    {
        $record = $this->access->view($case, (int) $request->user()->id);
        $item = collect($record['information'])->firstWhere('id', $information);
        abort_unless($item, 404);
        abort_unless($item['can_review'], 403);
        $data = $request->validate([
            'sufficient' => ['required', 'boolean'], 'last_message_id' => ['required', 'integer', 'min:1'],
            'run_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'],
        ]);
        $this->execute(fn () => $this->information->review($information, (int) $request->user()->id, (bool) $data['sufficient'], (int) $data['last_message_id'], (int) $data['run_version'], $data['operation_key']));

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::intake.information_reviewed'));
    }

    private function execute(callable $command): mixed
    {
        try {
            return $command();
        } catch (\DomainException) {
            throw ValidationException::withMessages(['action' => __('appraisal::intake.changed')]);
        }
    }
}
