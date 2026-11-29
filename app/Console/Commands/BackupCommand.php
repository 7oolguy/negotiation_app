<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Snapshot of the database and the private disk (evidence, contracts, legal
 * documents) into storage/app/backups/{timestamp}, with a manifest of
 * checksums and row counts that `bomtrato:backup-verify` checks.
 *
 * SQLite only: `VACUUM INTO` gives a consistent copy while the app runs.
 * The production database is not chosen yet; for it, use its native tool
 * (e.g. pg_dump) and keep this command for the private files.
 */
class BackupCommand extends Command
{
    protected $signature = 'bomtrato:backup {--path= : Target directory (default storage/app/backups)}';

    protected $description = 'Gera backup do banco SQLite e do disco privado, com manifesto para verificação';

    /** Livewire upload temp files are not records. */
    private const SKIP_DIRS = ['livewire-tmp'];

    public function handle(): int
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite') {
            $this->error("Banco '{$connection->getDriverName()}': use a ferramenta nativa (ex.: pg_dump). Este comando cobre apenas SQLite.");

            return self::FAILURE;
        }

        $base = rtrim($this->option('path') ?: storage_path('app/backups'), '/').'/'.now()->format('Ymd-His-v');
        // Never reuse a directory: VACUUM INTO refuses to overwrite and a mixed backup is worse than none.
        for ($dir = $base, $n = 2; File::exists($dir); $n++) {
            $dir = "{$base}-{$n}";
        }
        File::ensureDirectoryExists($dir, 0700);

        $dbPath = "{$dir}/database.sqlite";
        $connection->statement('VACUUM INTO ?', [$dbPath]);

        $filesPath = "{$dir}/private-files.zip";
        $fileCount = $this->zipPrivateDisk($filesPath);

        $manifest = [
            'created_at' => now()->toIso8601String(),
            'app_version' => trim((string) @shell_exec('git rev-parse --short HEAD 2>/dev/null')) ?: null,
            'database' => ['file' => 'database.sqlite', 'sha256' => hash_file('sha256', $dbPath), 'tables' => self::rowCounts($dbPath)],
            'private_files' => ['file' => 'private-files.zip', 'sha256' => hash_file('sha256', $filesPath), 'count' => $fileCount],
        ];
        File::put("{$dir}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->info("Backup criado em {$dir}");
        $this->line(sprintf('Tabelas: %d · Arquivos privados: %d', count($manifest['database']['tables']), $fileCount));

        return self::SUCCESS;
    }

    private function zipPrivateDisk(string $target): int
    {
        $root = rtrim((string) config('filesystems.disks.private.root'), '/');
        $zip = new ZipArchive;
        $zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $count = 0;

        if (is_dir($root)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if ($file->isDir() || in_array(explode('/', $relative)[0], self::SKIP_DIRS, true)) {
                    continue;
                }
                $zip->addFile($file->getPathname(), $relative);
                $count++;
            }
        }

        // An empty archive is not written by ZipArchive; keep a marker so the file always exists.
        if ($count === 0) {
            $zip->addFromString('.empty', '');
        }
        $zip->close();

        return $count;
    }

    /** Row count per table of a SQLite file, opened on its own connection. @return array<string, int> */
    public static function rowCounts(string $sqlitePath): array
    {
        $pdo = new \PDO('sqlite:'.$sqlitePath, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $tables = $pdo->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name")->fetchAll(\PDO::FETCH_COLUMN);

        return collect($tables)->mapWithKeys(fn (string $t): array => [$t => (int) $pdo->query('select count(*) from "'.str_replace('"', '""', $t).'"')->fetchColumn()])->all();
    }
}
