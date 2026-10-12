<?php

namespace Cheft\Appraisal\Services;

use Cheft\Appraisal\Models\AppraisalCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CaseDeletion
{
    /**
     * Call only after authorization, inside a transaction,
     * with the case row locked.
     */
    public function deleteLocked(AppraisalCase $case): void
    {
        abort_if($case->asset()->exists(), 403);

        $caseId = $case->id;

        $notifications = DB::table('appraisal_messages')
            ->where('case_id', $caseId)
            ->lockForUpdate()
            ->get();

        if ($notifications->contains('status', 'sending')) {
            throw ValidationException::withMessages([
                'case' => __('appraisal::trash.delivery_in_progress'),
            ]);
        }

        $media = DB::table('appraisal_media')
            ->where('case_id', $caseId)
            ->get(['path', 'thumbnail']);

        $correspondenceIds = DB::table('appraisal_correspondences')
            ->where('case_id', $caseId)
            ->pluck('id');

        $attachmentPaths = DB::table('appraisal_correspondence_files')
            ->whereIn('correspondence_id', $correspondenceIds)
            ->pluck('path');

        $paths = [];

        foreach ($media as $image) {
            $paths[] = $image->path;

            if ($image->thumbnail) {
                $paths[] = $image->thumbnail;
            }
        }

        foreach ($attachmentPaths as $path) {
            $paths[] = $path;
        }

        app(FileCleanup::class)->enqueue(
            config('appraisal.disk'),
            $paths
        );

        DB::table('appraisal_correspondence_files')
            ->whereIn('correspondence_id', $correspondenceIds)
            ->delete();

        foreach ([
            'appraisal_correspondences',
            'appraisal_responses',
            'appraisal_reports',
            'appraisal_media',
            'appraisal_otps',
            'appraisal_events',
            'appraisal_messages',
        ] as $table) {
            DB::table($table)
                ->where('case_id', $caseId)
                ->delete();
        }

        $case->forceDelete();
    }
}