<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Services\FileCleanup;
use Illuminate\Console\Command;

final class Maintain extends Command
{
    protected $signature = 'appraisal:maintain';

    protected $description = 'Clean retired private appraisal files queued for deletion';

    public function handle(FileCleanup $cleanup): int
    {
        $this->info('Removed '.$cleanup->run().' queued files.');

        return self::SUCCESS;
    }
}
