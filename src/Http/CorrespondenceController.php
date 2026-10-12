<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\CorrespondenceFile;
use Cheft\Appraisal\Services\CorrespondenceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CorrespondenceController
{
    public function applicant(Request $request, AppraisalCase $case)
    {
        app(PortalController::class)->own($request, $case);

        try {
            app(CorrespondenceService::class)->send(
                $request,
                $case,
                false
            );
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('appraisal.show', $case)
            );
        }

        return redirect()
            ->route('appraisal.show', $case)
            ->with(
                'status',
                __('appraisal::correspondence.sent')
            );
    }

    public function expert(Request $request, AppraisalCase $case)
    {
        app(StaffController::class)->access($request, $case);

        try {
            app(CorrespondenceService::class)->send(
                $request,
                $case,
                true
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
                __('appraisal::correspondence.sent')
            );
    }

    public function download(
        Request $request,
        CorrespondenceFile $file,
    ) {
        $case = $file->correspondence->appraisalCase;

        if ($request->routeIs('panel.*')) {
            app(StaffController::class)->access($request, $case);
        } else {
            app(PortalController::class)->own($request, $case);
        }

        $disk = Storage::disk(config('appraisal.disk'));

        abort_unless($disk->exists($file->path), 404);

        return $disk->download(
            $file->path,
            $file->name,
            [
                'Content-Type' => $file->mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }
}