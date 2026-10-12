<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\ApplicantFields;
use Cheft\Appraisal\ImageCategories;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Response;
use Cheft\Appraisal\Services\Sms;
use Cheft\Appraisal\Services\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\UniqueConstraintViolationException;

class PortalController
{
    public function own(Request $r, AppraisalCase $case): void
    {
        abort_unless(
            (int) $case->applicant_id
                === (int) $r->attributes->get('applicant')->id,
            404
        );
    }

    public function index(Request $r)
    {
        $cases = AppraisalCase::where(
            'applicant_id',
            $r->attributes->get('applicant')->id
        )
            ->latest()
            ->paginate(20);

        return view('appraisal::index', [
            'cases' => $cases,
            'staff' => false,
        ]);
    }

    public function create(Request $r)
    {
        $applicantId = $r->attributes->get('applicant')->id;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $tracking = chr(random_int(65, 90))
                .chr(random_int(65, 90))
                .random_int(100000, 999999);

            try {
                $case = AppraisalCase::create([
                    'applicant_id' => $applicantId,
                    'tracking' => $tracking,
                    'declared' => [],
                ]);

                return redirect()->route(
                    'appraisal.show',
                    $case
                );
            } catch (UniqueConstraintViolationException $exception) {
                // Retry only when the generated tracking code already exists.
                if (! AppraisalCase::where('tracking', $tracking)->exists()) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'tracking' => __('appraisal::ui.tracking_generation_failed'),
        ])->redirectTo(route('appraisal.index'));
    }

    public function show(Request $r, AppraisalCase $case)
    {
        $this->own($r, $case);

        $case->load([
            'media',
            'reports',
            'responses',
            'applicant',
            'correspondences.files',
        ]);

        return view('appraisal::case', [
            'case' => $case,
            'staff' => false,
        ]);
    }

    public function save(Request $r, AppraisalCase $case)
    {
        $this->own($r, $case);
        abort_unless($case->status === 'draft', 409);

        try {
            $data = $r->validate([
                'capacity' => [
                    'required',
                    Rule::in(['owner', 'representative']),
                ],

                'action' => [
                    'required',
                    Rule::in(['draft', 'submit']),
                ],
            ]);

            $submitting = $data['action'] === 'submit';

            $fields = ApplicantFields::validate(
                $r,
                $submitting
            );

            DB::transaction(function () use (
                $case,
                $fields,
                $data,
                $submitting
            ) {
                $lockedCase = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless($lockedCase->status === 'draft', 409);

                $previousStatus = $lockedCase->status;

                if ($submitting) {
                    $presentCategories = $lockedCase->media()
                        ->whereNotNull('category')
                        ->pluck('category')
                        ->unique()
                        ->all();

                    $missingCategories = array_values(array_diff(
                        ImageCategories::required(),
                        $presentCategories
                    ));

                    if ($missingCategories !== []) {
                        $labels = array_map(
                            fn ($category) => ImageCategories::label(
                                $category
                            ),
                            $missingCategories
                        );

                        throw ValidationException::withMessages([
                            'images' => __(
                                'appraisal::images.missing_categories',
                                [
                                    'categories' => implode('، ', $labels),
                                ]
                            ),
                        ]);
                    }

                    $minimumImages = (int) config(
                        'appraisal.min_images',
                        1
                    );

                    if ($lockedCase->media()->count() < $minimumImages) {
                        throw ValidationException::withMessages([
                            'images' => __(
                                'appraisal::ui.minimum_images_required',
                                [
                                    'count' => $minimumImages,
                                ]
                            ),
                        ]);
                    }

                    $lockedCase->status = $lockedCase->expert_id
                        ? 'assigned'
                        : 'submitted';

                    $lockedCase->submitted_at ??= now();
                }

                $lockedCase->declared = array_replace(
                    $lockedCase->declared ?? [],
                    $fields
                );

                $lockedCase->capacity = $data['capacity'];
                $lockedCase->revision++;
                $lockedCase->save();

                if ($submitting) {
                    app(Workflow::class)->event(
                        $lockedCase,
                        $previousStatus === 'draft'
                            ? 'submitted'
                            : 'information_completed'
                    );

                    app(Sms::class)->enqueue(
                        'submitted',
                        $lockedCase
                    );
                }
            });
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('appraisal.show', $case)
            );
        }

        return redirect()
            ->route('appraisal.show', $case)
            ->with(
                'status',
                $submitting
                    ? __('appraisal::ui.request_submitted', [
                        'tracking' => $case->tracking,
                    ])
                    : __('appraisal::ui.draft_saved')
            );
    }

    public function respond(Request $r, AppraisalCase $case)
    {
        $this->own($r, $case);

        try {
            $data = $r->validate([
                'choice' => [
                    'required',
                    Rule::in(['accept', 'reconsider', 'question']),
                ],

                'comment' => [
                    'nullable',
                    'string',
                    'max:5000',
                ],
            ]);

            DB::transaction(function () use ($case, $data) {
                $lockedCase = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $lockedCase->status === 'finalized',
                    409
                );

                $report = $lockedCase->reports()->firstOrFail();

                abort_if(
                    Response::where('report_id', $report->id)
                        ->where(
                            'applicant_id',
                            $lockedCase->applicant_id
                        )
                        ->exists(),
                    409
                );

                Response::create($data + [
                    'case_id' => $lockedCase->id,
                    'report_id' => $report->id,
                    'applicant_id' => $lockedCase->applicant_id,
                ]);

                app(Workflow::class)->event(
                    $lockedCase,
                    'applicant_response',
                    [
                        'choice' => $data['choice'],
                    ]
                );
            });
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('appraisal.show', $case)
            );
        }

        return redirect()
            ->route('appraisal.show', $case)
            ->with(
                'status',
                __('appraisal::ui.applicant_response_saved')
            );
    }
}