<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Backup database portabel berbasis PDO (tidak bergantung exec/mysqldump yang sering diblokir di shared hosting).
 * Contoh penggunaan:
 *   php artisan app:backup-database
 *   php artisan app:backup-database --keep=30
 *   php artisan app:backup-database --master-only
 */
Artisan::command('app:backup-database {--keep=30 : Jumlah hari retensi arsip backup harian} {--master-only : Hanya cadangkan data master (users, companies, processes, box_types, items, boms)}', function () {
    $keepDays   = max(1, (int) $this->option('keep'));
    $masterOnly = (bool) $this->option('master-only');
    $connection = DB::connection();
    $driver     = $connection->getDriverName();
    $pdo        = $connection->getPdo();
    $dbName     = (string) $connection->getDatabaseName();

    if (!in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
        $this->error("Driver database '{$driver}' belum didukung untuk perintah backup ini.");
        return 1;
    }

    $backupDir = storage_path('app/backups');
    File::ensureDirectoryExists($backupDir);

    $useGzip  = function_exists('gzopen');
    $prefix   = $masterOnly ? 'drc_master_' : 'drc_backup_';
    $filename = $prefix . now()->format('Y-m-d_His') . ($useGzip ? '.sql.gz' : '.sql');
    $fullPath = $backupDir . DIRECTORY_SEPARATOR . $filename;

    $masterTables   = ['users', 'companies', 'processes', 'box_types', 'items', 'boms'];
    $skipDataTables = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];
    $isMySql        = in_array($driver, ['mysql', 'mariadb'], true);
    $quoteIdent     = fn (string $name): string => $isMySql
        ? '`' . str_replace('`', '``', $name) . '`'
        : '"' . str_replace('"', '""', $name) . '"';

    $handle = $useGzip ? @gzopen($fullPath, 'wb9') : @fopen($fullPath, 'wb');
    if ($handle === false) {
        $this->error("Gagal membuat file backup: {$fullPath}");
        return 1;
    }

    $write = function (string $content) use ($handle, $useGzip): void {
        if ($useGzip) {
            gzwrite($handle, $content);
        } else {
            fwrite($handle, $content);
        }
    };

    try {
        $write("-- DRC Stock Control Database Backup\n");
        $write('-- Mode: ' . ($masterOnly ? 'MASTER SNAPSHOT' : 'FULL BACKUP') . "\n");
        $write("-- Database: {$dbName} ({$driver})\n");
        $write('-- Waktu: ' . now()->format('Y-m-d H:i:s T') . "\n\n");

        if ($isMySql) {
            $write("SET NAMES utf8mb4;\n");
            $write("SET FOREIGN_KEY_CHECKS=0;\n\n");

            $rawTables = $connection->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            $allTables = array_map(fn ($row) => (string) array_values((array) $row)[0], $rawTables);
        } else {
            $write("PRAGMA foreign_keys=OFF;\n\n");

            $rawTables = $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
            $allTables = array_map(fn ($row) => (string) $row->name, $rawTables);
        }

        $tables = $masterOnly
            ? array_values(array_intersect($masterTables, $allTables))
            : $allTables;

        $totalRows = 0;

        foreach ($tables as $table) {
            $qTable = $quoteIdent($table);
            $write("-- --------------------------------------------------------\n");
            $write("-- Table: {$table}\n");
            $write("-- --------------------------------------------------------\n");
            $write("DROP TABLE IF EXISTS {$qTable};\n");

            if ($isMySql) {
                $createRow = $connection->selectOne("SHOW CREATE TABLE {$qTable}");
                $createSql = (string) (array_values((array) $createRow)[1] ?? '');
                $write($createSql . ";\n\n");
            } else {
                $createRow = $connection->selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
                if ($createRow && !empty($createRow->sql)) {
                    $write($createRow->sql . ";\n\n");
                }
            }

            if (!$masterOnly && in_array($table, $skipDataTables, true)) {
                continue;
            }

            $batch      = [];
            $colListSql = null;

            foreach ($connection->table($table)->cursor() as $record) {
                $rowArr = (array) $record;
                if ($colListSql === null) {
                    $colListSql = implode(', ', array_map($quoteIdent, array_keys($rowArr)));
                }

                $vals = [];
                foreach ($rowArr as $val) {
                    if ($val === null) {
                        $vals[] = 'NULL';
                    } elseif (is_bool($val)) {
                        $vals[] = $val ? '1' : '0';
                    } elseif (is_int($val) || is_float($val)) {
                        $vals[] = (string) $val;
                    } else {
                        $vals[] = $pdo->quote((string) $val);
                    }
                }

                $batch[] = '(' . implode(', ', $vals) . ')';
                $totalRows++;

                if (count($batch) >= 100) {
                    $write("INSERT INTO {$qTable} ({$colListSql}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }

            if (!empty($batch) && $colListSql !== null) {
                $write("INSERT INTO {$qTable} ({$colListSql}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }

            $write("\n");
        }

        $write($isMySql ? "SET FOREIGN_KEY_CHECKS=1;\n" : "PRAGMA foreign_keys=ON;\n");

        if ($useGzip) {
            gzclose($handle);
        } else {
            fclose($handle);
        }
        $handle = null;

        // Bersihkan arsip harian lama sesuai retensi (Snapshot Master `drc_master_*` tidak ikut terhapus otomatis)
        $deletedOld = 0;
        if (!$masterOnly) {
            $cutoffTs = now()->subDays($keepDays)->timestamp;
            foreach (File::glob($backupDir . DIRECTORY_SEPARATOR . 'drc_backup_*.sql*') as $oldFile) {
                if (realpath($oldFile) === realpath($fullPath)) {
                    continue;
                }
                if (@filemtime($oldFile) !== false && filemtime($oldFile) < $cutoffTs) {
                    @unlink($oldFile);
                    $deletedOld++;
                }
            }
        }

        $sizeKb = round((@filesize($fullPath) ?: 0) / 1024, 1);
        $this->info("Backup tersimpan: storage/app/backups/{$filename} ({$sizeKb} KB, " . count($tables) . " tabel, {$totalRows} baris).");
        if ($deletedOld > 0) {
            $this->info("Retensi aktif: {$deletedOld} arsip lama (> {$keepDays} hari) dibersihkan.");
        }

        return 0;
    } catch (\Throwable $e) {
        if ($handle !== null) {
            if ($useGzip) {
                @gzclose($handle);
            } else {
                @fclose($handle);
            }
        }
        @unlink($fullPath);

        Log::error('Gagal menjalankan backup database DRC Stock Control.', [
            'driver' => $driver,
            'error'  => $e->getMessage(),
        ]);

        $this->error('Backup gagal: ' . $e->getMessage());
        return 1;
    }
})->purpose('Cadangkan database DRC Stock Control ke storage/app/backups secara terkompresi');

// Jadwal pemeliharaan otomatis harian (membutuhkan Cron Job: * * * * * php artisan schedule:run)
Schedule::command('app:backup-database --keep=30')->dailyAt('02:00');
Schedule::command('auth:clear-resets')->dailyAt('02:30');