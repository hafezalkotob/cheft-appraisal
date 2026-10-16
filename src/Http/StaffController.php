<?php

namespace Cheft\Appraisal\Http;

use App\Models\User;
use App\Support\MobileNumber;
use Cheft\Appraisal\Fields;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Message;
use Cheft\Appraisal\Models\Otp;
use Cheft\Appraisal\Services\CorrespondenceService;
use Cheft\Appraisal\Services\Otps;
use Cheft\Appraisal\Services\Sms;
use Cheft\Appraisal\Services\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffController
{
    public function access(Request $r, AppraisalCase $case): void
    {
        abort_unless($r->user()?->can('appraisal.view') && (
            $r->user()->can('appraisal.manage')
            || (int) $case->expert_id === (int) $r->user()->id
        ), 403);

        abort_if($case->status === 'draft', 404);
    }

    public function index(Request $r)
    {
        $r->validate([
            'q' => 'nullable|string|max:100',
            'status' => [
                'nullable',
                Rule::in([
                    'submitted',
                    'assigned',
                    'reviewing',
                    'needs_information',
                    'finalized',
                ]),
            ],
        ]);

        $query = AppraisalCase::where('status', '!=', 'draft')
            ->with(['user', 'expert']);

        if ($r->routeIs('panel.appraisal.assigned')) {
            $query->where('expert_id', $r->user()->id);
        }

        if ($r->filled('q')) {
            $query->where('tracking', $r->input('q'));
        }

        if ($r->filled('status')) {
            $query->where('status', $r->input('status'));
        }

        return view('appraisal::index', [
            'cases' => $query->latest()
                ->paginate(25)
                ->withQueryString(),
            'staff' => true,
        ]);
    }

    public function show(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        $case->load([
            'user',
            'expert',
            'media',
            'reports.expert',
            'responses',
        ]);

        $experts = $r->user()->can('appraisal.manage')
            ? User::with('role.permissions')
                ->whereNull('restricted_at')
                ->get()
                ->filter(
                    fn ($user) => $user->hasPermission('appraisal.review')
                )
            : collect();

        return view('appraisal::case', [
            'case' => $case,
            'staff' => true,
            'experts' => $experts,
        ]);
    }

    public function assign(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        $destination = route('panel.appraisal.show', $case);

        try {
            $validated = $r->validate([
                'expert_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                ],
            ]);

            $expert = User::findOrFail($validated['expert_id']);

            if (
                $expert->isRestricted()
                || ! $expert->can('appraisal.review')
                || ! $expert->hasPermission('panel.access')
                || ! $expert->can('appraisal.view')
            ) {
                throw ValidationException::withMessages([
                    'expert_id' => __(
                        'appraisal::ui.expert_permissions_required'
                    ),
                ]);
            }

            DB::transaction(function () use ($case, $expert) {
                $lockedCase = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    in_array(
                        $lockedCase->status,
                        [
                            'submitted',
                            'assigned',
                            'reviewing',
                            'needs_information',
                        ],
                        true
                    ),
                    409
                );

                $lockedCase->update([
                    'expert_id' => $expert->id,

                    'status' => $lockedCase->status === 'needs_information'
                        ? 'needs_information'
                        : 'assigned',

                    'first_assigned_at' => $lockedCase->first_assigned_at
                        ?? now(),

                    'revision' => $lockedCase->revision + 1,
                ]);
            });
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($destination);
        }

        return redirect()
            ->to($destination)
            ->with('status', __('appraisal::ui.case_assigned'));
    }

    public function review(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        $fields = Fields::validate($r);

        $data = $r->validate([
            'decision' => [
                'nullable',
                Rule::in(['approved', 'rejected']),
            ],
            'public_note' => 'nullable|string|max:10000',
            'internal_note' => 'nullable|string|max:10000',
            'revision' => 'required|integer|min:0',
        ]);

        DB::transaction(function () use ($r, $case, $fields, $data) {
            $case = AppraisalCase::whereKey($case->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                app(Workflow::class)->canReview($r->user(), $case),
                403
            );

            abort_unless(
                in_array($case->status, ['assigned', 'reviewing']),
                409
            );

            if ((int) $data['revision'] !== (int) $case->revision) {
                throw ValidationException::withMessages([
                    'revision' => __('appraisal::ui.case_revision_changed'),
                ]);
            }

            $case->update([
                'review' => $fields,
                'decision' => $data['decision'] ?? null,
                'public_note' => $data['public_note'] ?? null,
                'internal_note' => $data['internal_note'] ?? null,
                'revision' => $case->revision + 1,
                'status' => 'reviewing',
            ]);
        });

        return back()->with(
            'status',
            __('appraisal::ui.review_draft_saved')
        );
    }

    public function information(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        $r->merge([
            'body' => $r->input(
                'body',
                $r->input('information_note')
            ),
        ]);

        try {
            app(CorrespondenceService::class)->send(
                $r,
                $case,
                true,
                'information_request'
            );
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('panel.appraisal.show', $case)
            );
        }

        return redirect()
            ->route('panel.appraisal.show', $case)
            ->with(
                'status',
                __('appraisal::ui.information_request_saved')
            );
    }

    public function signature(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        abort_unless(
            app(Workflow::class)->canReview($r->user(), $case),
            403
        );

        if (
            ! in_array($case->status, ['assigned', 'reviewing'])
            || ! $case->review
            || ! $case->decision
            || ! $case->public_note
        ) {
            throw ValidationException::withMessages([
                'review' => __(
                    'appraisal::ui.review_required_before_signature'
                ),
            ]);
        }

        if (! $r->user()->mobile_verified_at) {
            throw ValidationException::withMessages([
                'mobile' => __(
                    'appraisal::ui.expert_mobile_verification_required'
                ),
            ]);
        }

        $otp = app(Otps::class)->issue(
            $r,
            'signature',
            MobileNumber::normalize($r->user()->mobile),
            $r->user()->id,
            $case->id,
            app(Workflow::class)->digest($case)
        );

        $r->session()->put(
            'appraisal_signature.'.$case->id,
            $otp->id
        );

        return redirect()->route(
            'panel.appraisal.confirm',
            $case
        );
    }

    public function confirm(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        abort_unless(
            app(Workflow::class)->canReview($r->user(), $case),
            403
        );

        $challenge = $r->session()->get(
            'appraisal_signature.'.$case->id
        );

        $otp = $challenge
            ? Otp::find($challenge)
            : null;

        if (
            ! $otp
            || $otp->used_at
            || $otp->expires_at->isPast()
            || $otp->digest !== app(Workflow::class)->digest($case)
            || $case->status === 'finalized'
            || (int) $otp->user_id !== (int) $r->user()->id
        ) {
            return redirect()
                ->route('panel.appraisal.show', $case)
                ->with(
                    'status',
                    __('appraisal::ui.signature_challenge_changed')
                );
        }

        return view(
            'appraisal::signature',
            compact('case', 'challenge')
        );
    }

    public function finalize(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        $rawCode = $r->input('code');

        if (is_string($rawCode)) {
            $r->merge([
                'code' => strtr($rawCode, [
                    '۰' => '0',
                    '۱' => '1',
                    '۲' => '2',
                    '۳' => '3',
                    '۴' => '4',
                    '۵' => '5',
                    '۶' => '6',
                    '۷' => '7',
                    '۸' => '8',
                    '۹' => '9',
                    '٠' => '0',
                    '١' => '1',
                    '٢' => '2',
                    '٣' => '3',
                    '٤' => '4',
                    '٥' => '5',
                    '٦' => '6',
                    '٧' => '7',
                    '٨' => '8',
                    '٩' => '9',
                ]),
            ]);
        }

        $r->validate([
            'code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'challenge' => ['required', 'uuid'],
        ]);

        app(Workflow::class)->finalize($r, $case);

        return redirect()
            ->route('panel.appraisal.show', $case)
            ->with('status', __('appraisal::ui.report_finalized'));
    }

    public function reopen(Request $r, AppraisalCase $case)
    {
        $this->access($r, $case);

        DB::transaction(function () use ($case) {
            $case = AppraisalCase::whereKey($case->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $case->status === 'finalized' && $case->expert_id,
                409
            );

            $case->update([
                'status' => 'assigned',
                'revision' => $case->revision + 1,
                'finalized_at' => null,
            ]);
        });

        return back()->with(
            'status',
            __('appraisal::ui.case_reopened')
        );
    }

    public function messages()
    {
        abort_unless(auth()->user()->can('sms.logs.view'), 403);

        return to_route('panel.sms.logs', ['module' => 'appraisal']);
    }

    public function retry(Request $r, Message $message)
    {
        abort_unless($r->user()->can('settings.sms.update'), 403);
        DB::transaction(function () use ($message) {
            $locked = Message::whereKey($message->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $locked->status === 'failed',
                409
            );

            $locked->update([
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ]);
        });

        app(Sms::class)->deliver($message->fresh());

        return back()->with(
            'status',
            __('appraisal::ui.sms_retry_done')
        );
    }
}
