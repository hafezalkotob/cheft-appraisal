<?php

namespace Cheft\Appraisal\Services;

use App\Support\SettingsStore;
use FilesystemIterator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class Uninstaller
{
    // Children must be dropped before parents. Never disable foreign keys.
    public const TABLES = [
        'appraisal_correspondence_files',
        'appraisal_correspondences',
        'appraisal_assets',
        'appraisal_responses',
        'appraisal_otps',
        'appraisal_reports',
        'appraisal_media',
        'appraisal_messages',
        'appraisal_cases',
        'appraisal_file_cleanup',
    ];

    public function __construct(
        private readonly Filesystem $files
    ) {}

    public function publishedPaths(): array
    {
        return [
            [public_path(), 'vendor/cheft-appraisal'],
            [config_path(), 'appraisal.php'],
            [resource_path(), 'views/vendor/appraisal'],
            [lang_path(), 'vendor/appraisal'],
        ];
    }

    public function migrationNames(): array
    {
        return array_map(
            fn (string $path): string => pathinfo(
                $path,
                PATHINFO_FILENAME
            ),
            $this->files->glob(
                __DIR__.'/../../database/migrations/*.php'
            ),
        );
    }

    public function preview(bool $purge): array
    {
        $rows = [];

        foreach ($this->publishedPaths() as [$base, $relative]) {
            $rows[] = [
                'Published resource',
                $base.'/'.$relative,
            ];
        }

        if ($purge) {
            $schema = DB::connection()->getSchemaBuilder();

            foreach (self::TABLES as $table) {
                $rows[] = [
                    $table,
                    $schema->hasTable($table)
                        ? DB::table($table)->count().' rows; DROP TABLE'
                        : 'Not present',
                ];
            }

            $rows[] = [
                'Private files',
                storage_path('app/appraisal-private'),
            ];

            $rows[] = [
                'Settings',
                'settings.group = appraisal',
            ];

            $rows[] = [
                'Permissions',
                'appraisal.* and their role assignments',
            ];

            $rows[] = [
                'Migration history',
                implode(', ', $this->migrationNames()),
            ];
        }

        return $rows;
    }

    public function preflight(bool $purge): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (preg_match(
                '/\bappraisal:maintain\b/',
                $event->command ?? ''
            )) {
                throw new RuntimeException(
                    'Remove the appraisal:maintain schedule entry before uninstalling. Stop running schedulers too.'
                );
            }
        }

        foreach ($this->publishedPaths() as [$base, $relative]) {
            $this->assertNoLinks($base, $relative);
        }

        $schema = DB::connection()->getSchemaBuilder();

        if (
            $schema->hasTable('appraisal_messages')
            && DB::table('appraisal_messages')
                ->where('status', 'sending')
                ->exists()
        ) {
            throw new RuntimeException(
                'An appraisal SMS is marked as sending. Stop the sender and resolve its delivery state before uninstalling.'
            );
        }

        if (! $purge) {
            return;
        }

        $this->assertOwnedDisk(
            (string) config('appraisal.disk', 'appraisal')
        );

        $this->assertNoLinks(
            storage_path(),
            'app/appraisal-private'
        );

        $this->assertNoExternalDependencies();

        // Old cleanup entries can refer to a different disk. They must belong
        // to the same dedicated root, otherwise a purge cannot be complete.
        if ($schema->hasTable('appraisal_file_cleanup')) {
            foreach (
                DB::table('appraisal_file_cleanup')
                    ->distinct()
                    ->pluck('disk')
                as $disk
            ) {
                $this->assertOwnedDisk($disk);
            }
        }
    }

    public function execute(bool $purge): void
    {
        // Revalidate after confirmation and before the first mutation.
        $this->preflight($purge);

        if ($purge) {
            $this->removePath(
                storage_path(),
                'app/appraisal-private'
            );

            $schema = DB::connection()->getSchemaBuilder();

            foreach (self::TABLES as $table) {
                $schema->dropIfExists($table);
            }

            // DDL is not transactional on every database. Do not claim a
            // global rollback: keep this operation safe to run again.
            DB::transaction(function () use ($schema): void {
                if ($schema->hasTable('settings')) {
                    DB::table('settings')
                        ->where('group', 'appraisal')
                        ->delete();
                }

                if ($schema->hasTable('permissions')) {
                    $ids = DB::table('permissions')
                        ->where('name', 'like', 'appraisal.%')
                        ->pluck('id');

                    if ($schema->hasTable('permission_role')) {
                        DB::table('permission_role')
                            ->whereIn('permission_id', $ids)
                            ->delete();
                    }

                    DB::table('permissions')
                        ->whereIn('id', $ids)
                        ->delete();
                }

                $history = (string) config(
                    'database.migrations.table',
                    'migrations'
                );

                if ($schema->hasTable($history)) {
                    DB::table($history)
                        ->whereIn(
                            'migration',
                            $this->migrationNames()
                        )
                        ->delete();
                }
            });

            app(SettingsStore::class)->flush();
        }

        // Keep the published config until data cleanup succeeds so a failed
        // attempt can be repeated with its original settings.
        foreach ($this->publishedPaths() as [$base, $relative]) {
            $this->removePath($base, $relative);
        }
    }

    private function assertOwnedDisk(string $disk): void
    {
        $definition = config('filesystems.disks.'.$disk);

        $expected = $this->normalize(
            storage_path('app/appraisal-private')
        );

        if (
            ! is_array($definition)
            || ($definition['driver'] ?? null) !== 'local'
            || $this->normalize(
                (string) ($definition['root'] ?? '')
            ) !== $expected
        ) {
            throw new RuntimeException(
                'Purge only supports a local disk rooted at '
                .$expected
                .'. Disk '
                .$disk
                .' has a shared, custom or unsupported root; no resources were deleted.'
            );
        }
    }

    private function normalize(string $path): string
    {
        return rtrim(
            str_replace('\\', '/', $path),
            '/'
        );
    }

    private function assertNoExternalDependencies(): void
    {
        $db = DB::connection();
        $schema = $db->getSchemaBuilder();
        $prefix = $db->getTablePrefix();

        $owned = array_map(
            fn (string $table): string => $prefix.$table,
            self::TABLES
        );

        $seen = [];
        $currentSchema = $schema->getCurrentSchemaName();

        foreach ($schema->getTables() as $table) {
            $name = $table['name'];

            if (
                str_starts_with($name, $prefix.'appraisal_')
                && ! in_array($name, $owned, true)
            ) {
                throw new RuntimeException(
                    'Unknown appraisal table '
                    .$name
                    .'. Add its ownership and drop order before purging.'
                );
            }

            if (in_array($name, $owned, true)) {
                if (
                    isset($seen[$name])
                    || (
                        $currentSchema !== null
                        && $table['schema'] !== $currentSchema
                    )
                ) {
                    throw new RuntimeException(
                        'Ambiguous appraisal table ownership across schemas: '
                        .$name
                    );
                }

                $seen[$name] = true;

                continue;
            }

            // Use physical names from introspection without adding the host's
            // table prefix again. This also inspects non-prefixed host tables.
            $keys = $db->getPostProcessor()->processForeignKeys(
                $db->selectFromWriteConnection(
                    $db->getSchemaGrammar()->compileForeignKeys(
                        $table['schema'],
                        $name
                    ),
                ),
            );

            foreach ($keys as $key) {
                if (in_array($key['foreign_table'], $owned, true)) {
                    throw new RuntimeException(
                        'External table '
                        .$table['schema_qualified_name']
                        .' references '
                        .$key['foreign_table']
                        .'. Resolve this dependency before purging.'
                    );
                }
            }
        }

        // Database views are outside this module's manifest. Conservatively
        // refuse a view that mentions an owned table; never cascade-drop it.
        foreach ($schema->getViews() as $view) {
            foreach ($owned as $table) {
                if (preg_match(
                    '/\b'.preg_quote($table, '/').'\b/i',
                    $view['definition'] ?? ''
                )) {
                    throw new RuntimeException(
                        'View '
                        .$view['schema_qualified_name']
                        .' references '
                        .$table
                        .'. Resolve it before purging.'
                    );
                }
            }
        }
    }

    private function assertNoLinks(
        string $base,
        string $relative
    ): void {
        $path = rtrim($base, '/\\');
        $baseReal = realpath($base);

        foreach (explode('/', $relative) as $part) {
            $path .= DIRECTORY_SEPARATOR.$part;

            if (
                $baseReal !== false
                && ($real = realpath($path)) !== false
                && ! $this->inside($real, $baseReal)
            ) {
                throw new RuntimeException(
                    'Refusing a path outside its owned base: '.$path
                );
            }

            if (is_link($path)) {
                throw new RuntimeException(
                    'Refusing to remove a symbolic link: '.$path
                );
            }
        }

        if (is_dir($path)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $path,
                    FilesystemIterator::SKIP_DOTS
                ),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $entry) {
                if (
                    $baseReal !== false
                    && ($real = $entry->getRealPath()) !== false
                    && ! $this->inside($real, $baseReal)
                ) {
                    throw new RuntimeException(
                        'Refusing a directory pointing outside its owned base: '
                        .$entry->getPathname()
                    );
                }

                if ($entry->isLink()) {
                    throw new RuntimeException(
                        'Refusing to remove a directory containing a symbolic link: '
                        .$entry->getPathname()
                    );
                }
            }
        }
    }

    private function inside(
        string $path,
        string $base
    ): bool {
        $path = $this->normalize($path);
        $base = $this->normalize($base);

        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $base = strtolower($base);
        }

        return $path === $base
            || str_starts_with($path, $base.'/');
    }

    private function removePath(
        string $base,
        string $relative
    ): void {
        $this->assertNoLinks($base, $relative);

        $path = $base.'/'.$relative;

        if (! file_exists($path)) {
            return;
        }

        $removed = is_dir($path)
            ? $this->files->deleteDirectory($path)
            : $this->files->delete($path);

        if (! $removed || file_exists($path)) {
            throw new RuntimeException(
                'Could not remove '
                .$path
                .'. Fix filesystem permissions and run uninstall again.'
            );
        }

        Storage::forgetDisk(
            (string) config('appraisal.disk', 'appraisal')
        );
    }
}