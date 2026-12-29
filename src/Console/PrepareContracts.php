<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Contracts\ContractDefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Console\Command;

final class PrepareContracts extends Command
{
    protected $signature = 'appraisal:contracts-prepare {--actor=} {--supervisor=} {--coordinator=} {--financial=} {--contract-manager=} {--official-followup=} {--appeal-hours=} {--appraisal-rial=} {--visit-base-rial=} {--tariff-version=} {--publish} {--activate}';

    protected $description = 'Prepare a versioned appraisal-to-contract workflow with explicit responsible users and no permission grants.';

    public function handle(ContractDefinitionFactory $factory, DefinitionPublisher $publisher): int
    {
        if ($this->option('activate') && ! $this->option('publish')) {
            $this->error('--activate requires --publish.');

            return self::FAILURE;
        }
        $version = $factory->draft((int) $this->option('actor'), (int) $this->option('supervisor'), (int) $this->option('appeal-hours'),
            (int) $this->option('coordinator'), (int) $this->option('financial'),
            ['amount_rial' => (int) $this->option('appraisal-rial'), 'currency' => 'IRR', 'label' => 'Artwork appraisal', 'version' => (string) $this->option('tariff-version')],
            ['base_rial' => (int) $this->option('visit-base-rial'), 'currency' => 'IRR', 'label' => 'Onsite appraisal visit', 'version' => (string) $this->option('tariff-version')],
            (int) $this->option('contract-manager'), (int) $this->option('official-followup'));
        if ($this->option('publish')) {
            $publisher->publishWorkflow($version->id, (int) $this->option('actor'), (bool) $this->option('activate'));
        }
        $this->info('Contract workflow version: '.$version->id.' ('.$version->fresh()->state.')');

        return self::SUCCESS;
    }
}
