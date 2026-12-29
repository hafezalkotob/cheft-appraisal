<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\CommissionMember;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Illuminate\Support\Facades\Lang;

/** Explicit projections: applicant identity and peer identities never travel with report models. */
final class ReviewPresenter
{
    public function __construct(private readonly CaseAccess $access) {}

    public function view(CaseFile $case, int $actorId): array
    {
        $empty = ['enabled' => false, 'reports' => [], 'commissions' => [], 'actions' => [], 'draft' => null, 'certificate' => null, 'candidates' => [], 'chair_candidates' => [], 'negative' => null];
        $run = $case->mainRun;
        if (! $run || ! in_array($run->definition->runtime_contract, [ReviewRuntime::CONTRACT, 'ravi.contract.v1'], true) || ! $this->access->canView($actorId, $case)) {
            return $empty;
        }
        $owner = $this->access->owns($actorId, $case);
        $supervisor = ! $owner && $this->access->isAllowed($actorId, 'appraisal.cases.supervise', $case);
        $step = $run->primaryStep;
        $code = $step?->definition->code;
        $active = $run->lifecycle === 'active' && $step && in_array($step->state, ['ready', 'waiting', 'in_progress'], true)
            && ! Hold::where('run_id', $run->id)->whereNull('released_at')->where(fn ($q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists();
        $can = fn (string $ability): bool => ! $owner && $this->access->isAllowed($actorId, $ability, $case, $step) && $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step);
        $mission = ReviewMission::where('run_id', $run->id)->where('expert_id', $actorId)->orderByDesc('sequence_no')->first();
        $commissionMember = ! $owner && CommissionMember::where('user_id', $actorId)->whereHas('commission', fn ($query) => $query->where('run_id', $run->id))->exists();
        $previousId = $mission ? ReportVersion::where('run_id', $run->id)->where('state', 'signed')->whereHas('mission', fn ($q) => $q->where('sequence_no', '<', $mission->sequence_no))->orderByDesc('id')->value('id') : null;
        $reports = ReportVersion::where('case_id', $case->id)->where('run_id', $run->id)->orderBy('id')->get()->filter(fn (ReportVersion $report): bool => $owner ? $report->state === 'signed'
            : ($supervisor || $commissionMember && $report->state === 'signed' || (int) $report->author_id === $actorId || (int) $report->id === (int) $previousId));
        $rows = $reports->map(function (ReportVersion $report) use ($owner, $supervisor, $actorId): array {
            return ['id' => (int) $report->id, 'round' => (int) $report->mission->sequence_no, 'version' => $report->version_no, 'state' => $report->state,
                'conclusion' => $report->conclusion, 'authenticity_result' => $report->authenticity_result, 'valuation_rial' => $report->valuation_rial,
                'public_note' => $report->public_note, 'internal_note' => ! $owner && ($supervisor || (int) $report->author_id === $actorId) ? $report->internal_note : null,
                'signed_at' => $report->signed_at?->toIso8601String(),
                'answers' => ! $owner ? $this->answers($report->answer_schema, $report->answers) : [],
            ];
        })->values()->all();
        $draft = null;
        if ($active && in_array($code, ReportService::DRAFT_STEPS, true) && $mission && (int) $mission->id === (int) $step->mission_id
            && $mission->ended_at === null && in_array($mission->state, ['assigned', 'in_progress'], true)
            && $can('appraisal.technical.review')) {
            $report = ReportVersion::where('mission_id', $mission->id)->where('state', 'draft')->latest('version_no')->first();
            $schema = $report ? $report->answer_schema : FormSchema::forForm($mission->form);
            $draft = ['id' => $report?->id, 'can_sign' => $code === 'report.draft' && (int) $step->assigned_to === $actorId,
                'document_token' => $report ? app(ReportService::class)->documentToken($report) : null,
                'schema' => $schema, 'answers' => $report?->answers ?? [], 'form_token' => FormSchema::token($schema),
                'conclusion' => $report?->conclusion, 'authenticity_result' => $report?->authenticity_result, 'valuation_rial' => $report?->valuation_rial,
                'public_note' => $report?->public_note, 'internal_note' => $report?->internal_note,
                'challenge' => $report && $code === 'report.draft' ? $this->challenge('report_id', (int) $report->id, $actorId) : null];
        }
        $actions = [];
        if ($active) {
            if ($owner && $code === 'technical.negative_decision') {
                $negative = ResultService::negative($run);
                if (now()->lte($negative->context['appeal_until'])) {
                    $actions[] = 'technical_appeal';
                }
            }
            if ($owner && $code === 'result.choice') {
                $actions[] = 'finish_appraisal';
            }
            if (in_array($code, ['technical.negative_decision', 'technical.appeal_review', 'technical.result_review'], true)) {
                if ($can('appraisal.cases.assign')) {
                    $actions[] = 'reassign_technical';
                }
                if ($can('appraisal.commissions.manage')) {
                    $actions[] = 'open_commission';
                }
            }
            if ($code === 'technical.appeal_review' && $can('appraisal.cases.reconsider')) {
                $actions[] = 'decline_appeal';
            }
            if ($code === 'technical.negative_decision' && $can('appraisal.cases.final_reject') && now()->gt(ResultService::negative($run)->context['appeal_until'])) {
                $actions[] = 'final_reject';
            }
            if ($code === 'technical.result_review' && $can('appraisal.certificates.issue')) {
                $actions[] = 'issue_certificate';
            }
            if ($code === 'technical.documents_review' && $mission && $mission->source_mission_id && (int) $step->assigned_to === $actorId
                && ($mission->sourceDecision?->context['evidence_basis']['kind'] ?? null) === 'existing' && $can('appraisal.technical.review')) {
                $actions[] = 'reuse_evidence';
            }
        }
        $commissions = [];
        foreach (Commission::where('run_id', $run->id)->orderBy('sequence_no')->get() as $commission) {
            $member = $commission->members()->where('user_id', $actorId)->exists();
            if (! $member && ! $supervisor) {
                continue;
            }
            $minutes = $commission->minutes()->reorder()->orderByDesc('version_no')->first();
            $editable = $active && $code === 'commission.minutes' && (int) $commission->chair_id === $actorId && $commission->state === 'active' && $can('appraisal.commissions.sign');
            $identities = $member || $this->access->isAllowed($actorId, 'appraisal.cases.identity.view', $case);
            $entries = $commission->members()->with('user')->get()->values()->map(fn ($m, $index): array => ['user_id' => $identities ? (int) $m->user_id : null,
                'label' => $identities ? ($m->user?->name ?: '#'.$m->user_id) : __('appraisal::review.member').' '.($index + 1), 'opinion' => $m->opinion, 'note' => $identities ? $m->note : null])->all();
            if ($minutes?->state === 'signed') {
                $entries = array_map(fn (array $m, int $index): array => ['user_id' => $identities ? (int) $m['user_id'] : null,
                    'label' => $identities ? $m['name'] : __('appraisal::review.member').' '.($index + 1), 'opinion' => $m['opinion'], 'note' => $identities ? $m['note'] : null],
                    $minutes->member_snapshot['members'], array_keys($minutes->member_snapshot['members']));
            }
            $commissions[] = ['id' => (int) $commission->id, 'round' => $commission->sequence_no, 'reason' => $identities ? $commission->reason : __('appraisal::review.commission_round', ['number' => $commission->sequence_no]), 'state' => $commission->state,
                'members' => $entries, 'editable' => $editable, 'minutes' => $minutes ? ['id' => (int) $minutes->id, 'body' => $identities ? $minutes->body : null,
                    'conclusion' => $minutes->conclusion, 'authenticity_result' => $minutes->authenticity_result, 'valuation_rial' => $minutes->valuation_rial,
                    'state' => $minutes->state, 'document_token' => $editable ? app(CommissionService::class)->digest($commission, $minutes) : null,
                    'challenge' => $editable ? $this->challenge('minutes_id', (int) $minutes->id, $actorId) : null] : null];
        }
        $certificate = $case->currentCertificate;
        $negative = in_array($code, ['technical.negative_decision', 'technical.appeal_review'], true) ? ResultService::negative($run) : null;
        $candidates = array_intersect(['reassign_technical', 'open_commission'], $actions) ? $this->access->candidates($case, 'technical') : [];
        $chairIds = $candidates === [] ? [] : $this->access->candidateUsers('appraisal.commissions.sign')
            ->whereIn('id', array_column($candidates, 'id'))->get()
            ->filter(fn ($user): bool => $this->access->candidateAllowed($user, 'appraisal.commissions.sign', $case)
                && $this->access->candidateAllowed($user, 'appraisal.workflow.advance', $case))->pluck('id')->all();

        return ['enabled' => true, 'reports' => $rows, 'commissions' => $commissions, 'draft' => $draft, 'actions' => $actions,
            'negative' => $negative ? ['reason' => $negative->reason, 'appeal_until' => $negative->context['appeal_until']] : null,
            'certificate' => $certificate ? ['id' => (int) $certificate->id, 'number' => $certificate->number, 'status' => $certificate->status,
                'valuation_rial' => $certificate->valuation_rial, 'issued_at' => $certificate->issued_at->toIso8601String(),
                'url' => route('appraisal.review.certificate', ['case' => $case->id, 'certificate' => $certificate->id])] : null,
            'candidates' => $candidates,
            'chair_candidates' => array_values(array_filter($candidates, fn (array $candidate): bool => in_array($candidate['id'], $chairIds, true)))];
    }

    private function challenge(string $column, int $target, int $actorId): ?array
    {
        if (! app()->bound('request') || ! request()->hasSession()) {
            return null;
        }
        $session = app(SignatureChallenges::class)->sessionHash(request()->session()->getId());
        $challenge = SignatureChallenge::where($column, $target)->where('user_id', $actorId)->whereNull('used_at')->whereNull('superseded_at')
            ->where('session_hash', $session)->whereIn('delivery_state', ['sent', 'uncertain'])->where('expires_at', '>', now())->latest('created_at')->first();

        return $challenge ? ['id' => $challenge->id, 'expires_at' => $challenge->expires_at->toIso8601String()] : null;
    }

    private function answers(array $schema, array $answers): array
    {
        $rows = [];
        foreach ($schema['fields'] ?? [] as $field) {
            if ($field['type'] === 'separator') {
                continue;
            }
            $value = $answers[$field['input_key']] ?? null;
            $options = array_column($field['options'] ?? [], 'label', 'key');
            $text = fn ($item): string => is_bool($item) ? __('appraisal::intake.'.($item ? 'yes' : 'no')) : (is_scalar($item) ? ($options[(string) $item] ?? (string) $item) : '—');
            $display = is_array($value) ? implode('، ', array_map($text, $value)) : $text($value);
            $rows[] = ['label' => $field['label'], 'value' => $display.(filled($field['unit'] ?? null) ? ' '.$field['unit'] : '')];
        }

        return $rows;
    }

    public static function label(string $kind, string $code): string
    {
        foreach (['contracts', 'review', 'operations', 'intake'] as $file) {
            $key = 'appraisal::'.$file.'.'.$kind.'.'.$code;
            if (Lang::has($key)) {
                return __($key);
            }
        }

        return __('appraisal::intake.unspecified');
    }
}
