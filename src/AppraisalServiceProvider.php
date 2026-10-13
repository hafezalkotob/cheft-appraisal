<?php

namespace Cheft\Appraisal;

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
            __DIR__.'/../resources/assets'
                => public_path('vendor/cheft-appraisal'),
        ], 'appraisal-assets');

        $this->publishes([
            __DIR__.'/../config/appraisal.php'
                => config_path('appraisal.php'),
        ], 'appraisal-config');

        foreach (config('appraisal.permissions', []) as $permission) {
            Gate::define(
                $permission,
                fn ($user): bool => ! $user->trashed()
                    && ! $user->isRestricted()
                    && $user->hasPermission($permission)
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

            'private_routes' => [
                'appraisal.*',
                'panel.appraisal.*',
            ],

            'navigation' => [
                [
                    'area' => 'panel',
                    'label' => 'appraisal::ui.title',
                    'permission' => 'panel.access',
                    'active' => 'panel.appraisal.*',

                    'children' => [
                        [
                            'label' => 'appraisal::ui.cases',
                            'route' => 'panel.appraisal.index',
                            'active' => [
                                'panel.appraisal.index',
                                'panel.appraisal.show',
                                'panel.appraisal.confirm',
                            ],
                            'permission' => 'appraisal.view',
                        ],
                        [
                            'label' => 'appraisal::ui.assets',
                            'route' => 'panel.appraisal.assets',
                            'active' => [
                                'panel.appraisal.assets',
                                'panel.appraisal.asset',
                            ],
                            'permission' => 'appraisal.assets',
                        ],
                        [
                            'label' => 'appraisal::ui.messages',
                            'route' => 'panel.appraisal.messages',
                            'active' => 'panel.appraisal.messages*',
                            'permission' => 'appraisal.settings',
                        ],
                    ],
                ],
                [
                    'area' => 'account',
                    'label' => 'appraisal::ui.portal',
                    'route' => 'appraisal.index',
                    'active' => 'appraisal.*',
                    'permission' => null,
                ],
            ],
        ]);

        $permissionLabels = [
            'appraisal.view' => 'permission_view',
            'appraisal.manage' => 'permission_manage',
            'appraisal.review' => 'permission_review',
            'appraisal.assets' => 'permission_assets',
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