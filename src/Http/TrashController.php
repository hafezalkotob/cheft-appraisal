<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Services\CaseTrash;
use Cheft\Appraisal\Services\Workflow;
use Cheft\Appraisal\Services\CaseDeletion;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class TrashController
{
    public function index(Request $request)
    {
        $access = app(CaseTrash::class);

        abort_unless(
            $access->canViewTrash($request->user()),
            403
        );

        $query = AppraisalCase::onlyTrashed()
            ->with(['applicant', 'expert']);

        if (! $request->user()->can('appraisal.manage')) {
            $query->where('expert_id', $request->user()->id);
        }

        return view('appraisal::trash', [
            'cases' => $query
                ->orderByDesc('deleted_at')
                ->orderByDesc('id')
                ->paginate(25),
        ]);
    }

    public function applicantDelete(
        Request $request,
        AppraisalCase $case,
    ) {
        return $this->deleteRequest($request, $case, false);
    }

    public function staffDelete(
        Request $request,
        AppraisalCase $case,
    ) {
        return $this->deleteRequest($request, $case, true);
    }

    private function deleteRequest(
        Request $request,
        AppraisalCase $case,
        bool $staff,
    ) {
        $destination = $staff
            ? 'panel.appraisal.index'
            : 'appraisal.index';

        try {
            $deletedDirectly = DB::transaction(
                function () use ($request, $case, $staff) {
                    $lockedCase = AppraisalCase::whereKey($case->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $access = app(CaseTrash::class);

                    abort_unless(
                        $access->canDelete($request, $lockedCase, $staff),
                        403
                    );

                    if ($access->canDeleteDirectly($lockedCase)) {
                        app(CaseDeletion::class)->deleteLocked($lockedCase);

                        return true;
                    }

                    // Applicants can only delete cases eligible for direct deletion.
                    abort_unless($staff, 403);

                    app(Workflow::class)->event(
                        $lockedCase,
                        'trashed',
                        ['sender_type' => 'staff'],
                        $request->user()->id
                    );

                    DB::table('appraisal_otps')
                        ->where('case_id', $lockedCase->id)
                        ->whereNull('used_at')
                        ->update([
                            'used_at' => now(),
                            'updated_at' => now(),
                        ]);

                    DB::table('appraisal_messages')
                        ->where('case_id', $lockedCase->id)
                        ->whereIn('status', ['pending', 'failed'])
                        ->update([
                            'status' => 'cancelled',
                            'updated_at' => now(),
                        ]);

                    $lockedCase->revision++;
                    $lockedCase->save();
                    $lockedCase->delete();

                    return false;
                }
            );
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route($destination));
        }

        return redirect()
            ->route($destination)
            ->with(
                'status',
                $deletedDirectly
                    ? __('appraisal::trash.direct_deleted')
                    : __('appraisal::trash.moved')
            );
    }

    public function restore(
        Request $request,
        AppraisalCase $case,
    ) {
        DB::transaction(function () use ($request, $case) {
            $lockedCase = AppraisalCase::onlyTrashed()
                ->whereKey($case->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                app(CaseTrash::class)->canRestore(
                    $request->user(),
                    $lockedCase
                ),
                403
            );

            $lockedCase->restore();
            $lockedCase->revision++;
            $lockedCase->save();

            app(Workflow::class)->event(
                $lockedCase,
                'restored',
                [],
                $request->user()->id
            );
        });

        return redirect()
            ->route('panel.appraisal.trash.index')
            ->with('status', __('appraisal::trash.restored'));
    }

    public function forceDelete(
        Request $request,
        AppraisalCase $case,
    ) {
        try {
            DB::transaction(function () use ($request, $case) {
                $lockedCase = AppraisalCase::onlyTrashed()
                    ->whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    app(CaseTrash::class)->canForceDelete(
                        $request->user(),
                        $lockedCase
                    ),
                    403
                );

                app(CaseDeletion::class)->deleteLocked($lockedCase);
            });
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('panel.appraisal.trash.index')
            );
        }

        return redirect()
            ->route('panel.appraisal.trash.index')
            ->with('status', __('appraisal::trash.force_deleted'));
    }
}