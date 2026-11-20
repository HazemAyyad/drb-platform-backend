<?php

namespace App\Providers;

// use Illuminate\Support\Facades\Gate;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        \App\Models\Platform\Organization::class => \App\Policies\Platform\PlatformResourcePolicy::class,
        \App\Models\Platform\Store::class => \App\Policies\Platform\PlatformResourcePolicy::class,
        \App\Models\Platform\Plan::class => \App\Policies\Platform\PlatformResourcePolicy::class,
        \App\Models\Platform\Subscription::class => \App\Policies\Platform\PlatformResourcePolicy::class,
        // 'App\Models\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        //
    }
}
