<?php

namespace Cheft\Appraisal\Services;

use Cheft\Appraisal\Http\PortalController;
use Cheft\Appraisal\Http\StaffController;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Correspondence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CorrespondenceService
{
    public function send(
        Request $request,
        AppraisalCase $case,
        bool $staff,
        string $kind = 'message',
    ): Correspondence {
        $data = $request->validate([
            'body' => [
                'required',
                'string',
                'max:10000',
            ],

            'attachments' => [
                'nullable',
                'array',
                'max:5',
            ],

            'attachments.*' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp,pdf',
                'max:10240',
            ],
        ], [], [
            'body' => __('appraisal::correspondence.body'),
            'attachments' => __('appraisal::correspondence.attachments'),
            'attachments.*' => __('appraisal::correspondence.attachment'),
        ]);

        $disk = Storage::disk(config('appraisal.disk'));
        $storedPaths = [];

        try {
            return DB::transaction(function () use (
                $request,
                $case,
                $staff,
                $kind,
                $data,
                $disk,
                &$storedPaths
            ) {
                $lockedCase = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($staff) {
                    app(StaffController::class)->access(
                        $request,
                        $lockedCase
                    );

                    abort_unless(
                        app(Workflow::class)->canReview(
                            $request->user(),
                            $lockedCase
                        ),
                        403
                    );
                } else {
                    app(PortalController::class)->own(
                        $request,
                        $lockedCase
                    );
                }

                if (! in_array(
                    $lockedCase->status,
                    ['assigned', 'reviewing', 'needs_information'],
                    true
                )) {
                    throw ValidationException::withMessages([
                        'body' => __(
                            'appraisal::correspondence.unavailable'
                        ),
                    ]);
                }

                // Only the responsible expert can request information.
                abort_unless(
                    $kind === 'message'
                        || ($staff && $kind === 'information_request'),
                    403
                );

                $applicant = $staff
                    ? null
                    : $request->attributes->get('applicant');

                $user = $request->user();

                if ($staff) {
                    $senderName = trim(
                        ($user->first_name ?? '')
                        .' '.
                        ($user->last_name ?? '')
                    );

                    $senderName = $user->name
                        ?: ($senderName ?: $user->mobile);
                } else {
                    $senderName = trim(
                        ($applicant->first_name ?? '')
                        .' '.
                        ($applicant->last_name ?? '')
                    );

                    $senderName = $senderName ?: $applicant->mobile;
                }

                $message = Correspondence::create([
                    'case_id' => $lockedCase->id,
                    'user_id' => $user?->id,
                    'applicant_id' => $applicant?->id,
                    'sender_type' => $staff ? 'expert' : 'applicant',
                    'sender_name' => $senderName,
                    'kind' => $kind,
                    'body' => $data['body'],
                ]);

                foreach ($request->file('attachments', []) as $file) {
                    $name = Str::uuid().'.'.$file->extension();

                    $path = $disk->putFileAs(
                        'correspondences/'.$lockedCase->id,
                        $file,
                        $name
                    );

                    if ($path === false) {
                        throw new \RuntimeException(
                            'The correspondence attachment could not be stored.'
                        );
                    }

                    $storedPaths[] = $path;

                    $message->files()->create([
                        'path' => $path,

                        'name' => mb_substr(
                            basename($file->getClientOriginalName()),
                            0,
                            200
                        ),

                        'mime' => $file->getMimeType()
                            ?: 'application/octet-stream',

                        'bytes' => $file->getSize(),
                    ]);
                }

                $previousStatus = $lockedCase->status;

                if ($kind === 'information_request') {
                    $lockedCase->status = 'needs_information';
                    $lockedCase->information_note = $data['body'];
                } elseif (
                    ! $staff
                    && $previousStatus === 'needs_information'
                ) {
                    $lockedCase->status = 'assigned';
                    $lockedCase->information_note = null;
                }

                $lockedCase->revision++;
                $lockedCase->save();

                app(Workflow::class)->event(
                    $lockedCase,
                    $kind === 'information_request'
                        ? 'information_requested'
                        : 'correspondence_sent',
                    [
                        'correspondence_id' => $message->id,
                        'sender_type' => $message->sender_type,
                        'attachment_count' => count($storedPaths),
                    ],
                    $user?->id
                );

                if (
                    ! $staff
                    && $previousStatus === 'needs_information'
                ) {
                    app(Workflow::class)->event(
                        $lockedCase,
                        'information_completed',
                        [
                            'correspondence_id' => $message->id,
                        ],
                        $user?->id
                    );
                }

                if (
                    $kind === 'information_request'
                    && $previousStatus !== 'needs_information'
                ) {
                    app(Sms::class)->enqueue(
                        'information',
                        $lockedCase
                    );
                }

                return $message->load('files');
            });
        } catch (\Throwable $exception) {
            if ($storedPaths !== []) {
                $disk->delete($storedPaths);
            }

            throw $exception;
        }
    }
}