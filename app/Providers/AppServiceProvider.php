<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\RolePolicy;
use App\Services\LegalEscalationService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Role::class, RolePolicy::class);

        $this->defineDeskGates();
    }

    /**
     * Access to the staff desks of the web app (/app). Same rules the Filament
     * pages had before moving out of the admin panel; the "View:<Page>"
     * permissions keep their old names so existing role grants still apply.
     * Guests are denied by the Gate itself (typed User parameter).
     */
    private function defineDeskGates(): void
    {
        Gate::define('use-collector-desk', fn (User $user): bool => ! $user->isSchoolScoped()
            && ($user->hasAnyRole(['super_admin', 'superadmin', 'manager', 'collector', 'legal'])
                || $user->can('View:CollectorWorkspace')));

        Gate::define('use-legal-desk', fn (User $user): bool => LegalEscalationService::isLegalUser($user));

        Gate::define('view-manager-reports', fn (User $user): bool => ! $user->isSchoolScoped()
            && ($user->hasAnyRole(['super_admin', 'superadmin', 'manager'])
                || $user->can('View:ManagerReports')));
    }
}
