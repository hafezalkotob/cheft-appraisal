<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Operations\ChargeService;
use Illuminate\Console\Command;

final class ReconcileCharges extends Command
{
    protected $signature = 'appraisal:charges-reconcile';

    protected $description = 'Reconcile committed core payment facts with appraisal services; no gateway requests.';

    public function handle(ChargeService $charges): int
    {
        $this->info('Unresolved confirmations: '.$charges->reconcile());

        return self::SUCCESS;
    }
}
