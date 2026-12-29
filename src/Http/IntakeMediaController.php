<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class IntakeMediaController
{
    public function __construct(private readonly CaseAccess $access) {}

    public function show(Request $request, int $case, int $media)
    {
        $this->access->query((int) $request->user()->id)->findOrFail($case);
        $file = Media::where('case_id', $case)->where('state', 'stored')->findOrFail($media);

        return Storage::disk($file->disk)->response($file->path, basename($file->path), ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
