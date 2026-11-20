<?php

namespace Cheft\Appraisal;

use App\Sms\SmsRegistry;
use App\Support\ModuleRegistry;
use App\Support\SettingsTabRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppraisalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/appraisal.php',
            'appraisal'
        );

        $groups = config('access.permissions', []);

        $groups['appraisal'] = array_values(array_unique(
            array_merge(
                $groups['appraisal'] ?? [],
                config('appraisal.permissions', [])
            )
        ));

        config(['access.permissions' => $groups]);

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
            ]);
        }
    }

    public function boot(): void
    {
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
                'appraisal::ui.settings_event_'.$event,
                $variables,
                $event === 'signature',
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
            'version' => '1.0.1',
            'profile_requirements' => ['appraisal.create' => ['identity'], 'appraisal.save' => ['identity']],
            'background_routes' => ['appraisal.media', 'panel.appraisal.media', 'appraisal.correspondence-files.download', 'panel.appraisal.correspondence-files.download'],

            'private_routes' => [
                'appraisal.*',
                'panel.appraisal.*',
            ],

            'navigation' => [
                [
                    'area' => 'panel',
                    'label' => 'appraisal::ui.title',
                    'permission' => null,
                    'active' => [
                        'panel.appraisal.*',
                        'appraisal.*',
                    ],

                    'children' => [
                        [
                            'label' => 'appraisal::ui.manage_cases',
                            'route' => 'panel.appraisal.index',
                            'active' => [
                                'panel.appraisal.index',
                                'panel.appraisal.show',
                                'panel.appraisal.confirm',
                                'panel.appraisal.trash.*',
                            ],
                            'permission' => 'appraisal.manage',
                        ],
                        [
                            'label' => 'appraisal::ui.assigned_cases',
                            'route' => 'panel.appraisal.assigned',
                            'active' => 'panel.appraisal.assigned',
                            'permission' => 'appraisal.review',
                        ],
                        [
                            'label' => 'appraisal::ui.my_requests',
                            'route' => 'appraisal.index',
                            'active' => 'appraisal.*',
                            'permission' => null,
                        ],
                    ],
                ],
            ],
        ]);

        $permissionLabels = [
            'appraisal.view' => 'permission_view',
            'appraisal.manage' => 'permission_manage',
            'appraisal.review' => 'permission_review',
            'appraisal.settings' => 'permission_settings',
            'appraisal.delete' => 'permission_delete',
            'appraisal.restore' => 'permission_restore',
            'appraisal.force-delete' => 'permission_force_delete',
        ];

        foreach (['fa_IR', 'en_US'] as $locale) {
            $translator = $this->app['translator'];

            $translator->get('access.intro', [], $locale);

            $lines = [
                'access.groups.appraisal' => $translator->get(
                    'appraisal::ui.title',
                    [],
                    $locale
                ),
            ];

            foreach ($permissionLabels as $permission => $key) {
                $lines['access.permissions.'.$permission] =
                    $translator->get(
                        'appraisal::ui.'.$key,
                        [],
                        $locale
                    );
            }

            $translator->addLines($lines, $locale);
        }
    }
}
