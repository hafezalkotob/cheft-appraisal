<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Operations\WithdrawalService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class WithdrawalController
{
    public function request(Request $request, int $case, CaseAccess $access, WithdrawalService $service)
    {
        $access->query((int) $request->user()->id)->findOrFail($case);
        $data = $request->validate(['run_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:8000']]);
        try {
            $service->request($case, (int) $request->user()->id, (int) $data['run_version'], $data['operation_key'], $data['reason']);
        } catch (DomainException) {
            throw ValidationException::withMessages(['action' => __('appraisal::intake.changed')]);
        }

        return to_route('appraisal.intake.show', $case)->with('status', __('appraisal::operations.recorded'));
    }

    public function review(Request $request, int $case, int $withdrawal, CaseAccess $access, WithdrawalService $service)
    {
        $record = $access->query((int) $request->user()->id)->findOrFail($case);
        ActionRequest::where('case_id', $record->id)->where('run_id', $record->main_run_id)->findOrFail($withdrawal);
        $data = $request->validate(['run_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid'],
            'accept' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:8000'],
            'financial_plan' => ['required_if:accept,1', 'nullable', 'string', 'max:8000'], 'custody_plan' => ['required_if:accept,1', 'nullable', 'string', 'max:8000']]);
        try {
            $service->review($withdrawal, (int) $request->user()->id, (int) $data['run_version'], $data['operation_key'], (bool) $data['accept'], $data['reason'], $data['financial_plan'] ?? '', $data['custody_plan'] ?? '');
        } catch (DomainException) {
            throw ValidationException::withMessages(['action' => __('appraisal::intake.changed')]);
        }

        return to_route('appraisal.intake.show', $case)->with('status', __('appraisal::operations.recorded'));
    }
}
