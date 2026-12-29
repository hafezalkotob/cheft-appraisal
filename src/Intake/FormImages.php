<?php

namespace Cheft\Appraisal\Intake;

use App\Models\Setting;
use Cheft\Appraisal\Models\Media;
use Cheft\Appraisal\Models\Next\CaseFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FormImages
{
    public static function fields(array $snapshot): array
    {
        return array_column(array_values(array_filter($snapshot['fields'] ?? [], fn ($field) => $field['type'] === 'image')), null, 'input_key');
    }

    public function merge(CaseFile $case, array $snapshot, array $answers, array $uploads, array $remove, array &$paths): array
    {
        $fields = self::fields($snapshot);
        foreach (array_unique([...array_keys($uploads), ...array_keys($remove)]) as $key) {
            if (! isset($fields[$key])) {
                throw ValidationException::withMessages(['images' => __('appraisal::definitions.unknown_answers')]);
            }
        }
        $rules = $labels = [];
        foreach ($uploads as $key => $file) {
            $rules['images.'.$key] = ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp',
                'max:'.(int) Setting::valueFor('appraisal', 'max_image_kb', (string) config('appraisal.max_image_kb')),
                'dimensions:max_width=20000,max_height=20000'];
            $labels['images.'.$key] = $fields[$key]['label'];
        }
        Validator::make(['images' => $uploads], $rules, [], $labels)->validate();
        foreach ($fields as $key => $field) {
            if (empty($remove[$key]) && ! isset($uploads[$key])) {
                continue;
            }
            Media::where('case_id', $case->id)->where('form_input_key', $key)->where('state', 'stored')->update(['state' => 'retired']);
            unset($answers[$key]);
            if (! isset($uploads[$key])) {
                continue;
            }
            $count = $case->media()->where('state', 'stored')->count();
            if ($count >= (int) Setting::valueFor('appraisal', 'max_images', (string) config('appraisal.max_images'))) {
                throw ValidationException::withMessages(['images.'.$key => __('appraisal::intake.image_limit')]);
            }
            /** @var UploadedFile $file */
            $file = $uploads[$key];
            $disk = config('appraisal.disk');
            $path = $file->store('cases/'.$case->id.'/form-images', $disk);
            $paths[] = $path;
            $media = Media::create(['case_id' => $case->id, 'uploader_id' => $case->user_id, 'disk' => $disk,
                'path' => $path, 'form_input_key' => $key, 'name' => basename($path), 'mime' => $file->getMimeType(),
                'bytes' => $file->getSize(), 'position' => $count, 'is_primary' => $count === 0,
                'visibility' => 'private', 'state' => 'stored', 'content_digest' => hash_file('sha256', $file->getRealPath())]);
            $answers[$key] = (int) $media->id;
        }
        $this->validateReferences($case, $snapshot, $answers);

        return $answers;
    }

    public function validateReferences(CaseFile $case, array $snapshot, array $answers): void
    {
        foreach (self::fields($snapshot) as $key => $field) {
            if (empty($answers[$key])) {
                continue;
            }
            if (! Media::where('case_id', $case->id)->where('form_input_key', $key)->where('state', 'stored')
                ->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp'])->whereKey($answers[$key])->exists()) {
                throw ValidationException::withMessages(['answers.'.$key => __('appraisal::intake.invalid_image')]);
            }
        }
    }
}
