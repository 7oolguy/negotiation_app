<?php

namespace Tests\Feature;

use App\Livewire\App\Debts\Show as DebtShow;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\JudicialCase;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\WebAppDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Guided tour: every /app and /portal page has one, the "?" button and the
 * data-tour markers render per role (the browser drops steps whose marker is
 * missing), and "seen" stops only the auto-open.
 */
class WebTourTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_every_app_and_portal_page_has_a_tour(): void
    {
        $pages = collect(Route::getRoutes()->getRoutes())
            ->map->getName()
            ->filter(fn (?string $name): bool => Str::startsWith((string) $name, ['app.', 'portal.']) && ! Str::endsWith($name, '.account'));

        $this->assertNotEmpty($pages);
        foreach ($pages as $page) {
            $this->assertNotEmpty(config('tours')[$page] ?? null, "Página sem tour: {$page}");
        }
    }

    public function test_every_tour_step_points_at_a_marker_that_exists_in_the_views(): void
    {
        $views = collect(File::allFiles(resource_path('views')))->map->getContents()->join("\n");
        preg_match_all('/data-tour="([^"]+)"/', $views, $m);
        // Debt tabs are marked in a loop: data-tour="debt.tab.{{ $key }}".
        $markers = collect($m[1])->merge(collect(array_keys(DebtShow::TABS + DebtShow::LEGAL_TABS))->map(fn ($k) => "debt.tab.{$k}"));

        foreach (config('tours') as $page => $steps) {
            foreach ($steps as $step) {
                $this->assertArrayHasKey('title', $step);
                $this->assertArrayHasKey('text', $step);
                $this->assertTrue($step['el'] === null || $markers->contains($step['el']), "{$page}: marcador {$step['el']} não existe em nenhuma view");
            }
        }
    }

    public function test_markers_follow_what_each_staff_role_can_see(): void
    {
        $this->seed(WebAppDemoSeeder::class);
        $debt = Debt::where('external_reference', 'DEMO-001')->sole();

        // Collector: own desk without the team filter, no legal tabs, no assignment button.
        $this->as('cobrador@bomtrato.test');
        $this->assertMarkers('/app', ['layout.tour', 'layout.nav', 'home.desks', 'layout.user-menu']);
        $this->assertMarkers('/app/mesa', ['desk.tasks', 'desk.filters', 'desk.portfolio'], ['desk.collector-filter']);
        $this->assertMarkers("/app/dividas/{$debt->id}", ['debt.summary', 'debt.action.log', 'debt.tab.acordos'], ['debt.action.assign', 'debt.tab.serasa', 'debt.tab.judicial']);
        $this->get('/app/relatorios')->assertForbidden();

        // Manager: whole team, assigns collectors, sees legal tabs and reports.
        $this->as('gestor@bomtrato.test');
        $this->assertMarkers('/app/mesa', ['desk.collector-filter']);
        $this->assertMarkers("/app/dividas/{$debt->id}", ['debt.action.assign', 'debt.tab.serasa', 'debt.tab.notificacoes', 'debt.tab.judicial']);
        $this->assertMarkers('/app/relatorios', ['reports.filters', 'reports.channels', 'reports.schools', 'reports.collectors', 'reports.aging']);

        // Legal: legal desk and cases, legal tabs on the debt.
        $this->as('juridico@bomtrato.test');
        $this->assertMarkers('/app/juridico', ['legal.deadlines', 'legal.reviews', 'legal.approved']);
        $this->assertMarkers('/app/juridico/casos', ['cases.search', 'cases.stage', 'cases.table']);
        $this->assertMarkers('/app/juridico/casos/'.JudicialCase::sole()->id, ['case.summary', 'case.stage-actions', 'case.events']);
        $this->assertMarkers("/app/dividas/{$debt->id}", ['debt.tab.serasa'], ['debt.action.assign']);

        // Finance: finance pages, no legal tabs.
        $this->as('financeiro@bomtrato.test');
        $this->assertMarkers('/app/financeiro/atribuicoes', ['attr.status-filter', 'attr.table', 'attr.decide']);
        $this->assertMarkers('/app/financeiro/pagamentos-diretos', ['ext.status-filter', 'ext.table', 'ext.verify']);
        $this->assertMarkers('/app/financeiro/comissoes', ['comm.filters', 'comm.table', 'comm.actions']);
        $this->assertMarkers('/app/financeiro/faturas', ['inv.school-filter', 'inv.close-month', 'inv.table', 'inv.exports']);
        $this->assertMarkers('/app/financeiro/faturas/'.CommissionInvoice::first()->id, ['invoice.summary', 'invoice.exports', 'invoice.lines']);
        $this->assertMarkers("/app/dividas/{$debt->id}", ['debt.summary'], ['debt.tab.serasa']);
    }

    public function test_school_portal_pages_have_their_tour(): void
    {
        $this->seed(WebAppDemoSeeder::class);
        $debt = Debt::where('external_reference', 'DEMO-001')->sole();
        $invoice = CommissionInvoice::where('school_id', $debt->school_id)->first();
        $this->as('escola@bomtrato.test');

        $this->assertMarkers('/portal', ['layout.tour', 'layout.nav', 'portal-home.metrics', 'portal-home.shortcuts', 'layout.user-menu']);
        $this->assertMarkers('/portal/dividas', ['pdebts.search', 'pdebts.status', 'pdebts.table']);
        $this->assertMarkers("/portal/dividas/{$debt->id}", ['pdebt.summary', 'pdebt.report', 'pdebt.agreements', 'pdebt.payments', 'pdebt.history']);
        $this->assertMarkers('/portal/faturas', ['pinv.table', 'pinv.exports']);
        $this->assertMarkers("/portal/faturas/{$invoice->id}", ['pinvoice.summary', 'pinvoice.exports', 'pinvoice.lines']);
        $this->assertMarkers('/portal/prestacao-de-contas', ['stmt.filters', 'stmt.summary', 'stmt.receipts']);

        // Staff-only markers never reach the portal.
        $this->assertMarkers('/portal', [], ['home.desks', 'debt.action.log']);
    }

    public function test_tour_opens_by_itself_until_seen_and_the_button_stays(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole('collector');
        $this->actingAs($user);

        $this->get('/app')->assertOk()->assertSee('data-tour-autostart', false)->assertSee('id="tour-steps"', false)->assertSee('Rever este tour');
        $this->get('/app/dividas')->assertSee('data-tour-autostart', false);

        $this->postJson('/tour/visto', ['page' => 'app.dashboard'])->assertNoContent();
        $this->postJson('/tour/visto', ['page' => 'app.dashboard'])->assertNoContent(); // idempotent
        $this->assertSame(['app.dashboard'], $user->fresh()->tours_seen);

        // Seen: no auto-open, but the "?" button still reopens it. Other pages keep their own state.
        $this->get('/app')->assertSee('data-tour-open', false)->assertDontSee('data-tour-autostart', false);
        $this->get('/app/dividas')->assertSee('data-tour-autostart', false);

        $this->postJson('/tour/visto', ['page' => 'nao.existe'])->assertStatus(422);
        $this->postJson('/tour/visto', [])->assertStatus(422);
    }

    public function test_marking_a_tour_seen_needs_login(): void
    {
        $this->postJson('/tour/visto', ['page' => 'app.dashboard'])->assertUnauthorized();
    }

    private function as(string $email): void
    {
        $this->actingAs(User::where('email', $email)->sole());
    }

    /** @param list<string> $present @param list<string> $absent */
    private function assertMarkers(string $url, array $present, array $absent = []): void
    {
        $html = $this->get($url)->assertOk()->getContent();
        foreach ($present as $el) {
            $this->assertStringContainsString("data-tour=\"{$el}\"", $html, "{$url}: falta {$el}");
        }
        foreach ($absent as $el) {
            $this->assertStringNotContainsString("data-tour=\"{$el}\"", $html, "{$url}: não deveria ter {$el}");
        }
    }
}
