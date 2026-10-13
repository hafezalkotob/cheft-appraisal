<?php

namespace Tests\Feature;

use App\Support\SettingsStore;
use Cheft\Appraisal\Services\Uninstaller;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AppraisalUninstallTest extends TestCase
{
    use RefreshDatabase;

    private string $temporary;

    private array $originalPaths;

    private int $userId;

    private int $roleId;

    private int $corePermissionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalPaths = [
            base_path(),
            storage_path(),
            public_path(),
            lang_path(),
        ];

        $this->temporary = sys_get_temp_dir().'/cheft-appraisal-uninstall-'.Str::uuid();

        $this->app->setBasePath($this->temporary);
        $this->app->useStoragePath($this->temporary.'/storage');
        $this->app->usePublicPath($this->temporary.'/public');
        $this->app->useLangPath($this->temporary.'/lang');

        config([
            'filesystems.disks.appraisal' => [
                'driver' => 'local',
                'root' => storage_path('app/appraisal-private'),
                'throw' => true,
            ],
            'appraisal.disk' => 'appraisal',
            'cache.default' => 'array',
            'view.compiled' => storage_path('framework/views'),
        ]);

        Storage::forgetDisk('appraisal');

        app(Filesystem::class)->ensureDirectoryExists(
            storage_path('framework')
        );

        $this->seedResources();
    }

    protected function tearDown(): void
    {
        if (isset($this->temporary)) {
            app(Filesystem::class)->deleteDirectory($this->temporary);

            [$base, $storage, $public, $lang] = $this->originalPaths;

            $this->app->setBasePath($base);
            $this->app->useStoragePath($storage);
            $this->app->usePublicPath($public);
            $this->app->useLangPath($lang);

            Storage::forgetDisk('appraisal');
        }

        parent::tearDown();
    }

    private function writeFixtureFile(string $path, string $contents = 'fixture'): void
    {
        $files = app(Filesystem::class);

        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $contents);
    }

    private function seedResources(): void
    {
        $this->writeFixtureFile(
            public_path('vendor/cheft-appraisal/appraisal.css')
        );
        $this->writeFixtureFile(
            public_path('vendor/cheft-rsvp/rsvp.css')
        );
        $this->writeFixtureFile(
            config_path('appraisal.php'),
            '<?php return [];'
        );
        $this->writeFixtureFile(
            resource_path('views/vendor/appraisal/case.blade.php')
        );
        $this->writeFixtureFile(
            lang_path('vendor/appraisal/fa_IR/ui.php')
        );
        $this->writeFixtureFile(
            storage_path('app/appraisal-private/cases/1/photo.jpg')
        );
        $this->writeFixtureFile(
            storage_path('app/appraisal-private/correspondences/1/file.pdf')
        );
        $this->writeFixtureFile(
            storage_path('app/appraisal-private/orphan.jpg')
        );
        $this->writeFixtureFile(
            storage_path('app/unrelated/file.txt')
        );

        $this->roleId = DB::table('roles')->insertGetId([
            'name' => 'uninstall_fixture',
            'title' => 'Fixture',
            'is_system' => false,
        ]);

        $this->userId = DB::table('users')->insertGetId([
            'name' => 'Keep this account',
            'mobile' => '+989121234567',
            'role_id' => $this->roleId,
        ]);

        $applicant = DB::table('appraisal_applicants')->insertGetId([
            'mobile' => '+989121234567',
            'user_id' => $this->userId,
        ]);

        $case = DB::table('appraisal_cases')->insertGetId([
            'applicant_id' => $applicant,
            'tracking' => 'UNINSTALL1',
            'declared' => '{}',
        ]);

        DB::table('appraisal_media')->insert([
            'case_id' => $case,
            'path' => 'cases/1/photo.jpg',
            'mime' => 'image/jpeg',
            'name' => 'photo.jpg',
            'bytes' => 7,
        ]);

        $report = DB::table('appraisal_reports')->insertGetId([
            'case_id' => $case,
            'expert_id' => $this->userId,
            'revision' => 0,
            'fields' => '{}',
            'decision' => 'approved',
            'public_note' => 'Signed',
            'digest' => str_repeat('a', 64),
            'signed_at' => now(),
        ]);

        DB::table('appraisal_assets')->insert([
            'number' => 'ASSET1',
            'case_id' => $case,
            'report_id' => $report,
            'created_by' => $this->userId,
            'snapshot' => '{}',
            'media_snapshot' => '[]',
            'entered_at' => now(),
        ]);

        DB::table('settings')->insert([
            [
                'group' => 'appraisal',
                'key' => 'max_images',
                'value' => '12',
            ],
            [
                'group' => 'general',
                'key' => 'site_name',
                'value' => 'Keep site',
            ],
        ]);

        $ownPermission = DB::table('permissions')->insertGetId([
            'name' => 'appraisal.view',
            'group' => 'appraisal',
        ]);

        $this->corePermissionId = DB::table('permissions')->insertGetId([
            'name' => 'users.view',
            'group' => 'users',
        ]);

        DB::table('permission_role')->insert([
            [
                'permission_id' => $ownPermission,
                'role_id' => $this->roleId,
            ],
            [
                'permission_id' => $this->corePermissionId,
                'role_id' => $this->roleId,
            ],
        ]);

        app(SettingsStore::class)->flush();
    }

    public function test_normal_uninstall_preserves_data_and_removes_only_published_resources(): void
    {
        app(Uninstaller::class)->execute(false);

        $this->assertFileDoesNotExist(
            public_path('vendor/cheft-appraisal/appraisal.css')
        );
        $this->assertFileDoesNotExist(config_path('appraisal.php'));
        $this->assertFileDoesNotExist(
            resource_path('views/vendor/appraisal/case.blade.php')
        );
        $this->assertFileDoesNotExist(
            lang_path('vendor/appraisal/fa_IR/ui.php')
        );

        $this->assertDatabaseHas('appraisal_assets', [
            'number' => 'ASSET1',
        ]);
        $this->assertDatabaseHas('permissions', [
            'name' => 'appraisal.view',
        ]);
        $this->assertSame(
            '12',
            app(SettingsStore::class)->value('appraisal', 'max_images')
        );
        $this->assertFileExists(
            storage_path('app/appraisal-private/cases/1/photo.jpg')
        );
        $this->assertFileExists(
            public_path('vendor/cheft-rsvp/rsvp.css')
        );

        app(Uninstaller::class)->execute(false);
    }

    public function test_purge_removes_owned_data_history_and_orphans_but_preserves_core_and_can_be_repeated(): void
    {
        $service = app(Uninstaller::class);

        $this->assertSame(
            '12',
            app(SettingsStore::class)->value('appraisal', 'max_images')
        );

        $service->execute(true);
        $service->execute(true);

        foreach (Uninstaller::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertDirectoryDoesNotExist(
            storage_path('app/appraisal-private')
        );
        $this->assertFileExists(
            storage_path('app/unrelated/file.txt')
        );
        $this->assertFileExists(
            public_path('vendor/cheft-rsvp/rsvp.css')
        );
        $this->assertDatabaseHas('users', ['id' => $this->userId]);
        $this->assertDatabaseHas('roles', ['id' => $this->roleId]);
        $this->assertDatabaseHas('permission_role', [
            'permission_id' => $this->corePermissionId,
            'role_id' => $this->roleId,
        ]);
        $this->assertDatabaseMissing('permissions', [
            'name' => 'appraisal.view',
        ]);
        $this->assertNull(
            app(SettingsStore::class)->value('appraisal', 'max_images')
        );
        $this->assertSame(
            'Keep site',
            app(SettingsStore::class)->value('general', 'site_name')
        );
        $this->assertSame(
            0,
            DB::table('migrations')
                ->whereIn('migration', $service->migrationNames())
                ->count()
        );
        $this->assertGreaterThan(0, DB::table('migrations')->count());

        $this->artisan('migrate', [
            '--path' => realpath(__DIR__.'/../database/migrations'),
            '--realpath' => true,
            '--force' => true,
        ])->assertSuccessful();

        foreach (Uninstaller::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_dry_run_never_changes_resources(): void
    {
        $this->artisan('appraisal:uninstall', [
            '--purge' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('appraisal_assets', [
            'number' => 'ASSET1',
        ]);
        $this->assertFileExists(
            public_path('vendor/cheft-appraisal/appraisal.css')
        );
        $this->assertFileExists(
            storage_path('app/appraisal-private/orphan.jpg')
        );
    }

    public function test_force_cannot_bypass_maintenance_mode(): void
    {
        $this->artisan('appraisal:uninstall', [
            '--purge' => true,
            '--force' => true,
        ])->assertFailed();

        $this->assertFileExists(
            storage_path('app/appraisal-private/orphan.jpg')
        );
        $this->assertTrue(Schema::hasTable('appraisal_cases'));
    }

    public function test_normal_command_succeeds_in_maintenance_without_purging_data(): void
    {
        $this->artisan('down')->assertSuccessful();

        $this->artisan('appraisal:uninstall', [
            '--force' => true,
        ])->assertSuccessful();

        $this->assertFileDoesNotExist(
            public_path('vendor/cheft-appraisal/appraisal.css')
        );
        $this->assertDatabaseHas('appraisal_assets', [
            'number' => 'ASSET1',
        ]);
    }

    public function test_purge_command_succeeds_in_maintenance(): void
    {
        $this->artisan('down')->assertSuccessful();

        $this->artisan('appraisal:uninstall', [
            '--purge' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('appraisal_cases'));
        $this->assertDirectoryDoesNotExist(
            storage_path('app/appraisal-private')
        );
        $this->assertDatabaseHas('users', ['id' => $this->userId]);
    }

    public function test_incorrect_confirmation_cancels_purge(): void
    {
        $this->artisan('down')->assertSuccessful();

        $this->artisan('appraisal:uninstall', ['--purge' => true])
            ->expectsQuestion(
                'Type cheft-appraisal to confirm permanent deletion',
                'no'
            )
            ->assertFailed();

        $this->assertDatabaseHas('appraisal_assets', [
            'number' => 'ASSET1',
        ]);
        $this->assertFileExists(
            storage_path('app/appraisal-private/orphan.jpg')
        );
    }

    private function assertBlockedBeforeDeletion(): void
    {
        try {
            app(Uninstaller::class)->execute(true);
            $this->fail('Unsafe purge was not blocked.');
        } catch (RuntimeException) {
            $this->assertTrue(Schema::hasTable('appraisal_cases'));
            $this->assertFileExists(
                storage_path('app/appraisal-private/orphan.jpg')
            );
            $this->assertFileExists(
                public_path('vendor/cheft-appraisal/appraisal.css')
            );
        }
    }

    public function test_external_foreign_key_blocks_purge_before_files_are_removed(): void
    {
        Schema::create('another_module_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('case_id')
                ->constrained('appraisal_cases')
                ->cascadeOnDelete();
        });

        try {
            $this->assertBlockedBeforeDeletion();
        } finally {
            Schema::dropIfExists('another_module_cases');
        }
    }

    public function test_view_dependency_blocks_purge(): void
    {
        DB::statement(
            'CREATE VIEW external_appraisal_view AS SELECT id FROM appraisal_cases'
        );

        try {
            $this->assertBlockedBeforeDeletion();
        } finally {
            DB::statement('DROP VIEW external_appraisal_view');
        }
    }

    public function test_shared_disk_blocks_purge(): void
    {
        config([
            'filesystems.disks.appraisal.root' => storage_path('app'),
        ]);

        $this->assertBlockedBeforeDeletion();
    }

    public function test_pending_cleanup_on_another_disk_blocks_purge(): void
    {
        config([
            'filesystems.disks.shared' => [
                'driver' => 'local',
                'root' => storage_path('app'),
            ],
        ]);

        DB::table('appraisal_file_cleanup')->insert([
            'disk' => 'shared',
            'path' => 'some/file',
            'path_hash' => str_repeat('b', 64),
        ]);

        $this->assertBlockedBeforeDeletion();
    }

    public function test_scheduler_and_active_delivery_block_cleanup(): void
    {
        app(Schedule::class)
            ->command('appraisal:maintain')
            ->everyMinute();

        $this->assertBlockedBeforeDeletion();
    }

    public function test_sending_message_blocks_cleanup(): void
    {
        DB::table('appraisal_messages')->insert([
            'event' => 'submitted',
            'mobile' => '+989121234567',
            'payload' => '{}',
            'status' => 'sending',
            'available_at' => now(),
        ]);

        $this->assertBlockedBeforeDeletion();
    }

    public function test_file_deletion_failure_keeps_tables_and_history_for_retry(): void
    {
        $privatePath = storage_path('app/appraisal-private');

        $this->assertDirectoryExists($privatePath);
        $this->assertDatabaseHas('appraisal_assets', [
            'number' => 'ASSET1',
        ]);

        $filesystem = new class extends Filesystem
        {
            public array $attempted = [];

            public function deleteDirectory($directory, $preserve = false)
            {
                $this->attempted[] = $directory;

                return false;
            }
        };

        $normalizePath = static fn (string $path): string => str_replace(
            '\\',
            '/',
            $path
        );

        try {
            (new Uninstaller($filesystem))->execute(true);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'Could not remove '.$normalizePath($privatePath),
                $normalizePath($exception->getMessage())
            );
            $this->assertSame(
                [$normalizePath($privatePath)],
                array_map($normalizePath, $filesystem->attempted)
            );
            $this->assertDatabaseHas('appraisal_assets', [
                'number' => 'ASSET1',
            ]);
            $this->assertGreaterThan(
                0,
                DB::table('migrations')
                    ->whereIn(
                        'migration',
                        app(Uninstaller::class)->migrationNames()
                    )
                    ->count()
            );

            return;
        }

        $this->fail('Filesystem failure was ignored.');
    }

    public function test_symlink_inside_private_storage_blocks_purge(): void
    {
        $target = $this->temporary.'/external';
        $this->writeFixtureFile($target.'/keep.txt');

        $link = storage_path('app/appraisal-private/redirect');

        if (! function_exists('symlink') || ! @symlink($target, $link)) {
            $this->markTestSkipped(
                'Creating symlinks is not supported in this test environment.'
            );
        }

        try {
            $this->assertBlockedBeforeDeletion();
            $this->assertFileExists($target.'/keep.txt');
        } finally {
            unlink($link);
        }
    }

    public function test_unknown_appraisal_table_blocks_purge(): void
    {
        Schema::create('appraisal_unknown', fn (Blueprint $table) => $table->id());

        try {
            $this->assertBlockedBeforeDeletion();
        } finally {
            Schema::dropIfExists('appraisal_unknown');
        }
    }
}