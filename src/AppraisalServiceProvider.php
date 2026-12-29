<?php

namespace Cheft\Appraisal;

use App\Contracts\TicketSourcePolicy;
use App\Events\TicketReplied;
use App\Payments\PaymentCheckout;
use App\Payments\PaymentPurposeRegistry;
use App\Sms\SmsRegistry;
use App\Support\ModuleRegistry;
use App\Support\SettingsTabRegistry;
use App\Support\TicketSourceRegistry;
use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Contracts\ContractTickets;
use Cheft\Appraisal\Intake\CaseTickets;
use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Cheft\Appraisal\Review\ReviewRuntime;
use Cheft\Appraisal\Workflow\GateWorkflowAuthorizer;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppraisalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RuntimeRegistry::class);
        $this->app->bind(WorkflowAuthorizer::class, GateWorkflowAuthorizer::class);

        $this->mergeConfigFrom(
            __DIR__.'/../config/appraisal.php',
            'appraisal'
        );
        $defaults = require __DIR__.'/../config/appraisal.php';
        config([
            'appraisal.permissions' => $defaults['permissions'],
            'appraisal.messages' => $defaults['messages'],
        ]);

        $groups = config('access.permissions', []);

        $groups['appraisal'] = array_values(array_unique(
            array_merge(
                $groups['appraisal'] ?? [],
                config('appraisal.permissions', [])
            )
        ));

        config(['access.permissions' => $groups]);
        $definitions = config('access.definitions', []);
        $definitions['appraisal.settings'] = ['label' => 'appraisal::ui.settings_title', 'dependencies' => []];
        foreach (['view', 'edit', 'publish', 'activate'] as $action) {
            $definitions['appraisal.definitions.'.$action] = [
                'label' => 'appraisal::definitions.definitions_'.$action,
                'dependencies' => $action === 'view' ? [] : ['appraisal.definitions.view'],
            ];
        }
        foreach (array_filter(config('appraisal.permissions', []), fn ($permission) => str_starts_with($permission, 'appraisal.cases.') || str_starts_with($permission, 'appraisal.visits.') || str_starts_with($permission, 'appraisal.custody.') || str_starts_with($permission, 'appraisal.financial.') || in_array($permission, ['appraisal.intake.review', 'appraisal.technical.review'], true)) as $permission) {
            $dependencies = $permission === 'appraisal.cases.view' ? [] : ['appraisal.cases.view'];
            if (in_array($permission, ['appraisal.cases.supervise', 'appraisal.cases.assign', 'appraisal.cases.reconsider', 'appraisal.cases.final_reject', 'appraisal.intake.review', 'appraisal.technical.review', 'appraisal.visits.coordinate'], true)) {
                $dependencies[] = 'appraisal.workflow.advance';
            }
            $operations = str_starts_with($permission, 'appraisal.visits.') || str_starts_with($permission, 'appraisal.custody.') || str_starts_with($permission, 'appraisal.financial.') || $permission === 'appraisal.cases.withdrawal.review';
            $definitions[$permission] = array_replace($definitions[$permission] ?? [], ['label' => 'appraisal::'.($operations ? 'operations' : 'intake').'.permissions.'.$permission, 'dependencies' => $dependencies]);
        }
        config(['access.definitions' => $definitions]);
        foreach (['appraisal.commissions.manage', 'appraisal.commissions.sign', 'appraisal.certificates.issue'] as $permission) {
            $definitions[$permission] = ['label' => 'appraisal::review.permissions.'.$permission,
                'dependencies' => ['appraisal.cases.view', 'appraisal.workflow.advance']];
        }
        foreach (['appraisal.contracts.prepare', 'appraisal.contracts.offer', 'appraisal.contracts.capacity.verify', 'appraisal.contracts.sign', 'appraisal.services.official.followup'] as $permission) {
            $dependencies = ['appraisal.cases.view'];
            if ($permission !== 'appraisal.services.official.followup') {
                $dependencies[] = 'appraisal.workflow.advance';
            }
            $definitions[$permission] = ['label' => 'appraisal::contracts.permissions.'.$permission, 'dependencies' => $dependencies];
        }
        config(['access.definitions' => $definitions]);
        config(['access.administrative_permissions' => array_values(array_unique([...config('access.administrative_permissions', []), 'appraisal.*']))]);

        if (! config('filesystems.disks.appraisal')) {
            config([
                'filesystems.disks.appraisal' => [
                    'driver' => 'local',
                    'root' => storage_path('app/appraisal-private'),
                    'throw' => true,
                ],
            ]);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Install::class,
                Console\Maintain::class,
                Console\Uninstall::class,
                Console\PrepareIntake::class,
                Console\ReconcileInformation::class,
                Console\PrepareOperations::class,
                Console\ReconcileCharges::class,
                Console\PrepareReview::class,
                Console\PrepareContracts::class,
            ]);
        }
    }

    public function boot(): void
    {
        if ((new \ReflectionMethod(PaymentCheckout::class, 'startService'))->getNumberOfParameters() < 7) {
            throw new \RuntimeException('Versioned appraisal operations require the atomic service-order preparation hook in Cheft payments.');
        }
        if (! class_exists(TicketSourceRegistry::class)) {
            throw new \RuntimeException('Appraisal 2 requires Cheft ticket support.');
        }

        if (! interface_exists(TicketSourcePolicy::class) || ! class_exists(TicketReplied::class)) {
            throw new \RuntimeException('Versioned appraisal intake requires Cheft source-owned ticket access and reply events.');
        }
        app(CaseTickets::class)->boot();
        app(ContractTickets::class)->boot();
        app(IntakeRuntime::class)->register(app(RuntimeRegistry::class));
        app(OperationsRuntime::class)->register(app(RuntimeRegistry::class));
        app(ReviewRuntime::class)->register(app(RuntimeRegistry::class));
        app(ContractRuntime::class)->register(app(RuntimeRegistry::class));

        app(PaymentPurposeRegistry::class)->register(AppraisalChargePurpose::PURPOSE, AppraisalChargePurpose::class);
        $this->callAfterResolving(Schedule::class, function ($schedule): void {
            $schedule->command('appraisal:charges-reconcile')->name('appraisal-charges-reconcile')->everyMinute()->withoutOverlapping()
                ->when(fn () => Schema::hasTable('appraisal_charges') && Schema::hasColumn('appraisal_cases', 'initial_workflow_version_id'));
            $schedule->command('appraisal:information-reconcile')->name('appraisal-information-reconcile')->everyMinute()->withoutOverlapping()
                ->when(fn () => Schema::hasTable('appraisal_information_requests'));
            $schedule->command('appraisal:maintain')->name('appraisal-maintenance')->everyMinute()->withoutOverlapping()
                ->when(fn () => Schema::hasTable('appraisal_file_cleanup'));
        });
        if (
            ! class_exists(ModuleRegistry::class)
            || ! defined(ModuleRegistry::class.'::API_VERSION')
            || ModuleRegistry::API_VERSION !== 1
        ) {
            throw new \RuntimeException(
                'Cheft Appraisal requires Cheft module API v1.'
            );
        }

        $this->loadViewsFrom(
            __DIR__.'/../resources/views',
            'appraisal'
        );

        $this->loadTranslationsFrom(
            __DIR__.'/../lang',
            'appraisal'
        );

        foreach (['fa_IR', 'en_US'] as $locale) {
            $translator = $this->app['translator'];
            $translator->get('access.intro', [], $locale);
            $translator->addLines(['access.groups.appraisal' => $translator->get('appraisal::ui.title', [], $locale)], $locale);
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->publishes([
            __DIR__.'/../resources/assets' => public_path('vendor/cheft-appraisal'),
        ], 'appraisal-assets');

        $this->publishes([
            __DIR__.'/../config/appraisal.php' => config_path('appraisal.php'),
        ], 'appraisal-config');

        foreach (config('appraisal.permissions', []) as $permission) {
            Gate::define(
                $permission,
                fn ($user): bool => ! $user->trashed()
                    && ! $user->isRestricted()
                    && $user->hasPermission($permission)
            );
        }

        foreach (config('appraisal.messages', []) as $event => $variables) {
            app(SmsRegistry::class)->channel(
                'appraisal_'.$event,
                'appraisal',
                $event === 'signature' ? 'appraisal::ui.settings_event_'.$event : 'appraisal::flow.sms_'.$event,
                $variables,
                in_array($event, ['signature', 'contract_signature'], true),
                ['appraisal', $event],
            );
        }

        app(SettingsTabRegistry::class)->register(
            'appraisal',
            'appraisal::ui.title',
            'appraisal.settings',
            'appraisal.settings',
            'appraisal::settings'
        );

        app(ModuleRegistry::class)->register('appraisal', [
            'name' => 'appraisal::ui.title',
            'version' => '2.0.0',
            'profile_requirements' => ['appraisal.intake.store' => ['identity'], 'appraisal.intake.save' => ['identity'], 'appraisal.intake.submit' => ['identity']],
            'background_routes' => ['appraisal.intake.images.show'],

            'private_routes' => [
                'appraisal.*',
                'panel.appraisal.*',
            ],

            'navigation' => [[
                'area' => 'panel', 'label' => 'appraisal::ui.title', 'permission' => null,
                'active' => ['panel.appraisal.*', 'appraisal.*'],
                'children' => [
                    ['label' => 'appraisal::intake.navigation', 'route' => 'appraisal.intake.index', 'active' => 'appraisal.intake.*', 'permission' => null],
                    ['label' => 'appraisal::definitions.title', 'route' => 'panel.appraisal.definitions.index', 'active' => 'panel.appraisal.definitions.*', 'permission' => 'appraisal.definitions.view'],
                    ['label' => 'appraisal::flow.categories', 'route' => 'panel.appraisal.categories', 'active' => ['panel.appraisal.categories', 'panel.appraisal.categories.*'], 'permission' => 'appraisal.settings'],
                ],
            ]],
        ]);
    }
}
