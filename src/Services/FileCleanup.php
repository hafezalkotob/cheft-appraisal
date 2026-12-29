<?php

namespace Cheft\Appraisal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class FileCleanup
{
    public function enqueue(string $disk, array $paths): void
    {
        foreach (array_unique(array_filter($paths)) as $path) {
            if (str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
                throw new RuntimeException('Cleanup paths must be module-owned relative paths.');
            }
            DB::table('appraisal_file_cleanup')->insertOrIgnore(['disk' => $disk, 'path' => $path,
                'path_hash' => hash('sha256', $disk."\0".$path), 'attempts' => 0, 'last_error' => null,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function run(int $limit = 100): int
    {
        $removed = 0;
        foreach (DB::table('appraisal_file_cleanup')->orderBy('id')->limit($limit)->get() as $item) {
            try {
                $storage = Storage::disk($item->disk);
                if ($storage->exists($item->path) && ! $storage->delete($item->path)) {
                    throw new RuntimeException('File deletion failed.');
                }
                DB::table('appraisal_file_cleanup')->where('id', $item->id)->delete();
                $removed++;
            } catch (\Throwable $exception) {
                DB::table('appraisal_file_cleanup')->where('id', $item->id)->update([
                    'attempts' => $item->attempts + 1, 'last_error' => $exception::class, 'updated_at' => now(),
                ]);
            }
        }

        return $removed;
    }
}
