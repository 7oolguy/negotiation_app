<?php

namespace Tests\Feature;

use App\Filament\Resources\SchoolPaymentAccounts\Pages\ListSchoolPaymentAccounts;
use App\Livewire\App\Debts\Tabs\Charges;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\PaymentCharge;
use App\Models\School;
use App\Models\SchoolPaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Payments\Providers\FakePaymentProvider;
use App\Services\ChargeService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase7PaymentsUiTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Debt $debt;

    private SchoolPaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);

        $this->school = School::factory()->create();
        $guardian = Guardian::create([
            'school_id' => $this->school->id,
            'name' => 'Maria Responsável Sigilosa',
            'document' => '11122233344',
            'document_type' => 'cpf',
        ]);
        $student = Student::create([
            'school_id' => $this->school->id,
            'name' => 'Joãozinho Aluno Sigiloso',
            'enrollment_code' => 'RA-001',
            'status' => 'active',
        ]);
        $this->debt = Debt::create([
            'school_id' => $this->school->id,
            'student_id' => $student->id,
            'guardian_id' => $guardian->id,
            'external_reference' => 'ERP-001',
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $this->debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        $this->account = SchoolPaymentAccount::create([
            'school_id' => $this->school->id,
            'provider' => 'fake',
            'provider_account_ref' => 'acc_1',
            'beneficiary_name' => 'Colégio Beneficiário LTDA',
            'beneficiary_document' => '00000000000191',
            'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);
    }

    private function user(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $roleModel = Role::firstOrCreate(['name' => $role]);
        foreach (['ViewAny:Debt', 'View:Debt'] as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }
        $roleModel->givePermissionTo(['ViewAny:Debt', 'View:Debt']);
        $user->assignRole($roleModel);
        if ($school) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    private function issue(string $method = PaymentCharge::METHOD_PIX): PaymentCharge
    {
        return app(ChargeService::class)->issue(
            $this->account,
            [['debt' => $this->debt, 'amount_cents' => 100000]],
            $method,
            CarbonImmutable::today()->addDays(3),
            $this->user('manager'),
        );
    }

    public function test_payer_page_shows_only_payment_instructions_and_no_personal_data(): void
    {
        $charge = $this->issue();

        $response = $this->get(route('payer.charge', $charge->public_token))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Colégio Beneficiário LTDA')
            ->assertSee('R$ 1.000,00')
            ->assertSee($charge->pix_copy_paste)
            ->assertDontSee('Joãozinho')
            ->assertDontSee('Maria Responsável')
            ->assertDontSee('11122233344')
            ->assertDontSee('ERP-001');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->get('/pagar/'.str_repeat('x', 48))->assertNotFound();
        $this->get('/pagar/short')->assertNotFound();
    }

    public function test_payer_page_hides_instructions_once_paid_or_unavailable(): void
    {
        $boleto = $this->issue(PaymentCharge::METHOD_BOLETO);
        $this->get(route('payer.charge', $boleto->public_token))->assertSee($boleto->boleto_digitable_line);

        $body = json_encode(['id' => 'evt_1', 'type' => 'payment_confirmed', 'charge_id' => $boleto->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 100000]);
        $this->call('POST', route('webhooks.payments', 'fake'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakePaymentProvider::sign($body)], content: $body)->assertOk();

        $this->get(route('payer.charge', $boleto->public_token))
            ->assertSee('Pagamento confirmado')
            ->assertDontSee($boleto->boleto_digitable_line);

        $expired = $this->issue();
        $expired->update(['status' => PaymentCharge::STATUS_EXPIRED]);
        $this->get(route('payer.charge', $expired->public_token))
            ->assertSee('não está mais disponível')
            ->assertDontSee($expired->pix_copy_paste);
    }

    public function test_only_finance_manages_accounts_and_beneficiary_changes_reset_verification(): void
    {
        // Livewire page checks: HTTP panel access is blocked for every user until User implements FilamentUser (Phase 11).
        $this->actingAs($this->user('collector'));
        Livewire::test(ListSchoolPaymentAccounts::class)->assertForbidden();

        $this->actingAs($this->user('school_viewer', $this->school));
        Livewire::test(ListSchoolPaymentAccounts::class)->assertForbidden();

        $finance = $this->user('finance');
        $this->actingAs($finance);
        Livewire::test(ListSchoolPaymentAccounts::class)->assertOk();

        $this->account->update(['beneficiary_document' => '11111111000191']);
        $this->assertSame(SchoolPaymentAccount::STATUS_PENDING, $this->account->refresh()->verification_status);

        Livewire::test(ListSchoolPaymentAccounts::class)
            ->callAction(TestAction::make('verify')->table($this->account), data: ['reason' => 'Contrato social e titularidade conferidos.'])
            ->assertNotified('Status da conta atualizado');

        $this->account->refresh();
        $this->assertSame(SchoolPaymentAccount::STATUS_VERIFIED, $this->account->verification_status);
        $this->assertSame($finance->id, $this->account->verified_by);
    }

    public function test_operator_issues_charge_from_the_case_page_and_school_cannot(): void
    {
        $this->actingAs($this->user('collector'));

        Livewire::test(Charges::class, ['debt' => $this->debt])
            ->call('startIssue')
            ->set('accountId', (string) $this->account->id)->set('method', PaymentCharge::METHOD_PIX)
            ->set('amount', '1.000,00')->set('dueDate', today()->addDays(2)->toDateString())
            ->call('issue')
            ->assertHasNoErrors()->assertSee('Copiar link do pagador');

        $charge = PaymentCharge::sole();
        $this->assertSame(100000, $charge->amount_cents);

        // School users: no charges tab (staff only) and no payer link or issue control on the portal.
        $this->actingAs($this->user('school_viewer', $this->school));
        Livewire::test(Charges::class, ['debt' => $this->debt])->assertForbidden();
        $this->withoutVite()->get(route('portal.debts.show', $this->debt))
            ->assertOk()
            ->assertDontSee($charge->public_token)
            ->assertDontSee('Emitir cobrança');
    }

    // School reports an external payment and finance verifies it in the queue: WebPortalTest
    // (report stays pending, no money) and WebFinanceTest (finance-only queue, verify settles the debt).
}
