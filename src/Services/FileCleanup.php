<?php

namespace Cheft\Appraisal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FileCleanup
{
    public function enqueue(string $disk, array $paths): void
    {
        foreach (array_unique(array_filter($paths)) as $path) {
            DB::table('appraisal_file_cleanup')->insertOrIgnore([
                'disk' => $disk,
                'path' => $path,
                'path_hash' => hash('sha256', $disk."\0".$path),
                'attempts' => 0,
                'last_error' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function run(int $limit = 100): int
    {
        $ids = DB::table('appraisal_file_cleanup')
            ->orderBy('attempts')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $removed = 0;

        foreach ($ids as $id) {
            $success = DB::transaction(function () use ($id) {
                $item = DB::table('appraisal_file_cleanup')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (! $item) {
                    return false;
                }

                try {
                    $disk = Storage::disk($item->disk);

                    if (
                        $disk->exists($item->path)
                        && ! $disk->delete($item->path)
                    ) {
                        throw new \RuntimeException(
                            'The file could not be deleted.'
                        );
                    }
                } catch (\Throwable $exception) {
                    DB::table('appraisal_file_cleanup')
                        ->where('id', $item->id)
                        ->update([
                            'attempts' => $item->attempts + 1,
                            'last_error' => mb_substr(
                                $exception->getMessage(),
                                0,
                                2000
                            ),
                            'updated_at' => now(),
                        ]);

                    return false;
                }

                DB::table('appraisal_file_cleanup')
                    ->where('id', $item->id)
                    ->delete();

                return true;
            });

            if ($success) {
                $removed++;
            }
        }

        return $removed;
    }

    public function canForceDelete(
        ?User $user,
        AppraisalCase $case,
    ): bool {
        return $case->trashed()
            && $this->canAccess($user, $case)
            && $user->can('appraisal.force-delete')
            && ! $case->asset()->exists();
    }
}