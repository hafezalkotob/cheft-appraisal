<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Services\Uninstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class Uninstall extends Command
{
    protected $signature = 'appraisal:uninstall
        {--purge : Permanently delete appraisal data, private files and migration history}
        {--dry-run : Inspect the scope and blockers without changing anything}
        {--force : Skip confirmation; maintenance mode and ownership checks still apply}';

    protected $description = 'Prepare Appraisal package removal, optionally purging all module-owned data';

    public function handle(Uninstaller $uninstaller): int
    {
        $purge = (bool) $this->option('purge');
        $lock = null;
        try {
            $this->table(['Resource', $purge ? 'Permanent removal scope' : 'Removal scope'], $uninstaller->preview($purge));
            if (! $purge) {
                $this->info('Database records, private files, settings, permissions and migration history will be preserved.');
            }
            $uninstaller->preflight($purge);
            if ($this->option('dry-run')) {
                $this->info('Dry run complete. No files or data were changed.');
                return self::SUCCESS;
            }
            if (! $this->laravel->isDownForMaintenance()) {
                $this->error('Put Cheft in maintenance mode with php artisan down and stop schedulers/senders before uninstalling.');
                return self::FAILURE;
            }
            if (! $this->option('force')) {
                if (! $this->input->isInteractive()) {
                    $this->error('Non-interactive uninstall requires --force.');
                    return self::FAILURE;
                }
                if ($purge) {
                    $this->warn('Appraisal cases, signed reports, assets, pictures and attachments will be permanently deleted. Take a backup first.');
                    if ($this->ask('Type cheft-appraisal to confirm permanent deletion') !== 'cheft-appraisal') {
                        $this->info('Cancelled. Nothing was deleted.');
                        return self::FAILURE;
                    }
                } elseif (! $this->confirm('Remove published Appraisal resources while preserving data?', false)) {
                    $this->info('Cancelled. Nothing was deleted.');
                    return self::FAILURE;
                }
            }
            $lock = Cache::lock('cheft-appraisal:uninstall', 3600);
            if (! $lock->get()) {
                throw new \RuntimeException('Another Appraisal uninstall is running.');
            }
            $uninstaller->execute($purge);
            foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
                if ($this->call($command) !== self::SUCCESS) {
                    $this->error('Cleanup finished, but '.$command.' failed. Fix it before taking the application out of maintenance.');
                    return self::FAILURE;
                }
            }
            $this->info($purge ? 'Appraisal-owned files and data were purged.' : 'Published Appraisal resources were removed; data were preserved.');
            $this->line('The Composer package is still installed. While Cheft stays down, run: composer remove hafezalkotob/cheft-appraisal');
            $this->line('Remove its Composer repository definition only if no other package uses it. Then run php artisan up.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->warn('Do not remove the Composer package or leave maintenance mode after a failed cleanup. Resolve the problem and retry.');
            return self::FAILURE;
        } finally {
            $lock?->release();
        }
    }
}
