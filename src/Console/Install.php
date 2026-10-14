<?php

namespace Cheft\Appraisal\Console;

use App\Models\Permission;
use App\Support\ModuleRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Install extends Command
{
    protected $signature = 'appraisal:install';

    protected $description =
        'Validate Cheft compatibility, register permissions and publish appraisal assets';

    public function handle(): int
    {
        if (
            ! class_exists(ModuleRegistry::class)
            || ! defined(ModuleRegistry::class.'::API_VERSION')
            || ModuleRegistry::API_VERSION !== 1
        ) {
            $this->error(
                'This package requires Cheft module API v1.'
            );

            return self::FAILURE;
        }

        if (! Schema::hasTable('permissions')) {
            $this->error(
                'Cheft permissions table is missing. Run php artisan migrate first.'
            );

            return self::FAILURE;
        }

        $result = $this->call('vendor:publish', [
            '--tag' => 'appraisal-assets',
            '--force' => true,
        ]);

        if ($result !== self::SUCCESS) {
            return self::FAILURE;
        }

        DB::transaction(function (): void {
            foreach (config('appraisal.permissions', []) as $name) {
                Permission::firstOrCreate(
                    ['name' => $name],
                    ['group' => 'appraisal']
                );
            }

            $obsoletePermissionIds = DB::table('permissions')
                ->where('name', 'appraisal.assets')
                ->pluck('id');

            if (
                $obsoletePermissionIds->isNotEmpty()
                && Schema::hasTable('permission_role')
            ) {
                DB::table('permission_role')
                    ->whereIn('permission_id', $obsoletePermissionIds)
                    ->delete();
            }

            DB::table('permissions')
                ->whereIn('id', $obsoletePermissionIds)
                ->delete();
        });

        $this->info(
            'Appraisal permissions and assets installed successfully.'
        );

        $this->line(
            'Run php artisan migrate before using the module.'
        );

        $this->line(
            'Configure SMS patterns and assign role permissions in Cheft.'
        );

        return self::SUCCESS;
    }
}