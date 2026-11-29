<?php

namespace Tests\Feature;

use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Regression: the debt page showed every amount as R$ 0,00. */
class DebtInfolistAmountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_debt_page_shows_stored_amounts_in_brl(): void
    {
        $school = School::factory()->create();
        $debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => 'RA-1', 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => '12345678901', 'document_type' => 'cpf'])->id,
            'principal_cents' => 150000,
            'interest_cents' => 5000,
            'fine_cents' => 3000,
            'correction_cents' => 2000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);

        $admin = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'super_admin']);
        foreach (['ViewAny:Debt', 'View:Debt'] as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }
        $role->givePermissionTo(['ViewAny:Debt', 'View:Debt']);
        $admin->assignRole($role);
        $this->actingAs($admin);

        Livewire::test(ViewDebt::class, ['record' => $debt->getRouteKey()])
            ->assertSee('R$ 1.500,00')
            ->assertSee('R$ 50,00')
            ->assertSee('R$ 30,00')
            ->assertSee('R$ 20,00')
            ->assertSee('R$ 1.600,00');
    }
}
