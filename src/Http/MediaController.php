<?php

namespace Cheft\Appraisal\Http;

use App\Models\Setting;
use Cheft\Appraisal\ImageCategories;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class MediaController
{
    public function upload(Request $r, AppraisalCase $case)
    {
        app(PortalController::class)->own($r, $case);

        $uploadedFile = $r->file('image');

        if ($uploadedFile && ! $uploadedFile->isValid()) {
            $message = match ($uploadedFile->getError()) {
                UPLOAD_ERR_INI_SIZE => __('appraisal::images.errors.php_size', [
                    'limit' => ini_get('upload_max_filesize'),
                ]),

                UPLOAD_ERR_FORM_SIZE => __('appraisal::images.errors.form_size'),

                UPLOAD_ERR_PARTIAL => __('appraisal::images.errors.partial'),

                UPLOAD_ERR_NO_FILE => __('appraisal::images.errors.required'),

                UPLOAD_ERR_NO_TMP_DIR,
                UPLOAD_ERR_CANT_WRITE => __('appraisal::images.errors.server_storage'),

                UPLOAD_ERR_EXTENSION => __('appraisal::images.errors.extension'),

                default => __('appraisal::images.errors.upload_failed'),
            };

            throw ValidationException::withMessages([
                'image' => $message,
            ]);
        }

        $max = (int) Setting::valueFor(
            'appraisal',
            'max_image_kb',
            (string) config('appraisal.max_image_kb')
        );

        $validated = $r->validate([
            'category' => [
                'required',
                'string',
                Rule::in(ImageCategories::keys()),
            ],

            'image' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.$max,
                'dimensions:max_width=20000,max_height=20000',
            ],
            ], [
                'category.required' => __('appraisal::images.errors.category'),
                'category.in' => __('appraisal::images.errors.category'),

                'image.required' => __('appraisal::images.errors.required'),
                'image.uploaded' => __('appraisal::images.errors.upload_failed'),
                'image.file' => __('appraisal::images.errors.invalid_file'),
                'image.image' => __('appraisal::images.errors.invalid_image'),
                'image.mimes' => __('appraisal::images.errors.format'),
                'image.max' => __('appraisal::images.errors.module_size', [
                    'limit' => number_format($max / 1024, 2),
                ]),
                'image.dimensions' => __('appraisal::images.errors.dimensions'),
            ], [
                'category' => __('appraisal::images.category'),
                'image' => __('appraisal::ui.upload_image'),
            ]);

        $file = $r->file('image');
        $disk = Storage::disk(config('appraisal.disk'));

        $path = 'cases/'.$case->id.'/'.Str::uuid().'.'.$file->extension();
        $thumbnail = null;

        try {
            $disk->put(
                $path,
                file_get_contents($file->getRealPath())
            );

            // Keep the original file; create a thumbnail when GD is available.
            $size = getimagesize($file->getRealPath());

            if (
                function_exists('imagecreatefromstring')
                && $size
                && $size[0] * $size[1] <= 25000000
            ) {
                $source = @imagecreatefromstring(
                    file_get_contents($file->getRealPath())
                );

                if ($source) {
                    $ratio = min(1, 600 / max($size[0], $size[1]));

                    $small = imagecreatetruecolor(
                        max(1, (int) ($size[0] * $ratio)),
                        max(1, (int) ($size[1] * $ratio))
                    );

                    $white = imagecolorallocate($small, 255, 255, 255);
                    imagefill($small, 0, 0, $white);

                    imagecopyresampled(
                        $small,
                        $source,
                        0,
                        0,
                        0,
                        0,
                        imagesx($small),
                        imagesy($small),
                        $size[0],
                        $size[1]
                    );

                    ob_start();
                    imagejpeg($small, null, 85);
                    $bytes = ob_get_clean();

                    imagedestroy($source);
                    imagedestroy($small);

                    $thumbnail = 'cases/'.$case->id.'/'
                        .Str::uuid().'-thumb.jpg';

                    $disk->put($thumbnail, $bytes);
                }
            }

                $media = DB::transaction(function () use (
                    $case,
                    $file,
                    $path,
                    $thumbnail,
                    $validated
                ) {
                $locked = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless($locked->status === 'draft', 409);

                $count = $locked->media()->count();

                $limit = (int) Setting::valueFor(
                    'appraisal',
                    'max_images',
                    (string) config('appraisal.max_images')
                );

                if ($count >= $limit) {
                    throw ValidationException::withMessages([
                        'image' => __('appraisal::ui.image_limit_reached', [
                            'count' => $limit,
                        ]),
                    ]);
                }

                $media = Media::create([
                    'case_id' => $locked->id,
                    'category' => $validated['category'],
                    'path' => $path,
                    'thumbnail' => $thumbnail,
                    'mime' => $file->getMimeType(),
                    'name' => mb_substr(
                        basename($file->getClientOriginalName()),
                        0,
                        200
                    ),
                    'bytes' => $file->getSize(),
                    'position' => $count,
                    'is_primary' => $validated['category'] === 'front'
                        && ! $locked->media()->where('is_primary', true)->exists(),
                ]);

                $locked->revision++;
                $locked->save();

                return $media;
            });
        } catch (\Throwable $e) {
            $disk->delete(array_filter([$path, $thumbnail]));

            throw $e;
        }

        return response()->json([
            'id' => $media->id,
            'name' => $media->name,
            'bytes' => (int) $media->bytes,
            'mime' => $media->mime,
            'is_primary' => $media->is_primary,
            'category' => $media->category,
            'category_label' => ImageCategories::label(
                $media->category
            ),
            'url' => route('appraisal.media', $media),
            'thumbnail' => route('appraisal.media', [
                'media' => $media->id,
                'thumb' => 1,
            ]),
            'delete' => route('appraisal.media.delete', $media),
            'primary' => route('appraisal.media.primary', $media),
            'position' => route('appraisal.media.position', $media),
        ], 201);
    }

    public function show(Request $r, Media $media)
    {
        $case = $media->appraisalCase;

        if ($r->routeIs('panel.*')) {
            app(StaffController::class)->access($r, $case);
        } else {
            app(PortalController::class)->own($r, $case);
        }

        $thumb = $r->boolean('thumb') && $media->thumbnail;

        return Storage::disk(config('appraisal.disk'))->response(
            $thumb ? $media->thumbnail : $media->path,
            null,
            [
                'Content-Type' => $thumb ? 'image/jpeg' : $media->mime,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    public function modify(Request $r, Media $media, string $operation)
    {
        app(PortalController::class)->own($r, $media->appraisalCase);

        DB::transaction(function () use ($r, $media, $operation) {
            $case = AppraisalCase::whereKey($media->case_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($case->status === 'draft', 409);

            $media = Media::findOrFail($media->id);

            if ($operation === 'delete') {
                $primary = $media->is_primary;

                $media->delete();

                if (
                    $primary
                    && ($next = $case->media()
                        ->where('category', 'front')
                        ->first())
                ) {
                    $next->update(['is_primary' => true]);
                }

                DB::afterCommit(
                    fn () => Storage::disk(config('appraisal.disk'))
                        ->delete(array_filter([
                            $media->path,
                            $media->thumbnail,
                        ]))
                );
            } elseif ($operation === 'primary') {
                if ($media->category !== 'front') {
                    throw ValidationException::withMessages([
                        'image' => __('appraisal::images.primary_front_only'),
                    ]);
                }
                $case->media()->update(['is_primary' => false]);

                $media->update(['is_primary' => true]);
            } else {
                $data = $r->validate([
                    'position' => 'required|integer|min:0|max:1000',
                ]);

                $items = $case->media()->get();

                $ordered = $items
                    ->reject(fn ($item) => $item->id === $media->id)
                    ->values()
                    ->all();

                array_splice(
                    $ordered,
                    min((int) $data['position'], count($ordered)),
                    0,
                    [$media]
                );

                foreach ($ordered as $index => $item) {
                    $item->update(['position' => $index]);
                }
            }

            $case->revision++;
            $case->save();
        });

        return response()->json([
            'ok' => true,
            'primary_id' => Media::where('case_id', $media->case_id)
                ->where('is_primary', true)
                ->value('id'),
        ]);
    }

    public function delete(Request $r, Media $media)
    {
        return $this->modify($r, $media, 'delete');
    }

    public function primary(Request $r, Media $media)
    {
        return $this->modify($r, $media, 'primary');
    }

    public function position(Request $r, Media $media)
    {
        return $this->modify($r, $media, 'position');
    }
}