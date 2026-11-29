<?php

namespace Tests\Feature;

use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Real HTTP checks through the panel gate (User::canAccessPanel), so a 403
 * here comes from our rules, not from Filament denying every request.
 */
class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(?string $role, array $permissions = [], ?School $school = null, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);

        if ($role !== null) {
            $roleModel = Role::firstOrCreate(['name' => $role]);
            foreach ($permissions as $permission) {
                Permission::firstOrCreate(['name' => $permission]);
            }
            $roleModel->givePermissionTo($permissions);
            $user->assignRole($roleModel);
        }

        if ($school !== null) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    private function debt(School $school): Debt
    {
        return Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => fake()->unique()->numerify('RA-###'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => fake()->unique()->numerify('###########'), 'document_type' => 'cpf'])->id,
            'principal_cents' => 1000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
    }

    public function test_only_active_super_admins_and_managers_reach_the_admin_panel(): void
    {
        $this->actingAs($this->user('manager'))->get('/admin')->assertOk();
        $this->actingAs($this->user('super_admin'))->get('/admin')->assertOk();
        $this->actingAs($this->user('manager', active: false))->get('/admin')->assertForbidden();
        $this->actingAs($this->user(null))->get('/admin')->assertForbidden();
        // Operational roles work in the web app, even with admin-resource permissions.
        foreach (['collector', 'legal', 'finance'] as $role) {
            $this->actingAs($this->user($role, ['ViewAny:Debt', 'View:Debt']))->get('/admin')->assertForbidden();
        }
    }

    public function test_deactivation_blocks_the_next_request(): void
    {
        $user = $this->user('manager', ['ViewAny:School']);
        $this->actingAs($user)->get('/admin')->assertOk();

        $user->update(['is_active' => false]);

        $this->actingAs($user->fresh())->get('/admin')->assertForbidden();
    }

    public function test_school_users_never_reach_the_admin_and_the_old_school_panel_is_gone(): void
    {
        // Even with an admin permission granted by mistake.
        $viewer = $this->user('school_viewer', ['ViewAny:Debt'], School::factory()->create());

        $this->actingAs($viewer)->get('/admin')->assertForbidden();
        $this->actingAs($viewer)->get('/escola')->assertNotFound(); // schools use /portal (WebPortalTest)
    }

    public function test_policies_are_enforced_over_http_once_inside_the_panel(): void
    {
        // Panel access alone grants nothing: each resource still checks its policy.
        $manager = $this->user('manager', ['ViewAny:Debt', 'View:Debt']);

        $this->actingAs($manager);
        $this->get(DebtResource::getUrl())->assertOk();
        $this->get(DebtResource::getUrl('edit', ['record' => $this->debt(School::factory()->create())]))->assertForbidden(); // DebtPolicy: needs Update:Debt
        $this->get(UserResource::getUrl())->assertForbidden(); // UserPolicy: needs the ViewAny:User permission
    }
}
