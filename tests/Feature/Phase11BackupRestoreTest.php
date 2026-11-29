<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup + restore dry-run. DatabaseMigrations (not RefreshDatabase):
 * VACUUM INTO cannot run inside the per-test transaction.
 */
class Phase11BackupRestoreTest extends TestCase
{
    use DatabaseMigrations;

    private string $target;

    private string $privateRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->target = sys_get_temp_dir().'/bomtrato-backup-test-'.uniqid();
        $this->privateRoot = sys_get_temp_dir().'/bomtrato-private-test-'.uniqid();
        config(['filesystems.disks.private.root' => $this->privateRoot]);

        File::ensureDirectoryExists("{$this->privateRoot}/collection-evidence");
        File::ensureDirectoryExists("{$this->privateRoot}/livewire-tmp");
        File::put("{$this->privateRoot}/collection-evidence/a.pdf", 'evidência A');
        File::put("{$this->privateRoot}/livewire-tmp/upload.tmp", 'temporário');

        School::factory()->count(2)->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->target);
        File::deleteDirectory($this->privateRoot);
        parent::tearDown();
    }

    private function backupDir(): string
    {
        $this->artisan('bomtrato:backup', ['--path' => $this->target])->assertSuccessful();

        return collect(File::directories($this->target))->sort()->last();
    }

    public function test_backup_restores_cleanly_with_matching_rows_and_files(): void
    {
        $dir = $this->backupDir();
        $manifest = json_decode(File::get("{$dir}/manifest.json"), true);

        $this->assertSame(2, $manifest['database']['tables']['schools']);
        $this->assertSame(1, $manifest['private_files']['count'], 'livewire-tmp must be skipped');

        $this->artisan('bomtrato:backup-verify', ['path' => $dir])
            ->expectsOutputToContain('restauração viável')
            ->assertSuccessful();

        // The snapshot is independent of the live database.
        School::factory()->create();
        $this->artisan('bomtrato:backup-verify', ['path' => $dir])->assertSuccessful();
    }

    public function test_tampered_or_incomplete_backups_are_rejected(): void
    {
        $dir = $this->backupDir();

        // Bit rot / tampering in the database copy.
        File::append("{$dir}/database.sqlite", 'x');
        $this->artisan('bomtrato:backup-verify', ['path' => $dir])->expectsOutputToContain('checksum do banco')->assertFailed();

        // A private file missing from the archive.
        $dir = $this->backupDir();
        $zip = new ZipArchive;
        $zip->open("{$dir}/private-files.zip");
        $zip->deleteName('collection-evidence/a.pdf');
        $zip->addFromString('.empty', '');
        $zip->close();
        $manifest = json_decode(File::get("{$dir}/manifest.json"), true);
        $manifest['private_files']['sha256'] = hash_file('sha256', "{$dir}/private-files.zip");
        File::put("{$dir}/manifest.json", json_encode($manifest));

        $this->artisan('bomtrato:backup-verify', ['path' => $dir])->expectsOutputToContain('arquivos privados')->assertFailed();
    }
}
