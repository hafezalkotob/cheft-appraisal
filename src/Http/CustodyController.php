<?php

namespace Cheft\Appraisal\Http;

use App\Support\DatePresenter;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\ReleaseAuthorization;
use Cheft\Appraisal\Operations\CustodyService;
use Cheft\Appraisal\Operations\VisitService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustodyController
{
    public function __construct(private readonly CaseAccess $access, private readonly CustodyService $custody, private readonly VisitService $visits) {}

    public function receive(Request $request, int $case)
    {
        $this->case($request, $case);
        $command = $this->command($request);
        $facts = $this->facts($request);
        $movement = $this->execute(fn () => $this->custody->receive($case, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $facts));
        $this->execute(fn () => $this->visits->confirmReceipt((int) $movement->custody_session_id));

        return $this->back($case);
    }

    public function authorizeRelease(Request $request, int $case, int $session)
    {
        $this->session($request, $case, $session);
        $command = $this->command($request);
        $request->validate(['valid_until' => ['required', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/']]);
        $data = $request->only(['kind', 'recipient_user_id', 'recipient', 'reason']);
        $data['valid_until'] = $this->date($request->input('valid_until'));
        $this->execute(fn () => $this->custody->authorizeRelease($session, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $data));

        return $this->back($case);
    }

    public function revokeRelease(Request $request, int $case, int $session, int $authorization)
    {
        $this->session($request, $case, $session);
        ReleaseAuthorization::where('custody_session_id', $session)->findOrFail($authorization);
        $command = $this->command($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:10000']]);
        $this->execute(fn () => $this->custody->revokeRelease($authorization, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $data['reason']));

        return $this->back($case);
    }

    public function release(Request $request, int $case, int $session, int $authorization)
    {
        $this->session($request, $case, $session);
        ReleaseAuthorization::where('custody_session_id', $session)->findOrFail($authorization);
        $command = $this->command($request);
        $facts = $this->facts($request);
        $this->execute(fn () => $this->custody->release($session, $authorization, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $facts));

        return $this->back($case);
    }

    public function openDiscrepancy(Request $request, int $case, int $session)
    {
        $this->session($request, $case, $session);
        $command = $this->command($request);
        $this->execute(fn () => $this->custody->openDiscrepancy($session, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $request->only(['description', 'assigned_to', 'movement_id'])));

        return $this->back($case);
    }

    public function resolveDiscrepancy(Request $request, int $case, int $session, int $discrepancy)
    {
        $this->session($request, $case, $session);
        CustodyDiscrepancy::where('custody_session_id', $session)->findOrFail($discrepancy);
        $command = $this->command($request);
        $data = $request->validate(['resolution' => ['required', 'string', 'max:10000']]);
        $this->execute(fn () => $this->custody->resolveDiscrepancy($discrepancy, (int) $request->user()->id, (int) $command['run_version'], $command['operation_key'], $data['resolution']));

        return $this->back($case);
    }

    public function receipt(Request $request, int $case, int $session, int $movement)
    {
        $record = $this->case($request, $case);
        CustodySession::where('origin_case_id', $record->id)->findOrFail($session);
        CustodyMovement::where('custody_session_id', $session)->findOrFail($movement);
        $sessionView = $this->custody->viewSession($session, (int) $request->user()->id);
        $receipt = collect($sessionView['movements'])->firstWhere('id', $movement);

        return view('appraisal::operations.custody-receipt', ['caseId' => (int) $record->id, 'tracking' => $record->tracking, 'receipt' => $receipt]);
    }

    private function case(Request $request, int $id): CaseFile
    {
        return $this->access->query((int) $request->user()->id)->findOrFail($id);
    }

    private function session(Request $request, int $case, int $id): CustodySession
    {
        $record = $this->case($request, $case);

        return CustodySession::where('origin_case_id', $record->id)->findOrFail($id);
    }

    private function command(Request $request): array
    {
        return $request->validate(['run_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'uuid']]);
    }

    private function facts(Request $request): array
    {
        $request->validate([
            'occurred_at' => ['required', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/'],
            'confirmation' => ['required', 'array'], 'confirmation.confirmed_at' => ['required', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/'],
        ]);
        $data = $request->only(['occurred_at', 'location', 'from_location', 'giver', 'receiver', 'confirmation', 'condition', 'discrepancy_assignee_id', 'discrepancy_description']);
        $data['occurred_at'] = $this->date($data['occurred_at']);
        $data['confirmation']['confirmed_at'] = $this->date($data['confirmation']['confirmed_at']);

        return $data;
    }

    private function date(string $value): string
    {
        $format = strlen($value) === 19 ? '!Y-m-d\TH:i:s' : '!Y-m-d\TH:i';

        return CarbonImmutable::createFromFormat($format, $value, app(DatePresenter::class)->timezone())->utc()->toIso8601String();
    }

    private function execute(callable $command): mixed
    {
        try {
            return $command();
        } catch (DomainException) {
            throw ValidationException::withMessages(['action' => __('appraisal::operations.changed')]);
        }
    }

    private function back(int $case)
    {
        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::operations.custody_recorded'));
    }
}
