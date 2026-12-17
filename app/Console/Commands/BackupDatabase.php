<?php

namespace App\Console\Commands;

use App\Models\CommandRun;
use App\Services\EmergencyRosterExporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

#[Signature('backup:database')]
#[Description('Dump the database to the configured backup folder and prune old daily dumps.')]
class BackupDatabase extends Command
{
    private const ROSTER_MEMORY_LIMIT = '512M';

    private const COMPRESS_CHUNK_BYTES = 1024 * 1024;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $connection = config('database.connections.mariadb');

        $destination = config('backup.destination');
        $dailyDir = $destination.DIRECTORY_SEPARATOR.'daily';
        $monthlyDir = $destination.DIRECTORY_SEPARATOR.'monthly';

        // A folder this process can't create or write to (e.g. another
        // Windows account's OneDrive, when the web server runs as
        // LocalSystem) must fail with a reason, not crash the page that ran it.
        try {
            File::ensureDirectoryExists($dailyDir);
            File::ensureDirectoryExists($monthlyDir);
        } catch (Throwable $exception) {
            return $this->failWith("Can't create the backup folder {$dailyDir} as {$this->runningAs()}: {$exception->getMessage()}");
        }

        if (! is_writable($dailyDir)) {
            return $this->failWith("Can't write to the backup folder {$dailyDir} as {$this->runningAs()}.");
        }

        $today = now();
        $prefix = config('backup.prefix');
        $dailyPath = $dailyDir.DIRECTORY_SEPARATOR."{$prefix}-{$today->toDateString()}.sql.gz";
        // Both written under other names first: mysqldump's plain SQL, then
        // its compressed copy, renamed into place only once complete. A dump
        // that fails or is cut off part-way never leaves a truncated file
        // that looks like a good backup (or replaces one from earlier today).
        $sqlPath = $dailyPath.'.partial.sql';
        $partialPath = $dailyPath.'.partial';

        // mysqldump writes straight to disk (--result-file) and the file is
        // compressed a piece at a time, so PHP never holds the dump in memory.
        // Reading mysqldump's output instead held all of it (and on Windows,
        // where the process's output is read in whatever size it arrives,
        // even streaming it could take tens of MB at once).
        try {
            $result = Process::env(['MYSQL_PWD' => $connection['password']])
                ->timeout(300)
                ->run([
                    config('backup.mysqldump_path'),
                    '--host='.$connection['host'],
                    '--port='.$connection['port'],
                    '--user='.$connection['username'],
                    '--single-transaction',
                    '--routines',
                    '--triggers',
                    '--result-file='.$sqlPath,
                    $connection['database'],
                ]);
        } catch (Throwable $exception) {
            File::delete($sqlPath);

            return $this->failWith('mysqldump failed: '.$exception->getMessage());
        }

        if ($result->failed()) {
            File::delete($sqlPath);
            $this->error('mysqldump failed: '.$result->errorOutput());
            CommandRun::recordFailure('backup:database', $result->errorOutput());

            return self::FAILURE;
        }

        try {
            $this->compress($sqlPath, $partialPath);
            File::move($partialPath, $dailyPath);

            $this->info("Wrote {$dailyPath}");

            if ($today->isLastOfMonth()) {
                $monthlyPath = $monthlyDir.DIRECTORY_SEPARATOR."{$prefix}-{$today->format('Y-m')}-monthly.sql.gz";
                File::copy($dailyPath, $monthlyPath);
                $this->info("Wrote {$monthlyPath}");
            }
        } catch (Throwable $exception) {
            File::delete([$sqlPath, $partialPath]);

            return $this->failWith("Can't write the backup into {$destination} as {$this->runningAs()}: {$exception->getMessage()}");
        }

        $cutoff = $today->clone()->subDays(config('backup.retention_days'));

        foreach (File::files($dailyDir) as $file) {
            if ($file->getMTime() < $cutoff->timestamp) {
                File::delete($file->getPathname());
                $this->info("Pruned {$file->getFilename()}");
            }
        }

        // Recorded before the roster: the backup is on disk, and running out
        // of memory there (a fatal error no catch can stop) must never mark
        // a good backup failed.
        CommandRun::recordSuccess('backup:database');

        $this->writeEmergencyRoster();

        return self::SUCCESS;
    }

    /**
     * Gzips the plain dump into $to a megabyte at a time, then deletes the
     * plain file.
     */
    private function compress(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'w9');

        if ($in === false || $out === false) {
            throw new RuntimeException("can't open {$from} or {$to}");
        }

        try {
            while (! feof($in)) {
                gzwrite($out, (string) fread($in, self::COMPRESS_CHUNK_BYTES));
            }
        } finally {
            fclose($in);
            gzclose($out);
        }

        File::delete($from);
    }

    /**
     * The door's fallback
 for a night the system is down (see
     * EmergencyRosterExporter), written here so it needs no timer of its
     * own. Opt-in, and never a reason to call the backup itself failed.
     */
    private function writeEmergencyRoster(): void
    {
        if (! config('backup.emergency_roster')) {
            return;
        }

        // Every member at once in one sheet: more than PHP's default 128 MB
        // on a club of a few thousand. Never lowers a higher limit.
        $limit = ini_get('memory_limit');
        if ($limit !== '-1' && ini_parse_quantity($limit) < ini_parse_quantity(self::ROSTER_MEMORY_LIMIT)) {
            ini_set('memory_limit', self::ROSTER_MEMORY_LIMIT);
        }

        try {
            $count = app(EmergencyRosterExporter::class)->write();
            $this->info("Wrote the emergency roster ({$count} members) to ".EmergencyRosterExporter::path());
        } catch (Throwable $exception) {
            $this->warn("The backup is fine, but the emergency roster wasn't written: {$exception->getMessage()}");
        }
    }

    /**
     * Reports a failure the way a mysqldump error already is: on the console
     * (and so in the Technical page's "Backup failed" notification) and on
     * the Scheduled Jobs panel.
     */
    private function failWith(string $message): int
    {
        $this->error($message);
        CommandRun::recordFailure('backup:database', $message);

        return self::FAILURE;
    }

    /**
     * The OS account this process runs as -- on a Windows box, typically the
     * Scheduled Task's account for the nightly run but LocalSystem (shown as
     * MACHINE$) when the Technical page runs it inside the web server, which
     * is usually why one works and the other doesn't.
     */
    private function runningAs(): string
    {
        $account = getenv('USERNAME') ?: (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null);

        return $account ? "account {$account}" : 'this account';
    }
}
