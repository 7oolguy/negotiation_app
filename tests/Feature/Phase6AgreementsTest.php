<?php

namespace Tests\Feature;

use App\Livewire\App\Debts\Tabs\Agreements;
use App\Models\Agreement;
use App\Models\AgreementInstallment;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AgreementService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase6AgreementsTest extends TestCase
{
    use RefreshDatabase;

    private AgreementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(AgreementService::class);
    }

    /** Debt of R$ 2.000,00 (200000 cents) with two original installments. */
    private function createDebt(School $school, array $overrides = []): Debt
    {
        $student = Student::create([
            'school_id' => $school->id,
            'name' => 'Aluno '.fake()->firstName(),
            'enrollment_code' => 'RA-'.fake()->unique()->numerify('#####'),
            'status' => 'active',
        ]);

        $guardian = Guardian::create([
            'school_id' => $school->id,
            'name' => 'Responsável '.fake()->lastName(),
            'document' => fake()->unique()->numerify('###########'),
            'document_type' => 'cpf',
        ]);

        $debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'guardian_id' => $guardian->id,
            'external_reference' => 'ERP-'.fake()->unique()->numerify('#####'),
            'principal_cents' => 180000,
            'interest_cents' => 12000,
            'fine_cents' => 8000,
            'correction_cents' => 0,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
            ...$overrides,
        ]);

        foreach ([1, 2] as $n) {
            $debt->installments()->create([
                'installment_number' => $n,
                'due_date' => now()->subMonths(3 - $n)->toDateString(),
                'principal_cents' => 90000,
                'interest_cents' => 6000,
                'fine_cents' => 4000,
            ]);
        }

        return $debt;
    }

    /** Active school contract: max 10% discount, max 6 installments, min 20% entry. */
    private function createContract(School $school, array $rules = ['max_discount_bps' => '1000', 'max_installments' => '6', 'min_entry_bps' => '2000']): void
    {
        $contract = CommercialContract::create([
            'school_id' => $school->id,
            'reference_code' => 'CT-'.fake()->unique()->numerify('####'),
            'status' => 'active',
        ]);

        app(ContractVersioningService::class)->createVersion($contract, ['approval_rules' => $rules]);
    }

    private function user(string $roleName, ?School $school = null): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        foreach (['ViewAny:Debt', 'View:Debt'] as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }
        $role->givePermissionTo(['ViewAny:Debt', 'View:Debt']);

        $user = User::factory()->create();
        $user->assignRole($role);
        if ($school) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    private function terms(array $overrides = []): array
    {
        return [
            'kind' => Agreement::KIND_AGREEMENT,
            'discount_cents' => 10000, // 5%
            'entry_amount_cents' => 40000, // ~21% of 190000
            'installments_count' => 3,
            'first_due_date' => now()->addWeek()->toDateString(),
            ...$overrides,
        ];
    }

    public function test_schedule_sums_exactly_to_negotiated_total_with_monthly_due_dates(): void
    {
        $first = CarbonImmutable::parse('2027-01-31');
        $rows = AgreementService::buildSchedule(100001, 20000, 3, $first);

        $this->assertSame([0, 1, 2, 3], array_column($rows, 'installment_number'));
        $this->assertSame(100001, array_sum(array_column($rows, 'amount_cents')));
        $this->assertSame([20000, 26667, 26667, 26667], array_column($rows, 'amount_cents'));
        // Entry on first date, installments monthly after it, without day overflow.
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], array_column($rows, 'due_date'));

        $noEntry = AgreementService::buildSchedule(1000, 0, 3, $first);
        $this->assertSame([333, 333, 334], array_column($noEntry, 'amount_cents'));
        $this->assertSame('2027-01-31', $noEntry[0]['due_date']);
    }

    public function test_proposal_within_contract_limits_is_auto_approved_and_moves_debt_to_negotiating(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');

        $agreement = $this->service->propose($debt, $this->terms(), $collector);

        $this->assertSame(Agreement::STATUS_APPROVED, $agreement->status);
        $this->assertFalse($agreement->requires_approval);
        $this->assertNotNull($agreement->contract_version_id);
        $this->assertSame(200000, $agreement->originalTotalCents());
        $this->assertSame(190000, $agreement->negotiated_total_cents);
        $this->assertSame(190000, (int) $agreement->installments()->sum('amount_cents'));
        $this->assertCount(4, $agreement->installments);
        $this->assertSame(Debt::STATUS_NEGOTIATING, $debt->refresh()->status);
    }

    public function test_proposal_beyond_limits_requires_manager_approval_with_separation_of_duties(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');
        $managerA = $this->user('manager');
        $managerB = $this->user('manager');

        // 15% discount, 12 installments, no entry: all three limits exceeded.
        $agreement = $this->service->propose($debt, $this->terms([
            'discount_cents' => 30000,
            'entry_amount_cents' => 0,
            'installments_count' => 12,
        ]), $collector);

        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $agreement->status);
        $this->assertTrue($agreement->requires_approval);
        $this->assertCount(3, $agreement->approval_reasons);

        try {
            $this->service->approve($agreement, $collector);
            $this->fail('Collector must not approve.');
        } catch (DomainException) {
        }

        // A manager who proposed cannot approve their own proposal.
        $debt2 = $this->createDebt($school);
        $own = $this->service->propose($debt2, $this->terms(['discount_cents' => 30000]), $managerA);
        $this->expectExceptionMessage('segregação de funções');

        try {
            $this->service->approve($own, $managerA);
        } finally {
            $approved = $this->service->approve($agreement, $managerB, 'Autorizado pela diretoria.');
            $this->assertSame(Agreement::STATUS_APPROVED, $approved->status);
            $this->assertSame($managerB->id, $approved->approved_by);
        }
    }

    public function test_missing_contract_or_unconfigured_limit_never_auto_approves(): void
    {
        $school = School::factory()->create();
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');

        $noContract = $this->service->propose($debt, $this->terms(), $collector);
        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $noContract->status);

        $otherSchool = School::factory()->create();
        $this->createContract($otherSchool, ['max_installments' => '6']); // no discount limit configured
        $debt2 = $this->createDebt($otherSchool);

        $withDiscount = $this->service->propose($debt2, $this->terms(), $collector);
        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $withDiscount->status);
        $this->assertContains('Desconto sem limite configurado no contrato.', $withDiscount->approval_reasons);
    }

    public function test_signed_agreement_never_settles_debt_nor_touches_original_installments(): void
    {
        Storage::fake('private');
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');
        $originalInstallments = $debt->installments()->get()->toArray();

        $agreement = $this->service->propose($debt, $this->terms(), $collector);

        // Signing without evidence is blocked.
        try {
            $this->service->sign($agreement, ['acceptance_channel' => 'whatsapp', 'accepted_at' => now(), 'acceptance_evidence_path' => ''], $collector);
            $this->fail('Signing without evidence must fail.');
        } catch (DomainException) {
        }

        $signed = $this->service->sign($agreement, [
            'acceptance_channel' => 'whatsapp',
            'accepted_at' => now()->subMinute(),
            'acceptance_evidence_path' => 'agreement-evidence/aceite.png',
        ], $collector);

        $this->assertSame(Agreement::STATUS_SIGNED, $signed->status);
        $debt->refresh();
        $this->assertSame(Debt::STATUS_AGREED, $debt->status);
        $this->assertNotSame(Debt::STATUS_SETTLED, $debt->status);
        $this->assertSame(200000, $debt->totalAmountCents());
        $this->assertSame($originalInstallments, $debt->installments()->get()->toArray());
        $this->assertSame(0, (int) DebtInstallment::where('debt_id', $debt->id)->sum('paid_cents'));
        $this->assertSame(0, (int) AgreementInstallment::where('agreement_id', $agreement->id)->sum('paid_cents'));
        $this->assertSame(0, AgreementInstallment::where('status', AgreementInstallment::STATUS_PAID)->count());
    }

    public function test_promise_is_never_signed_does_not_settle_and_is_superseded_by_agreement(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');

        $promise = $this->service->propose($debt, ['kind' => Agreement::KIND_PROMISE, 'first_due_date' => now()->addDays(3)->toDateString()], $collector);

        $this->assertSame(Agreement::STATUS_APPROVED, $promise->status);
        $this->assertCount(1, $promise->installments);
        $this->assertSame(200000, $promise->installments->first()->amount_cents);
        $this->assertSame(Debt::STATUS_NEGOTIATING, $debt->refresh()->status);

        try {
            $this->service->sign($promise, ['acceptance_channel' => 'whatsapp', 'accepted_at' => now(), 'acceptance_evidence_path' => 'x.png'], $collector);
            $this->fail('Promise must not be signable.');
        } catch (DomainException) {
        }

        // Only one promise at a time.
        $this->expectException(DomainException::class);

        try {
            $this->service->propose($debt, ['kind' => Agreement::KIND_PROMISE, 'first_due_date' => now()->addDays(5)->toDateString()], $collector);
        } finally {
            $agreement = $this->service->propose($debt, $this->terms(), $collector);
            $this->assertSame(Agreement::STATUS_CANCELLED, $promise->refresh()->status);
            $this->assertSame(Agreement::STATUS_CANCELLED, $promise->installments()->first()->status);
            $this->assertSame(Agreement::STATUS_APPROVED, $agreement->status);
            $this->assertSame(Debt::STATUS_NEGOTIATING, $debt->refresh()->status);
        }
    }

    public function test_only_one_open_agreement_and_paused_debts_cannot_negotiate(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $collector = $this->user('collector');

        $debt = $this->createDebt($school);
        $this->service->propose($debt, $this->terms(), $collector);

        try {
            $this->service->propose($debt, $this->terms(), $collector);
            $this->fail('Second open agreement must fail.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('acordo formal em aberto', $e->getMessage());
        }

        $disputed = $this->createDebt($school);
        app(DebtLifecycleService::class)->placeHold($disputed, DebtLifecycleService::HOLD_DISPUTED, 'Contestação');

        $this->expectExceptionMessage('Cobrança pausada');
        $this->service->propose($disputed, $this->terms(), $collector);
    }

    public function test_broken_agreement_returns_debt_to_active_collection(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');

        $agreement = $this->service->propose($debt, $this->terms(), $collector);
        $this->service->sign($agreement, ['acceptance_channel' => 'in_person', 'accepted_at' => now()->subHour(), 'acceptance_evidence_path' => 'a.pdf'], $collector);

        $broken = $this->service->markBroken($agreement, 'Entrada não paga.', $collector);

        $this->assertSame(Agreement::STATUS_BROKEN, $broken->status);
        $this->assertNotNull($broken->closed_at);
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->refresh()->status);
        $this->assertSame(0, $broken->installments()->where('status', AgreementInstallment::STATUS_OPEN)->count());
    }

    public function test_school_viewer_tracks_agreements_read_only(): void
    {
        Storage::fake('private');
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $this->createContract($schoolA);
        $debtA = $this->createDebt($schoolA);
        $collector = $this->user('collector');
        $viewer = $this->user('school_viewer', $schoolA);

        $agreement = $this->service->propose($debtA, $this->terms(), $collector);
        Storage::disk('private')->put('agreement-evidence/a.pdf', 'pdf');
        $this->service->sign($agreement, ['acceptance_channel' => 'email', 'accepted_at' => now()->subHour(), 'acceptance_evidence_path' => 'agreement-evidence/a.pdf'], $collector);

        try {
            $this->service->propose($this->createDebt($schoolA, ['status' => Debt::STATUS_ACTIVE_COLLECTION]), $this->terms(), $viewer);
            $this->fail('School viewer must not negotiate.');
        } catch (DomainException) {
        }

        $this->assertFalse($viewer->can('downloadEvidence', $agreement));
        $this->assertFalse($viewer->can('view', $this->service->propose($this->createDebt($schoolB), $this->terms(), $collector)));

        $this->actingAs($viewer);
        $this->get(route('agreements.evidence', $agreement))->assertForbidden();

        // Portal: sees the agreement, with no negotiation controls; the staff agreements tab is closed.
        $this->withoutVite()->get(route('portal.debts.show', $debtA))
            ->assertOk()
            ->assertSee('Acordo Formal')
            ->assertDontSee('Nova negociação')
            ->assertDontSee('Quebrado');
        Livewire::test(Agreements::class, ['debt' => $debtA])->assertForbidden();

        $this->actingAs($collector);
        $this->get(route('agreements.evidence', $agreement))->assertOk();
    }

    public function test_collector_proposes_and_manager_approves_through_debt_case_view(): void
    {
        $school = School::factory()->create();
        $this->createContract($school);
        $debt = $this->createDebt($school);
        $collector = $this->user('collector');
        $manager = $this->user('manager');

        $this->actingAs($collector);
        // Same terms as $this->terms() with a R$ 500 discount (above the contract limit), typed in reais.
        Livewire::test(Agreements::class, ['debt' => $debt])
            ->call('show', 'propose')
            ->set('kind', Agreement::KIND_AGREEMENT)->set('discount', '500,00')->set('entry', '400,00')->set('installments', '3')
            ->call('propose')
            ->assertHasNoErrors()->assertSee('Negociação registrada.');

        $agreement = $debt->agreements()->sole();
        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $agreement->status);

        // Collectors get no approve control and the service refuses a forged call.
        Livewire::test(Agreements::class, ['debt' => $debt])
            ->assertDontSee('Aprovar')
            ->call('show', "approve:{$agreement->id}")->call('decide', $agreement->id)
            ->assertSet('flash.tone', 'danger');
        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $agreement->refresh()->status);

        $this->actingAs($manager);
        Livewire::test(Agreements::class, ['debt' => $debt])
            ->call('show', "approve:{$agreement->id}")->set('reason', 'Ok')->call('decide', $agreement->id)
            ->assertSee('Acordo aprovado.');

        $this->assertSame(Agreement::STATUS_APPROVED, $agreement->refresh()->status);
    }
}
