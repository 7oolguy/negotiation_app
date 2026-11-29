<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialContracts\Pages\EditCommercialContract;
use App\Filament\Resources\CommercialContracts\RelationManagers\VersionsRelationManager;
use App\Models\CommercialContract;
use App\Models\LegalEntity;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Regression: form field names must match contract_versions columns, or the
 * service's whitelist silently drops the values (attribution window and
 * billing closing day were lost this way).
 */
class ContractVersionFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_version_form_persists_attribution_window_and_billing_closing_day(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin']));
        $this->actingAs($admin);

        $contract = CommercialContract::create([
            'legal_entity_id' => LegalEntity::factory()->create()->id,
            'reference_code' => 'CTR-TEST-001',
            'status' => 'active',
        ]);

        Livewire::test(VersionsRelationManager::class, [
            'ownerRecord' => $contract,
            'pageClass' => EditCommercialContract::class,
        ])
            ->callAction(TestAction::make('create')->table(), data: [
                'attribution_window_days' => 45,
                'billing_closing_day' => 10,
            ])
            ->assertHasNoFormErrors();

        $version = $contract->versions()->sole();
        $this->assertSame(45, $version->attribution_window_days);
        $this->assertSame(10, $version->billing_closing_day);
    }
}
