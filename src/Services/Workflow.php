<?php

namespace Cheft\Appraisal\Services;

use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Report;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class Workflow
{
    public function canReview($user, AppraisalCase $case): bool
    {
        return $user
            && ! $user->isRestricted()
            && $user->can('appraisal.review')
            && (int) $case->expert_id === (int) $user->id;
    }

    public function digest(AppraisalCase $case): string
    {
        return hash('sha256', json_encode([
            $case->id,
            $case->expert_id,
            $case->revision,
            $case->review,
            $case->decision,
            $case->public_note,
            $case->internal_note,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function finalize(Request $r, AppraisalCase $case): void
    {
        $error = DB::transaction(function () use ($r, $case) {
            $case = AppraisalCase::whereKey($case->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $this->canReview($r->user(), $case),
                403
            );

            abort_unless(
                in_array($case->status, ['assigned', 'reviewing'])
                    && $case->review
                    && $case->decision
                    && $case->public_note,
                409
            );

            abort_unless(
                $r->user()->mobile_verified_at,
                403,
                __('appraisal::ui.expert_mobile_verification_required')
            );

            $mobile = \App\Support\MobileNumber::normalize(
                $r->user()->mobile
            );

            $error = app(Otps::class)->consume(
                $r,
                $r->input('challenge'),
                'signature',
                $mobile,
                $r->user()->id,
                $case->id,
                $this->digest($case)
            );

            if ($error) {
                return $error;
            }

            Report::create([
                'case_id' => $case->id,
                'expert_id' => $r->user()->id,
                'revision' => $case->revision,
                'fields' => $case->review,
                'decision' => $case->decision,
                'public_note' => $case->public_note,
                'internal_note' => $case->internal_note,
                'digest' => $this->digest($case),
                'ip' => $r->ip(),
                'signed_at' => now(),
            ]);

            $case->update([
                'status' => 'finalized',
                'finalized_at' => now(),
            ]);

            app(Sms::class)->enqueue('result', $case);

            return null;
        });

        if ($error) {
            throw ValidationException::withMessages([
                'code' => $error,
            ]);
        }
    }
}