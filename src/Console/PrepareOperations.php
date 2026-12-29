<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Console\Command;

final class PrepareOperations extends Command
{
    protected $signature = 'appraisal:operations-prepare {--actor=} {--supervisor=} {--coordinator=} {--financial=} {--appeal-hours=} {--appraisal-rial=} {--visit-base-rial=} {--tariff-version=} {--publish} {--activate}';

    protected $description = 'Prepare an explicit versioned appraisal operations definition without granting permissions.';

    public function handle(OperationsDefinitionFactory $factory, DefinitionPublisher $publisher): int
    {
        if ($this->option('activate') && ! $this->option('publish')) {
            $this->error('--activate requires --publish.');

            return self::FAILURE;
        }
        $version = $factory->draft((int) $this->option('actor'), (int) $this->option('supervisor'), (int) $this->option('appeal-hours'),
            (int) $this->option('coordinator'), (int) $this->option('financial'),
            ['amount_rial' => (int) $this->option('appraisal-rial'), 'currency' => 'IRR', 'label' => 'Artwork appraisal', 'version' => (string) $this->option('tariff-version')],
            ['base_rial' => (int) $this->option('visit-base-rial'), 'currency' => 'IRR', 'label' => 'On-site visit', 'version' => (string) $this->option('tariff-version')]);
        if ($this->option('publish')) {
            $publisher->publishWorkflow((int) $version->id, (int) $this->option('actor'), (bool) $this->option('activate'));
        }
        $this->info('Prepared operations workflow '.$version->id.' ('.$version->fresh()->state.').');

        return self::SUCCESS;
    }
}
