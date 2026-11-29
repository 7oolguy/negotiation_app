<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Restore dry-run: proves a backup can be restored without touching the live
 * database. Checks checksums, SQLite integrity, row counts against the
 * manifest, that the backup schema matches this code's migrations, and that
 * every private file can be read back from the archive.
 */
class BackupVerifyCommand extends Command
{
    protected $signature = 'bomtrato:backup-verify {path : Backup directory created by bomtrato:backup}';

    protected $description = 'Verifica (dry-run de restauração) um backup gerado por bomtrato:backup';

    /** @var list<string> */
    private array $failures = [];

    public function handle(): int
    {
        $dir = rtrim($this->argument('path'), '/');
        $manifestPath = "{$dir}/manifest.json";

        if (! File::exists($manifestPath)) {
            $this->error("Manifesto não encontrado em {$dir}.");

            return self::FAILURE;
        }

        $manifest = json_decode(File::get($manifestPath), true);
        $dbPath = "{$dir}/{$manifest['database']['file']}";
        $zipPath = "{$dir}/{$manifest['private_files']['file']}";

        $this->check(File::exists($dbPath) && hash_file('sha256', $dbPath) === $manifest['database']['sha256'], 'checksum do banco');
        $this->check(File::exists($zipPath) && hash_file('sha256', $zipPath) === $manifest['private_files']['sha256'], 'checksum dos arquivos');

        if (File::exists($dbPath)) {
            // Work on a scratch copy: verifying must never modify the backup itself.
            $scratch = tempnam(sys_get_temp_dir(), 'bomtrato-restore-');
            File::copy($dbPath, $scratch);

            $pdo = new \PDO('sqlite:'.$scratch, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $this->check($pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'integridade SQLite');
            $this->check(BackupCommand::rowCounts($scratch) === $manifest['database']['tables'], 'contagem de linhas por tabela');

            $applied = $pdo->query('select migration from migrations order by migration')->fetchAll(\PDO::FETCH_COLUMN);
            $expected = collect(File::files(database_path('migrations')))->map(fn ($f) => $f->getFilenameWithoutExtension())->sort()->values()->all();
            $missing = array_diff($expected, $applied);
            $this->check($missing === [], 'esquema compatível com o código'.($missing ? ' (faltam: '.implode(', ', $missing).')' : ''));

            unset($pdo);
            @unlink($scratch);
        }

        if (File::exists($zipPath)) {
            $zip = new ZipArchive;
            $opened = $zip->open($zipPath, ZipArchive::RDONLY) === true;
            $readable = $opened;
            $files = 0;
            for ($i = 0; $opened && $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === '.empty') {
                    continue;
                }
                $files++;
                $readable = $readable && $zip->getFromIndex($i) !== false;
            }
            $opened && $zip->close();
            $this->check($readable && $files === $manifest['private_files']['count'], "arquivos privados legíveis ({$files})");
        }

        if ($this->failures !== []) {
            $this->error('Backup NÃO restaurável: '.implode('; ', $this->failures));

            return self::FAILURE;
        }

        $this->info('Backup verificado: restauração viável.');

        return self::SUCCESS;
    }

    private function check(bool $ok, string $label): void
    {
        $this->line(($ok ? '  ok    ' : '  FALHA ').$label);
        if (! $ok) {
            $this->failures[] = $label;
        }
    }
}
