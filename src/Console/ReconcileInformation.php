<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Intake\InformationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class ReconcileInformation extends Command
{
    protected $signature = 'appraisal:information-reconcile';

    protected $description = 'Reconcile committed ticket replies with versioned information work.';

    public function handle(InformationService $information): int
    {
        if (! Schema::hasTable('appraisal_information_requests')) {
            return self::SUCCESS;
        }
        $this->info('Information replies examined: '.$information->reconcile());

        return self::SUCCESS;
    }
}
