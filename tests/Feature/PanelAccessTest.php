<?php

namespace Tests\Feature;

use App\Filament\Resources\Debts\Pages\ViewDebt;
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

    public function test_only_active_users_with_a_role_reach_the_panel(): void
    {
        $this->actingAs($this->user('collector'))->get('/admin')->assertOk();
        $this->actingAs($this->user(null))->get('/admin')->assertForbidden();
        $this->actingAs($this->user('collector', active: false))->get('/admin')->assertForbidden();
    }

    public function test_deactivation_blocks_the_next_request(): void
    {
        $user = $this->user('manager');
        $this->actingAs($user)->get('/admin')->assertOk();

        $user->update(['is_active' => false]);

        $this->actingAs($user->fresh())->get('/admin')->assertForbidden();
    }

    public function test_school_users_use_only_the_portal_and_only_with_a_school(): void
    {
        $withSchool = $this->user('school_viewer', school: School::factory()->create());
        $withoutSchool = $this->user('school_viewer');

        $this->actingAs($withSchool)->get('/admin')->assertForbidden();
        $this->actingAs($withSchool)->get('/escola')->assertOk();
        $this->actingAs($withoutSchool)->get('/escola')->assertForbidden();

        // Operations staff stay out of the portal.
        $this->actingAs($this->user('manager'))->get('/escola')->assertForbidden();
    }

    public function test_policies_are_enforced_over_http_once_inside_the_panel(): void
    {
        $collector = $this->user('collector', ['ViewAny:Debt', 'View:Debt']);

        $this->actingAs($collector);
        $this->get(ViewDebt::getUrl(['record' => $this->debt(School::factory()->create())]))->assertOk();
        $this->get(UserResource::getUrl())->assertForbidden(); // UserPolicy: needs the ViewAny:User permission
    }
}
