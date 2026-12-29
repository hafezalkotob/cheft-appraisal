<?php

namespace Cheft\Appraisal\Http;

use App\Sms\SmsDeliveryException;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Review\CommissionService;
use Cheft\Appraisal\Review\DocumentContent;
use Cheft\Appraisal\Review\ReportService;
use Cheft\Appraisal\Review\ReviewService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ReviewController
{
    public function __construct(private readonly CaseAccess $access, private readonly ReportService $reports, private readonly CommissionService $commissions) {}

    public function reportSave(Request $request, int $case)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case): void {
            $data = $request->validate($this->versions() + $this->contentRules() + ['answers' => ['present', 'array'], 'report_id' => ['nullable', 'integer', 'min:1'], 'document_token' => ['nullable', 'string', 'size:64'], 'form_token' => ['required', 'string', 'size:64']]);
            $input = array_intersect_key($data, array_flip(['answers', ...DocumentContent::FIELDS, 'report_id', 'document_token', 'form_token']));
            if (empty($input['report_id'])) {
                unset($input['report_id'], $input['document_token']);
            }
            $this->reports->saveDraft($case, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], $input);
        });
    }

    public function reportCode(Request $request, int $case, int $report)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $report): void {
            ReportVersion::where('case_id', $case)->findOrFail($report);
            $data = $request->validate($this->versions(false));
            $this->reports->requestSignature($case, $report, $actor, $request->session()->getId(), $data['run_version'], $data['step_version']);
        }, 'code_sent');
    }

    public function reportSign(Request $request, int $case, int $report)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $report): void {
            ReportVersion::where('case_id', $case)->findOrFail($report);
            $data = $request->validate($this->signatureRules());
            $this->reports->sign($case, $report, $actor, $request->session()->getId(), $data['challenge_id'], $data['code'], $data['operation_key']);
        });
    }

    public function act(Request $request, int $case)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case): void {
            $data = $request->validate($this->versions() + ['action' => ['required', Rule::in(ReviewService::ACTIONS)], 'reason' => ['nullable', 'string', 'max:8000'], 'assignee_id' => ['nullable', 'integer', 'min:1'], 'evidence_basis' => ['nullable', 'in:existing,new_visit']]);
            $input = array_intersect_key($data, array_flip(match ($data['action']) {
                'reassign_technical' => ['reason', 'assignee_id', 'evidence_basis'], default => ['reason']
            }));
            app(ReviewService::class)->act($case, $actor, $data['action'], $input, $data['run_version'], $data['step_version'], $data['operation_key']);
        });
    }

    public function commissionCreate(Request $request, int $case)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case): void {
            $data = $request->validate($this->versions() + ['reason' => ['required', 'string', 'max:8000'], 'chair_id' => ['required', 'integer', 'min:1'], 'member_ids' => ['required', 'array', 'min:2', 'max:30'], 'member_ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
            $members = array_map(fn ($id): array => ['user_id' => (int) $id, 'source_report_id' => ReportVersion::where('case_id', $case)->where('author_id', $id)->where('state', 'signed')->latest('id')->value('id')], $data['member_ids']);
            $this->commissions->create($case, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], ['reason' => $data['reason'], 'chair_id' => $data['chair_id'], 'members' => $members]);
        });
    }

    public function minutesSave(Request $request, int $case, int $commission)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $commission): void {
            Commission::where('case_id', $case)->findOrFail($commission);
            $data = $request->validate($this->versions() + $this->contentRules() + ['body' => ['required', 'string', 'max:10000'], 'minutes_id' => ['nullable', 'integer', 'min:1'], 'document_token' => ['nullable', 'string', 'size:64'],
                'members' => ['required', 'array', 'min:2', 'max:30'], 'members.*' => ['array:user_id,opinion,note'], 'members.*.user_id' => ['required', 'integer', 'min:1', 'distinct'], 'members.*.opinion' => ['nullable', 'in:positive,negative,inconclusive,abstain'], 'members.*.note' => ['nullable', 'string', 'max:8000']]);
            $input = array_intersect_key($data, array_flip(['body', 'minutes_id', 'document_token', 'members', 'conclusion', 'authenticity_result', 'valuation_rial']));
            if (empty($input['minutes_id'])) {
                unset($input['minutes_id'], $input['document_token']);
            }
            $this->commissions->saveMinutes($case, $commission, $actor, $data['run_version'], $data['step_version'], $data['operation_key'], $input);
        });
    }

    public function minutesCode(Request $request, int $case, int $commission, int $minutes)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $commission, $minutes): void {
            $this->bindMinutes($case, $commission, $minutes);
            $data = $request->validate($this->versions(false));
            $this->commissions->requestSignature($case, $commission, $minutes, $actor, $request->session()->getId(), $data['run_version'], $data['step_version']);
        }, 'code_sent');
    }

    public function minutesSign(Request $request, int $case, int $commission, int $minutes)
    {
        return $this->perform($request, $case, function (int $actor) use ($request, $case, $commission, $minutes): void {
            $this->bindMinutes($case, $commission, $minutes);
            $data = $request->validate($this->signatureRules());
            $this->commissions->sign($case, $commission, $minutes, $actor, $request->session()->getId(), $data['challenge_id'], $data['code'], $data['operation_key']);
        });
    }

    public function certificate(Request $request, int $case, int $certificate)
    {
        $record = $this->access->query((int) $request->user()->id)->findOrFail($case);
        $document = Certificate::where('case_id', $case)->where('artwork_id', $record->artwork_id)->findOrFail($certificate);
        $snapshot = $document->result_snapshot;
        $data = ['number' => $document->number, 'status' => $document->status, 'version' => $document->version_no, 'title' => $snapshot['title'] ?? '',
            'category' => $snapshot['category'] ?? '', 'authenticity_result' => $snapshot['authenticity_result'] ?? '', 'valuation_rial' => $document->valuation_rial,
            'public_note' => $snapshot['public_note'] ?? null, 'issued_at' => $document->issued_at->toIso8601String(),
            'current' => (int) $record->current_certificate_id === (int) $document->id];

        return response()->view('appraisal::review.certificate', ['certificate' => $data, 'caseId' => $case])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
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
            return back()->withErrors(['action' => __('appraisal::review.changed')])->withInput($request->except(['code', '_token']));
        }

        return to_route('appraisal.intake.show', ['case' => $case])->with('status', __('appraisal::review.'.$message));
    }

    private function bindMinutes(int $case, int $commission, int $minutes): void
    {
        Commission::where('case_id', $case)->findOrFail($commission);
        CommissionMinutes::where('commission_id', $commission)->findOrFail($minutes);
    }

    private function versions(bool $operationKey = true): array
    {
        return ['run_version' => ['required', 'integer', 'min:0'], 'step_version' => ['required', 'integer', 'min:0']] + ($operationKey ? ['operation_key' => ['required', 'uuid']] : []);
    }

    private function signatureRules(): array
    {
        return ['operation_key' => ['required', 'uuid'], 'challenge_id' => ['required', 'uuid'], 'code' => ['required', 'string', 'regex:/\A[0-9۰-۹٠-٩]{6}\z/u']];
    }

    private function contentRules(): array
    {
        return ['conclusion' => ['nullable', 'in:positive,negative'], 'authenticity_result' => ['nullable', 'in:authentic,not_authentic,undetermined'],
            'valuation_rial' => ['nullable', 'integer', 'min:0', 'max:1000000000000'], 'public_note' => ['nullable', 'string', 'max:10000'], 'internal_note' => ['nullable', 'string', 'max:10000']];
    }
}
