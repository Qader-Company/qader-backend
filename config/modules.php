<?php

use App\Modules\V1\AccessControl\Infrastructure\Providers\AccessControlModuleServiceProvider;
use App\Modules\V1\Admins\Infrastructure\Providers\AdminModuleServiceProvider;
use App\Modules\V1\Authentication\Infrastructure\Providers\AuthenticationModuleServiceProvider;
use App\Modules\V1\Cities\Infrastructure\Providers\CityModuleServiceProvider;
use App\Modules\V1\Countries\Infrastructure\Providers\CountryModuleServiceProvider;
use App\Modules\V1\Currencies\Infrastructure\Providers\CurrencyModuleServiceProvider;
use App\Modules\V1\HiringRequests\Infrastructure\Providers\HiringRequestModuleServiceProvider;
use App\Modules\V1\Industries\Infrastructure\Providers\IndustryModuleServiceProvider;
use App\Modules\V1\JobTitles\Infrastructure\Providers\JobTitleModuleServiceProvider;
use App\Modules\V1\Languages\Infrastructure\Providers\LanguageModuleServiceProvider;
use App\Modules\V1\Notifications\Infrastructure\Providers\NotificationModuleServiceProvider;
use App\Modules\V1\Payments\Infrastructure\Providers\PaymentModuleServiceProvider;
use App\Modules\V1\ProfessionalFields\Infrastructure\Providers\ProfessionalFieldModuleServiceProvider;
use App\Modules\V1\Skills\Infrastructure\Providers\SkillModuleServiceProvider;
use App\Modules\V1\TalentApplications\Infrastructure\Providers\TalentApplicationModuleServiceProvider;
use App\Modules\V1\Talents\Infrastructure\Providers\TalentModuleServiceProvider;
use App\Modules\V1\Tools\Infrastructure\Providers\ToolModuleServiceProvider;
use App\Modules\V1\Users\Infrastructure\Providers\UserModuleServiceProvider;

return [
    'routes' => [
        'public' => [
            ['prefix' => 'auth', 'file' => 'auth.php', 'api_key' => true],
            ['prefix' => 'public/jobs', 'file' => 'jobs.php', 'api_key' => true],
            ['prefix' => 'public/website', 'file' => 'website.php', 'api_key' => true],
            ['prefix' => 'public/hiring-support-requests', 'file' => 'hiring-support-requests.php', 'api_key' => true],
        ],

        'admin' => [
            ['prefix' => 'admin/dashboard', 'file' => 'dashboard.php', 'api_key' => true],
            ['prefix' => 'admin/search', 'file' => 'search.php', 'api_key' => true],
            ['prefix' => 'admin/access-control', 'file' => 'access-control.php', 'api_key' => true],
            ['prefix' => 'admin/admins', 'file' => 'admins.php', 'api_key' => true],
            ['prefix' => 'admin/countries', 'file' => 'countries.php', 'api_key' => true],
            ['prefix' => 'admin/cities', 'file' => 'cities.php', 'api_key' => true],
            ['prefix' => 'admin/languages', 'file' => 'languages.php', 'api_key' => true],
            ['prefix' => 'admin/fields', 'file' => 'fields.php', 'api_key' => true],
            ['prefix' => 'admin/job-titles', 'file' => 'job-titles.php', 'api_key' => true],
            ['prefix' => 'admin/skills', 'file' => 'skills.php', 'api_key' => true],
            ['prefix' => 'admin/tools', 'file' => 'tools.php', 'api_key' => true],
            ['prefix' => 'admin/currencies', 'file' => 'currencies.php', 'api_key' => true],
            ['prefix' => 'admin/industries', 'file' => 'industries.php', 'api_key' => true],
            ['prefix' => 'admin/talent-applications', 'file' => 'talent-applications.php', 'api_key' => true],
            ['prefix' => 'admin/interviews', 'file' => 'interviews.php', 'api_key' => true],
            ['prefix' => 'admin/talents', 'file' => 'talents.php', 'api_key' => true],
            ['prefix' => 'admin/talent-review-faqs', 'file' => 'talent-review-faqs.php', 'api_key' => true],
            ['prefix' => 'admin/job-forms', 'file' => 'job-forms.php', 'api_key' => true],
            ['prefix' => 'admin/hiring-requests', 'file' => 'hiring-requests.php', 'api_key' => true],
            ['prefix' => 'admin/contract-types', 'file' => 'contract-types.php', 'api_key' => true],
            ['prefix' => 'admin/help-requests', 'file' => 'help-requests.php', 'api_key' => true],
            ['prefix' => 'admin/clients', 'file' => 'clients.php', 'api_key' => true],
            ['prefix' => 'admin/platform-settings', 'file' => 'platform-settings.php', 'api_key' => true],
            ['prefix' => 'admin/website', 'file' => 'website.php', 'api_key' => true],
            ['prefix' => 'admin/trash', 'file' => 'trash.php', 'api_key' => true],
        ],

        'client' => [
            ['prefix' => 'client/account', 'file' => 'account.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/master-data', 'file' => 'master-data.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'search.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/access-control', 'file' => 'access-control.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'workspaces.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'hiring-requests.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'help-requests.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/trash', 'file' => 'trash.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'workspace-trash.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            ['prefix' => 'client/workspaces', 'file' => 'payments.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
            // Client notifications are per workspace: /client/{workspace}/notifications.
            ['prefix' => 'client', 'file' => 'notifications.php', 'api_key' => true, 'middlewares' => ['auth:sanctum', 'abilities:access,client']],
        ],

        'talent' => [
            [
                'prefix' => 'talent/account',
                'file' => 'account.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent/search',
                'file' => 'search.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent',
                'file' => 'hiring.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent/master-data',
                'file' => 'master-data.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent/profile',
                'file' => 'profile.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent/onboarding',
                'file' => 'onboarding.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent/application',
                'file' => 'application.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'talent',
                'file' => 'payments.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
        ],

        'webhooks' => [
            ['prefix' => 'webhooks/payments', 'file' => 'payments.php', 'api_key' => false],
        ],

        'shared' => [
            [
                'prefix' => 'talent/notifications',
                'file' => 'notifications.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,talent'],
            ],
            [
                'prefix' => 'admin/notifications',
                'file' => 'notifications.php',
                'api_key' => true,
                'middlewares' => ['auth:sanctum', 'abilities:access,admin'],
            ],
        ],
    ],

    'providers' => [
        AccessControlModuleServiceProvider::class,
        AdminModuleServiceProvider::class,
        AuthenticationModuleServiceProvider::class,
        CityModuleServiceProvider::class,
        CountryModuleServiceProvider::class,
        CurrencyModuleServiceProvider::class,
        JobTitleModuleServiceProvider::class,
        IndustryModuleServiceProvider::class,
        HiringRequestModuleServiceProvider::class,
        LanguageModuleServiceProvider::class,
        NotificationModuleServiceProvider::class,
        PaymentModuleServiceProvider::class,
        ProfessionalFieldModuleServiceProvider::class,
        SkillModuleServiceProvider::class,
        TalentApplicationModuleServiceProvider::class,
        TalentModuleServiceProvider::class,
        ToolModuleServiceProvider::class,
        UserModuleServiceProvider::class,
    ],
];
