<?php

namespace Cheft\Appraisal\Http;

use App\Support\DatePresenter;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Operations\VisitService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class VisitController
{
    public function __construct(private readonly CaseAccess $access, private readonly VisitService $visits) {}

    public function act(Request $request, int $case)
    {
        $this->access->query((int) $request->user()->id)->findOrFail($case);
        $data = $request->validate([
            'action' => ['required', Rule::in(VisitService::ACTIONS)], 'run_version' => ['required', 'integer', 'min:0'],
            'step_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:5000'], 'coordinator_id' => ['nullable', 'integer', 'min:1'],
            'feasibility_note' => ['nullable', 'string', 'max:5000'], 'base_rial' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'billing_kind' => ['nullable', Rule::in(['payable', 'included'])], 'terms' => ['nullable', 'string', 'max:20000'],
            'adjustment_rial' => ['nullable', 'integer', 'between:-1000000000000,1000000000000'],
            'adjustment_reason' => ['nullable', 'string', 'max:5000'], 'quote_id' => ['nullable', 'integer', 'min:1'],
            'scheduled_at' => ['nullable', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/'],
            'performed_at' => ['nullable', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/'],
            'evidence_note' => ['nullable', 'string', 'max:5000'],
        ]);
        $fields = match ($data['action']) {
            'request_visit' => ['reason', 'coordinator_id'], 'offer_quote' => ['feasibility_note', 'base_rial', 'billing_kind', 'terms'],
            'accept_quote' => ['quote_id'], 'revise_quote' => ['reason'], 'schedule_visit' => ['scheduled_at'],
            'perform_visit' => ['performed_at', 'evidence_note'], default => [],
        };
        $input = array_intersect_key($data, array_flip($fields));
        if ($data['action'] === 'request_visit' && ($input['coordinator_id'] ?? null) === null) {
            unset($input['coordinator_id']);
        }
        if ($data['action'] === 'offer_quote') {
            $input['adjustments'] = isset($data['adjustment_rial']) && $data['adjustment_rial'] !== ''
                ? [['amount_rial' => $data['adjustment_rial'], 'reason' => $data['adjustment_reason'] ?? '']] : [];
        }
        foreach (['scheduled_at', 'performed_at'] as $field) {
            if (isset($input[$field])) {
                $format = strlen($input[$field]) === 19 ? '!Y-m-d\TH:i:s' : '!Y-m-d\TH:i';
                $input[$field] = CarbonImmutable::createFromFormat($format, $input[$field], app(DatePresenter::class)->timezone())->utc()->toIso8601String();
            }
        }
        try {
            $this->visits->act($case, (int) $request->user()->id, $data['action'], $input, (int) $data['run_version'], (int) $data['step_version'], $data['operation_key']);
        } catch (DomainException) {
            throw ValidationException::withMessages(['action' => __('appraisal::visits-next.changed')]);
        }

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::visits-next.saved'));
    }
}
