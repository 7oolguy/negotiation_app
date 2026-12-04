<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\RolePolicy;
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

        $this->defineReportGate();
    }

    /**
     * Manager reports (/app/relatorios). The "View:ManagerReports" permission
     * keeps its old Filament name so existing role grants still apply. Guests
     * are denied by the Gate itself (typed User parameter). Every other staff
     * page is open to all staff: the Painel and Casos filter by role.
     */
    private function defineReportGate(): void
    {
        Gate::define('view-manager-reports', fn (User $user): bool => ! $user->isSchoolScoped()
            && ($user->hasAnyRole(['super_admin', 'superadmin', 'manager'])
                || $user->can('View:ManagerReports')));
    }
}
