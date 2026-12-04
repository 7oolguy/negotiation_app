<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\User;
use App\Services\PendingWork;
use Database\Seeders\WebAppDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Painel's pending list on the demo data: each role sees its own work, and only that. */
class PainelTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> item key prefix => case reference, for $email */
    private function work(string $email, array $filters = []): array
    {
        return app(PendingWork::class)->for(User::where('email', $email)->sole(), $filters + ['days' => 7])
            ->mapWithKeys(fn (array $i) => [$i['key'] => $i['type'].':'.$i['debt']?->external_reference])->all();
    }

    public function test_each_role_sees_its_own_pending_work(): void
    {
        $this->withoutVite();
        $this->seed(WebAppDemoSeeder::class);

        $manager = array_values($this->work('gestor@bomtrato.test'));
        // Managers also check payments (they are in PaymentService::FINANCE_ROLES).
        foreach (['checks:DEMO-011', 'suspended:DEMO-006', 'approvals:DEMO-002', 'tasks:DEMO-001', 'payments:DEMO-005'] as $expected) {
            $this->assertContains($expected, $manager);
        }

        // Collector Ana: her own tasks and suspended case; nothing from unassigned or others' cases.
        $ana = array_values($this->work('cobrador@bomtrato.test'));
        $this->assertContains('suspended:DEMO-006', $ana);
        $this->assertContains('tasks:DEMO-001', $ana);
        $this->assertNotContains('checks:DEMO-011', $ana);
        $this->assertEmpty(array_filter($ana, fn ($i) => preg_match('/^(legal|approvals|payments):/', $i)));

        $this->assertSame(['payments:DEMO-005'], array_values(array_filter($this->work('financeiro@bomtrato.test'), fn ($i) => str_starts_with($i, 'payments:'))));
        $this->assertContains('legal:DEMO-008', array_values($this->work('juridico@bomtrato.test')));

        // School filter: the other school has none of this school's work.
        $other = Debt::where('external_reference', 'DEMO-010')->sole()->school_id;
        $this->assertNotContains('checks:DEMO-011', array_values($this->work('gestor@bomtrato.test', ['school_id' => $other])));

        $this->actingAs(User::where('email', 'gestor@bomtrato.test')->sole())->get('/app')->assertOk()->assertSee('Conferir dívida antes da cobrança');
    }
}
