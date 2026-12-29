<?php

namespace Cheft\Appraisal\Console;

use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Console\Command;

final class PrepareIntake extends Command
{
    protected $signature = 'appraisal:intake-prepare {--actor=} {--supervisor=} {--appeal-hours=} {--publish} {--activate} {--category=} {--expert=} {--disable-expert}';

    protected $description = 'Explicitly prepare a versioned intake workflow or a category expert qualification.';

    public function handle(DefinitionFactory $factory, DefinitionPublisher $publisher, CaseService $cases): int
    {
        $actor = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $actor) {
            $this->error('An explicit authorized --actor is required.');

            return self::FAILURE;
        }
        if ($this->option('category') || $this->option('expert')) {
            $cases->qualify((int) $this->option('category'), (int) $this->option('expert'), $actor, ! $this->option('disable-expert'));
            $this->info('Category qualification saved; existing missions were not reassigned.');

            return self::SUCCESS;
        }
        if ($this->option('activate') && ! $this->option('publish')) {
            $this->error('--activate requires --publish.');

            return self::FAILURE;
        }
        $version = $factory->draft($actor, (int) $this->option('supervisor'), (int) $this->option('appeal-hours'));
        if ($this->option('publish')) {
            $publisher->publishWorkflow((int) $version->id, $actor, (bool) $this->option('activate'));
        }
        $this->info('Prepared workflow version '.$version->id.' ('.$version->fresh()->state.').');

        return self::SUCCESS;
    }
}
