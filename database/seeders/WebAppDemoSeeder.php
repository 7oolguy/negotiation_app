<?php

namespace Database\Seeders;

use App\Models\Agreement;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionEntry;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\ProviderWebhookEvent;
use App\Models\School;
use App\Models\SchoolPaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\AgreementService;
use App\Services\AttributionService;
use App\Services\ChargeService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\LegalEscalationService;
use App\Services\MonthlyClosingService;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Fictional data to click through every area of the web app (QA and demos).
 * Local only, never in production. Run explicitly:
 *   php artisan db:seed --class=WebAppDemoSeeder
 *
 * Logins (password "password"): gestor@, gestor2@, cobrador@, cobrador2@,
 * juridico@, financeiro@ and escola@bomtrato.test.
 *
 * Every state is produced through the domain services (never raw inserts),
 * so the data obeys the same rules as real use. Debts are tagged DEMO-*;
 * if they exist the business part is skipped, so re-running is safe.
 * The 10% rate and the contract limits are fictional, for the demo only.
 */
class WebAppDemoSeeder extends Seeder
{
    public const PASSWORD = 'password';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('WebAppDemoSeeder ignorado em produção.');

            return;
        }

        $this->call([RolesAndPermissionsSeeder::class, InstitutionalSeeder::class]);

        [$schoolA, $schoolB] = School::orderBy('id')->take(2)->get()->all();

        $users = [
            'manager' => $this->user('gestor@bomtrato.test', 'Gestora Carla', 'manager'),
            'manager2' => $this->user('gestor2@bomtrato.test', 'Gestor Diego', 'manager'),
            'collector' => $this->user('cobrador@bomtrato.test', 'Cobradora Ana', 'collector'),
            'collector2' => $this->user('cobrador2@bomtrato.test', 'Cobrador Beto', 'collector'),
            'legal' => $this->user('juridico@bomtrato.test', 'Dra. Júlia (Jurídico)', 'legal'),
            'finance' => $this->user('financeiro@bomtrato.test', 'Fernando (Financeiro)', 'finance'),
            'school' => $this->user('escola@bomtrato.test', 'Escola Demo', 'school_viewer', $schoolA),
        ];

        if (Debt::where('external_reference', 'like', 'DEMO-%')->exists()) {
            $this->command?->info('Dados demo já existem; apenas usuários foram garantidos.');

            return;
        }

        $this->business($schoolA, $schoolB, $users);
        $this->command?->info('Dados demo criados. Senha de todos os usuários: '.self::PASSWORD);
    }

    private function user(string $email, string $name, string $role, ?School $school = null): User
    {
        $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => self::PASSWORD, 'email_verified_at' => now()]);
        $user->assignRole($role);
        $school && $user->schools()->syncWithoutDetaching([$school->id]);

        return $user;
    }

    /** @param array<string, User> $u */
    private function business(School $school, School $otherSchool, array $u): void
    {
        $lifecycle = app(DebtLifecycleService::class);
        $reconciliation = app(PaymentReconciliationService::class);
        $attribution = app(AttributionService::class);
        $legal = app(LegalEscalationService::class);

        $contract = CommercialContract::create(['school_id' => $school->id, 'reference_code' => 'DEMO-CT', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, [
            'rate_type' => 'percentage', 'rate_bps' => 1000,
            'approval_rules' => ['max_discount_bps' => '1000', 'max_installments' => '6', 'min_entry_bps' => '2000'],
        ]);
        $account = SchoolPaymentAccount::create([
            'school_id' => $school->id, 'provider' => 'fake', 'provider_account_ref' => 'demo-acc-'.$school->id,
            'beneficiary_name' => $school->name, 'beneficiary_document' => '00000000000191', 'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);

        // Last month: a recovery attributed to a documented contact, month closed, and the school contests it.
        $lastMonth = CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth()->addDays(9)->setTime(10, 0);
        $this->at($lastMonth, function () use ($school, $account, $u, $lifecycle, $reconciliation, $attribution): void {
            $debt = $this->debt($school, 'DEMO-004', 'Paula Ramos', 'Lucas Ramos', 80000, $u['collector'], $u['manager']);
            $action = $lifecycle->logAction($debt, ['channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'promise_to_pay', 'notes' => 'Prometeu quitar na semana.', 'acted_at' => now()->subDays(3)], $u['collector']);
            $this->pay($account, $debt, 80000, 'demo-tx-004', $u['manager'], $reconciliation);
            $attribution->decide(AttributionDecision::where('debt_id', $debt->id)->firstOrFail(), true, $u['finance'], 'Contato documentado antes do pagamento.', [$action->id]);
        });
        app(MonthlyClosingService::class)->close($school, $lastMonth, $u['finance']);
        $entry = CommissionEntry::where('school_id', $school->id)->where('type', CommissionEntry::TYPE_COMMISSION)->firstOrFail();
        $attribution->openDispute($entry, 'O responsável diz que pagou por iniciativa própria.', $u['school']);

        // Active case for the collector desk: contacts, a task due today, an internal note.
        $d1 = $this->debt($school, 'DEMO-001', 'Maria Souza', 'João Souza', 150000, $u['collector'], $u['manager'], installments: 3);
        $call = $lifecycle->logAction($d1, ['channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'no_answer', 'acted_at' => now()->subDays(2)], $u['collector']);
        $lifecycle->logAction($d1, ['channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'negotiating', 'notes' => 'Pediu proposta parcelada.', 'acted_at' => now()->subDay()], $u['collector']);
        $lifecycle->logAction($d1, ['channel' => CollectionAction::CHANNEL_INTERNAL_NOTE, 'outcome' => 'note', 'notes' => 'Renda reduzida; avaliar desconto.'], $u['collector']);
        $lifecycle->scheduleTask($d1, $u['collector'], 'Enviar proposta de acordo', now()->setTime(17, 0), priority: 'high', sourceAction: $call);
        $lifecycle->scheduleTask($d1, $u['collector'], 'Retornar ligação', now()->subDay()->setTime(10, 0));

        // Agreement outside the contract limits, waiting for a manager other than the proposer.
        $d2 = $this->debt($school, 'DEMO-002', 'Carlos Lima', 'Bia Lima', 200000, $u['collector'], $u['manager']);
        $lifecycle->logAction($d2, ['channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'negotiating', 'acted_at' => now()->subDays(3)], $u['collector']);
        app(AgreementService::class)->propose($d2, [
            'kind' => Agreement::KIND_AGREEMENT, 'discount_cents' => 50000, 'entry_amount_cents' => 30000,
            'installments_count' => 8, 'first_due_date' => today()->addDays(10)->toDateString(), 'notes' => 'Desconto acima do limite: precisa de aprovação.',
        ], $u['manager']);

        // Pix issued and partially paid this month: the payment waits in the attribution queue.
        $d3 = $this->debt($school, 'DEMO-003', 'Renata Alves', 'Pedro Alves', 120000, $u['collector2'], $u['manager']);
        $lifecycle->logAction($d3, ['channel' => CollectionAction::CHANNEL_EMAIL, 'outcome' => 'message_sent', 'acted_at' => now()->subDays(4)], $u['collector2']);
        $this->pay($account, $d3, 40000, 'demo-tx-003', $u['manager'], $reconciliation);
        app(ChargeService::class)->issue($account, [['debt' => $d3, 'amount_cents' => 80000]], 'boleto', CarbonImmutable::today()->addDays(5), $u['collector2']);

        // The school says it was paid directly: waits for finance to verify.
        $d5 = $this->debt($school, 'DEMO-005', 'Sérgio Melo', 'Clara Melo', 60000, $u['collector2'], $u['manager']);
        $reconciliation->reportExternalPayment($d5, 60000, CarbonImmutable::today()->subDays(2), $u['school'], ['payment_method' => 'pix']);

        // Disputed by the guardian: collection paused.
        $d6 = $this->debt($school, 'DEMO-006', 'Tiago Nunes', 'Lara Nunes', 90000, $u['collector'], $u['manager']);
        $lifecycle->placeHold($d6, DebtLifecycleService::HOLD_DISPUTED, 'Responsável contesta a cobrança.', $u['collector']);

        // Ready for collection, nobody assigned yet.
        $this->debt($school, 'DEMO-007', 'Helena Costa', 'Davi Costa', 70000, status: Debt::STATUS_READY_FOR_COLLECTION);

        // Legal track: Serasa waiting for decision, notice with a deadline, approved filing with events.
        $d8 = $this->debt($school, 'DEMO-008', 'Rogério Dias', 'Nina Dias', 450000, $u['collector'], $u['manager']);
        $legal->requestSerasa($d8, 'Sem resposta após cinco contatos em 60 dias.', $u['legal']);
        $notice = $legal->updateNoticeChecklist($legal->draftNotice($d8, [], $u['legal']), array_fill_keys(array_keys(config('legal.notice_checklist')), true), $u['legal']);
        $legal->sendNotice($notice, ['notice_path' => 'legal/notices/demo-notificacao.pdf', 'notice_original_name' => 'notificacao-demo.pdf',
            'delivery_method' => 'mail_ar', 'tracking_code' => 'DEMO123BR', 'sent_on' => today()->subDays(12)->toDateString(), 'response_deadline' => today()->addDays(3)->toDateString()], $u['legal']);
        $d9 = $this->debt($school, 'DEMO-009', 'Otávio Prado', 'Íris Prado', 980000, $u['collector'], $u['manager']);
        $case = $legal->decideJudicialReview($legal->openJudicialReview($d9, 'Valor alto e notificação sem resposta.', $u['legal']), true, 'Documentação completa.', $u['manager']);
        $legal->addCaseEvent($case, ['type' => 'deadline', 'title' => 'Protocolar petição inicial', 'occurs_at' => now()->addDays(2)->setTime(18, 0)->toDateTimeString()], $u['legal']);
        $legal->addCaseEvent($case, ['type' => 'expense', 'title' => 'Custas iniciais', 'occurs_at' => now()->toDateTimeString(), 'amount_cents' => 35000], $u['legal']);

        // Another school's debt: must never appear for escola@.
        $this->debt($otherSchool, 'DEMO-010', 'Outra Escola Resp', 'Outro Aluno', 50000, $u['collector2'], $u['manager']);

    }

    /** Debt (+ original installments), optionally assigned and put in active collection. */
    private function debt(School $school, string $ref, string $guardian, string $student, int $cents, ?User $collector = null, ?User $by = null, string $status = Debt::STATUS_ACTIVE_COLLECTION, int $installments = 1): Debt
    {
        $debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => $student, 'enrollment_code' => "RA-{$ref}", 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => $guardian, 'document' => str_pad((string) crc32($ref), 11, '0', STR_PAD_LEFT), 'document_type' => 'cpf'])->id,
            'external_reference' => $ref,
            'principal_cents' => $cents,
            'status' => $status,
        ]);

        $share = intdiv($cents, $installments);
        foreach (range(1, $installments) as $n) {
            $debt->installments()->create([
                'installment_number' => $n,
                'due_date' => today()->subMonths($installments - $n + 2),
                'principal_cents' => $n === $installments ? $cents - $share * ($installments - 1) : $share,
            ]);
        }

        if ($collector) {
            app(DebtLifecycleService::class)->assignCollector($debt, $collector, $by);
        }

        return $debt;
    }

    /** Charge + confirmed provider event, processed like a webhook (fake provider). */
    private function pay(SchoolPaymentAccount $account, Debt $debt, int $cents, string $tx, User $operator, PaymentReconciliationService $reconciliation): void
    {
        $charge = app(ChargeService::class)->issue($account, [['debt' => $debt, 'amount_cents' => $cents]], 'pix', CarbonImmutable::today()->addDay(), $operator);
        $payload = ['id' => "evt-{$tx}", 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => $tx, 'amount_cents' => $cents, 'fee_cents' => 99, 'occurred_at' => now()->toIso8601String()];

        $reconciliation->process(ProviderWebhookEvent::create([
            'provider' => 'fake', 'idempotency_key' => $payload['id'], 'event_type' => $payload['type'],
            'provider_charge_id' => $payload['charge_id'], 'provider_transaction_id' => $tx, 'payload' => $payload,
        ]));
    }

    /** Run $fn with the clock at $moment (records dated in a past month), then restore it. */
    private function at(CarbonImmutable $moment, callable $fn): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);

        try {
            $fn();
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }
}
