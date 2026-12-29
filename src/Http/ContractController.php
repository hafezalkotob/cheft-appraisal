<?php

namespace Cheft\Appraisal\Http;

use App\Sms\SmsDeliveryException;
use Cheft\Appraisal\Contracts\ContractService;
use Cheft\Appraisal\Contracts\ServiceRequests;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\ContractVersion;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ContractController
{
    public function __construct(private readonly CaseAccess $access, private readonly ContractService $contracts) {}

    public function requestService(Request $request, int $case)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case): void {
            $data = $request->validate($this->versions() + ['type' => ['required', 'in:official,auction']]);
            app(ServiceRequests::class)->request($case, $actor, $data['type'], $data['run_version'], $data['step_version'], $data['operation_key']);
        });
    }

    public function save(Request $request, int $case)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case): void {
            $data = $request->validate($this->versions() + ['body' => ['present', 'nullable', 'string', 'max:100000'], 'terms' => ['sometimes', 'array'],
                'contract_id' => ['nullable', 'integer', 'min:1'], 'document_token' => ['nullable', 'string', 'size:64']]);
            $input = ['body' => $data['body'] ?? '', 'terms' => $data['terms'] ?? []];
            if (! empty($data['contract_id'])) {
                $this->bind($case, (int) $data['contract_id']);
                $input += ['contract_id' => (int) $data['contract_id'], 'document_token' => $data['document_token'] ?? null];
            }
            $this->contracts->saveDraft($case, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], $input);
        });
    }

    public function capacity(Request $request, int $case, int $contract)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $contract): void {
            $this->bind($case, $contract);
            $data = $request->validate($this->versions() + ['capacity' => ['required', 'in:owner,representative'], 'principal_name' => ['nullable', 'string', 'max:255'],
                'evidence_reference' => ['required', 'string', 'max:2000'], 'note' => ['required', 'string', 'max:10000']]);
            $this->contracts->verifyCapacity($case, $contract, $actor, $data['run_version'], $data['step_version'], $data['operation_key'],
                array_intersect_key($data, array_flip(['capacity', 'principal_name', 'evidence_reference', 'note'])));
        });
    }

    public function offer(Request $request, int $case, int $contract)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $contract): void {
            $this->bind($case, $contract);
            $data = $request->validate($this->versions() + ['ravi_signer_id' => ['required', 'integer', 'min:1']]);
            $this->contracts->offer($case, $contract, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], $data['ravi_signer_id']);
        });
    }

    public function revise(Request $request, int $case, int $contract)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $contract): void {
            $this->bind($case, $contract);
            $data = $request->validate($this->versions() + ['reason' => ['required', 'string', 'max:8000']]);
            $this->contracts->revise($case, $contract, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], $data['reason']);
        });
    }

    public function code(Request $request, int $case, int $contract)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $contract): void {
            $this->bind($case, $contract);
            $data = $request->validate($this->versions(false));
            $this->contracts->requestSignature($case, $contract, $actor, $request->session()->getId(), $data['run_version'], $data['step_version']);
        }, 'code_sent');
    }

    public function sign(Request $request, int $case, int $contract)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $contract): void {
            $this->bind($case, $contract);
            $data = $request->validate(['operation_key' => ['required', 'uuid'], 'challenge_id' => ['required', 'uuid'], 'code' => ['required', 'string', 'regex:/\A[0-9۰-۹٠-٩]{6}\z/u']]);
            $this->contracts->sign($case, $contract, $actor, $request->session()->getId(), $data['challenge_id'], $data['code'], $data['operation_key']);
        });
    }

    private function bind(int $case, int $contract): void
    {
        ContractVersion::where('case_id', $case)->findOrFail($contract);
    }

    private function perform(Request $request, int $case, callable $action, string $message = 'saved')
    {
        $actor = (int) $request->user()->id;
        $this->access->query($actor)->findOrFail($case);
        try {
            $action($actor);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput($request->except(['code', '_token']));
        } catch (SmsDeliveryException) {
            return back()->withErrors(['signature' => __('appraisal::review.code_failed')]);
        } catch (DomainException) {
            return back()->withErrors(['action' => __('appraisal::contracts.changed')])->withInput($request->except(['code', '_token']));
        }

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::contracts.'.$message));
    }

    private function versions(bool $operationKey = true): array
    {
        return ['run_version' => ['required', 'integer', 'min:0'], 'step_version' => ['required', 'integer', 'min:0']] + ($operationKey ? ['operation_key' => ['required', 'uuid']] : []);
    }
}
