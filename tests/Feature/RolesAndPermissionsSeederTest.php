<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialContracts\Pages\CreateCommercialContract;
use App\Filament\Resources\CommercialContracts\Pages\ListCommercialContracts;
use App\Filament\Resources\Debts\Pages\CreateDebt;
use App\Filament\Resources\Debts\Pages\ListDebts;
use App\Filament\Resources\Guardians\Pages\ListGuardians;
use App\Filament\Resources\LegalEntities\Pages\ListLegalEntities;
use App\Filament\Resources\Schools\Pages\CreateSchool;
use App\Filament\Resources\Schools\Pages\ListSchools;
use App\Filament\Resources\Students\Pages\ListStudents;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\School;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A fresh deploy (seeder only, no Shield UI clicks) gives each role exactly its area. */
class RolesAndPermissionsSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function as(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $school && $user->schools()->attach($school);
        $this->actingAs($user);

        return $user;
    }

    /** @param array<class-string, bool> $pages page => may open */
    private function assertPages(string $role, array $pages): void
    {
        foreach ($pages as $page => $allowed) {
            $test = Livewire::test($page);
            $allowed ? $test->assertOk() : $test->assertForbidden();
        }
    }

    public function test_reseeding_is_idempotent_and_keeps_permissions_added_in_the_ui(): void
    {
        Role::findByName('collector')->givePermissionTo(Permission::firstOrCreate(['name' => 'View:School']));
        $permissions = Permission::count();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame($permissions, Permission::count());
        $this->assertTrue(Role::findByName('collector')->hasPermissionTo('View:School'), 'reseeding must not revoke UI grants');
    }

    public function test_manager_runs_the_operation_but_not_contract_versions(): void
    {
        $this->as('manager');
        $this->assertPages('manager', [
            ListSchools::class => true, CreateSchool::class => true, ListLegalEntities::class => true,
            ListStudents::class => true, ListGuardians::class => true, ListDebts::class => true, CreateDebt::class => true,
            ListUsers::class => true, ListCommercialContracts::class => true, CreateCommercialContract::class => false,
        ]);
    }

    public function test_collector_and_legal_only_read_cases_and_contacts(): void
    {
        foreach (['collector', 'legal'] as $role) {
            $this->as($role);
            $this->assertPages($role, [
                ListDebts::class => true, ListGuardians::class => true, ListStudents::class => true,
                CreateDebt::class => false, ListSchools::class => false, ListUsers::class => false, ListCommercialContracts::class => false,
            ]);
        }
    }

    public function test_finance_reads_schools_and_contracts_without_editing(): void
    {
        $this->as('finance');
        $this->assertPages('finance', [
            ListSchools::class => true, ListLegalEntities::class => true, ListCommercialContracts::class => true, ListDebts::class => true,
            CreateSchool::class => false, CreateCommercialContract::class => false, CreateDebt::class => false, ListUsers::class => false,
        ]);
    }

    public function test_only_the_manager_role_reaches_the_admin_panel(): void
    {
        $this->assertTrue($this->as('manager')->canAccessPanel(Filament::getPanel('admin')));
        foreach (['collector', 'legal', 'finance', 'school_viewer'] as $role) {
            $this->assertFalse($this->as($role)->canAccessPanel(Filament::getPanel('admin')), "{$role} works in the web app, not /admin");
        }
    }

    public function test_school_viewer_reads_its_portal_only(): void
    {
        $school = School::factory()->create();
        $user = $this->as('school_viewer', $school);

        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));
        $this->get(route('portal.debts.index'))->assertOk();
        $this->get(route('app.debts.index'))->assertRedirect(route('portal.dashboard'));
    }
}
