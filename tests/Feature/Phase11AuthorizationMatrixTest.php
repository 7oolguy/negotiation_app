<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\CollectionAction;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\ExtrajudicialNotice;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SerasaRecord;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Phase 11: every route that hands out school data or private files, hit by
 * every role, including forged ids of another school. One table, so a new
 * route or role change shows up as a single failing cell.
 */
class Phase11AuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    /** @var array<string, string> name => URL, all pointing at School B records */
    private array $urls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00'));
        Storage::fake('private');
        // Same permissions a fresh deploy gets: the matrix checks the real baseline.
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->schoolA = School::factory()->create(['name' => 'Escola A']);
        $this->schoolB = School::factory()->create(['name' => 'Escola B']);
        $debt = $this->debt($this->schoolB);
        $file = fn (string $path): string => tap($path, fn () => Storage::disk('private')->put($path, 'conteúdo privado'));

        $public = CollectionAction::create(['debt_id' => $debt->id, 'channel' => 'whatsapp', 'outcome' => 'contacted', 'evidence_path' => $file('collection-evidence/public.png')]);
        $internal = CollectionAction::create(['debt_id' => $debt->id, 'channel' => 'internal_note', 'outcome' => 'note', 'evidence_path' => $file('collection-evidence/internal.png')]);
        $agreement = Agreement::create([
            'debt_id' => $debt->id, 'kind' => 'agreement', 'status' => 'signed', 'original_principal_cents' => 100000,
            'original_interest_cents' => 0, 'original_fine_cents' => 0, 'original_correction_cents' => 0,
            'negotiated_total_cents' => 100000, 'first_due_date' => '2026-12-01', 'acceptance_evidence_path' => $file('agreement-evidence/a.pdf'),
        ]);
        $report = ExternalPaymentReport::create(['debt_id' => $debt->id, 'reported_amount_cents' => 1000, 'paid_on' => '2026-11-01', 'status' => 'pending', 'evidence_path' => $file('external-payment-evidence/r.pdf')]);
        $invoice = CommissionInvoice::create(['school_id' => $this->schoolB->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'total_cents' => 0, 'status' => 'issued']);
        $serasa = SerasaRecord::create(['debt_id' => $debt->id, 'status' => 'pending_review', 'evidence_path' => $file('legal/serasa/s.pdf')]);
        $notice = ExtrajudicialNotice::create(['debt_id' => $debt->id, 'status' => 'sent', 'document_checklist' => [], 'notice_path' => $file('legal/notices/n.pdf')]);

        $this->urls = [
            'action_evidence' => route('collection-actions.evidence', $public),
            'internal_evidence' => route('collection-actions.evidence', $internal),
            'agreement_evidence' => route('agreements.evidence', $agreement),
            'external_evidence' => route('external-payments.evidence', $report),
            'invoice_csv' => route('commission-invoices.csv', $invoice),
            'invoice_pdf' => route('commission-invoices.pdf', $invoice),
            'statement_csv' => route('school-statements.csv', [$this->schoolB, '2026-10']),
            'statement_pdf' => route('school-statements.pdf', [$this->schoolB, '2026-10']),
            'serasa_evidence' => route('legal.serasa-evidence', $serasa),
            'notice_document' => route('legal.notice-document', $notice),
            'portal_debt' => route('portal.debts.show', $debt),
            'portal_invoice' => route('portal.invoices.show', $invoice),
        ];
    }

    private function debt(School $school): Debt
    {
        return Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
    }

    private function user(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => $role]));
        if ($school) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    /**
     * Assert which URLs the actor may open (2xx); every other one must be denied:
     * 403/404, or (web app areas) a redirect to the actor's own home.
     */
    private function assertAllowedExactly(?User $actor, array $allowed, string $who): void
    {
        foreach ($this->urls as $name => $url) {
            $this->app['auth']->forgetGuards();
            $response = $actor ? $this->actingAs($actor)->get($url) : $this->get($url);
            $status = $response->getStatusCode();

            if (in_array($name, $allowed, true)) {
                $this->assertTrue($status >= 200 && $status < 300, "{$who} should open {$name}, got {$status}");
            } elseif ($actor === null) {
                $this->assertTrue($status === 302 || $status === 401, "guest must be sent to login on {$name}, got {$status}");
            } elseif ($status === 302) {
                $this->assertContains($response->headers->get('Location'), [route('app.dashboard'), route('portal.dashboard')], "{$who} must be denied {$name}, redirected elsewhere");
            } else {
                $this->assertContains($status, [403, 404], "{$who} must be denied {$name}, got {$status}");
            }
        }
    }

    public function test_guests_never_get_school_data(): void
    {
        $this->assertAllowedExactly(null, [], 'guest');
    }

    public function test_other_school_user_is_denied_everything_even_with_forged_ids(): void
    {
        $this->assertAllowedExactly($this->user('school_viewer', $this->schoolA), [], 'school A viewer');
    }

    public function test_own_school_user_sees_only_school_facing_data(): void
    {
        // Never: internal notes, guardian acceptance evidence, finance queue evidence, legal documents.
        $this->assertAllowedExactly($this->user('school_viewer', $this->schoolB), [
            'action_evidence', 'invoice_csv', 'invoice_pdf', 'statement_csv', 'statement_pdf', 'portal_debt', 'portal_invoice',
        ], 'school B viewer');
    }

    public function test_operations_roles_get_only_their_own_area(): void
    {
        $this->assertAllowedExactly($this->user('collector'), ['action_evidence', 'internal_evidence', 'agreement_evidence'], 'collector');
        $this->assertAllowedExactly($this->user('finance'), [
            'action_evidence', 'internal_evidence', 'agreement_evidence', 'external_evidence', 'invoice_csv', 'invoice_pdf', 'statement_csv', 'statement_pdf',
        ], 'finance');
        $this->assertAllowedExactly($this->user('legal'), ['action_evidence', 'internal_evidence', 'agreement_evidence', 'serasa_evidence', 'notice_document'], 'legal');
    }

    public function test_private_files_have_no_public_route(): void
    {
        $this->assertFalse(Route::has('storage.local'), 'private disk root must not be served by storage/{path}');
        $this->assertFalse((bool) config('filesystems.disks.private.serve'));
        $this->assertFalse((bool) config('filesystems.disks.local.serve'));
        $this->assertSame(config('filesystems.disks.private.root'), config('filesystems.disks.local.root'));

        $this->actingAs($this->user('super_admin'));
        foreach (['collection-evidence/public.png', 'legal/serasa/s.pdf'] as $path) {
            $this->get("/storage/{$path}")->assertNotFound();
        }
    }

    public function test_every_upload_of_sensitive_files_targets_the_private_disk(): void
    {
        // Only school branding may go to the public disk.
        $allowedPublic = ['schools/logos', 'schools/favicons'];

        foreach ($this->phpFiles('Filament') as $file) {
            $code = file_get_contents($file->getPathname());
            preg_match_all('/FileUpload::make\(.*?(?=FileUpload::make\(|\n\s*\]\)|$)/s', $code, $uploads);

            foreach ($uploads[0] as $upload) {
                $directory = preg_match("/->directory\('([^']+)'\)/", $upload, $m) ? $m[1] : '(none)';
                if (in_array($directory, $allowedPublic, true)) {
                    continue;
                }
                $this->assertStringContainsString("->disk('private')", $upload, "Upload to '{$directory}' in {$file->getFilename()} must use the private disk");
            }
        }

        // Web app uploads (Livewire): every stored file names the private disk explicitly.
        foreach ($this->phpFiles('Livewire') as $file) {
            preg_match_all('/->(store|storeAs|storePublicly)\((.*?)\)/', file_get_contents($file->getPathname()), $calls, PREG_SET_ORDER);

            foreach ($calls as [$call, $method, $args]) {
                $this->assertNotSame('storePublicly', $method, "{$file->getFilename()} must not store publicly");
                $this->assertStringContainsString("'private'", $args, "{$call} in {$file->getFilename()} must use the private disk");
            }
        }
    }

    /** @return iterable<\SplFileInfo> */
    private function phpFiles(string $dir): iterable
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                yield $file;
            }
        }
    }
}
