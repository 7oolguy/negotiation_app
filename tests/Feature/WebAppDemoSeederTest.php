<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\JudicialCase;
use App\Models\Payment;
use App\Models\SerasaRecord;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\WebAppDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The demo seeder builds every area's data through the services, safely re-runnable; plus small web-app polish checks. */
class WebAppDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_covers_every_area_and_reseeding_adds_nothing(): void
    {
        $this->seed(WebAppDemoSeeder::class);
        $counts = fn (): array => [Debt::count(), Agreement::count(), Payment::count(), User::count()];
        $before = $counts();

        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, Agreement::sole()->status);
        $this->assertSame(1, Payment::where('status', Payment::STATUS_REPORTED)->count());
        $this->assertSame(2, Payment::where('status', Payment::STATUS_CONFIRMED)->count());
        $this->assertSame(Debt::SITUATION_SETTLED, Debt::where('external_reference', 'DEMO-004')->sole()->situation);
        $this->assertSame(SerasaRecord::STATUS_PENDING_REVIEW, SerasaRecord::sole()->status);
        $this->assertSame(JudicialCase::STAGE_FILING_APPROVED, JudicialCase::sole()->stage);
        $this->assertSame(['situation' => Debt::SITUATION_SUSPENDED, 'suspension_reason' => 'disputed'], Debt::where('external_reference', 'DEMO-006')->sole()->only('situation', 'suspension_reason'));
        $this->assertSame(Debt::STAGE_VERIFICATION, Debt::where('external_reference', 'DEMO-011')->sole()->stage);
        // Starting a legal step moved each case to its stage.
        $this->assertSame([Debt::STAGE_EXTRAJUDICIAL, Debt::STAGE_JUDICIAL], [Debt::where('external_reference', 'DEMO-008')->sole()->stage, Debt::where('external_reference', 'DEMO-009')->sole()->stage]);

        $this->seed(WebAppDemoSeeder::class);
        $this->assertSame($before, $counts());
    }

    public function test_each_demo_login_lands_in_its_area(): void
    {
        $this->seed(WebAppDemoSeeder::class);

        foreach (['gestor', 'cobrador', 'juridico', 'financeiro'] as $who) {
            $this->post('/login', ['email' => "{$who}@bomtrato.test", 'password' => WebAppDemoSeeder::PASSWORD])->assertRedirect('/app');
            $this->get('/')->assertRedirect('/app');
            $this->post('/logout');
        }

        $this->post('/login', ['email' => 'escola@bomtrato.test', 'password' => WebAppDemoSeeder::PASSWORD])->assertRedirect('/portal');
        $this->get('/')->assertRedirect('/portal');
        $this->get('/portal/dividas')->assertOk()->assertSee('DEMO-001')->assertDontSee('DEMO-010'); // other school's demo debt
    }

    public function test_demo_seeder_refuses_production(): void
    {
        $this->app['env'] = 'production';
        $this->seed(WebAppDemoSeeder::class);

        $this->assertSame(0, Debt::count());
        $this->assertSame(0, User::count());
    }

    public function test_lists_paginate_with_the_web_app_pagination(): void
    {
        $this->seed(WebAppDemoSeeder::class);
        $school = User::where('email', 'escola@bomtrato.test')->sole()->schools()->sole();
        foreach (range(1, 25) as $i) {
            Debt::create([
                'school_id' => $school->id,
                'student_id' => Student::create(['school_id' => $school->id, 'name' => "Aluno {$i}", 'enrollment_code' => "RA-P{$i}", 'status' => 'active'])->id,
                'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => "Resp {$i}", 'document' => str_pad((string) $i, 11, '9', STR_PAD_LEFT), 'document_type' => 'cpf'])->id,
                'principal_cents' => 1000,
            ]);
        }

        $this->actingAs(User::where('email', 'escola@bomtrato.test')->sole())
            ->get('/portal/dividas')->assertOk()->assertSee('Mostrando')->assertSee('Próxima')->assertSee('aria-label="Paginação"', false);
    }
}
