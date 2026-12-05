<?php

namespace Laalaalaee\DatabaseTools\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Laalaalaee\DatabaseTools\Models\DatabaseBackupSchedule;
use Laalaalaee\DatabaseTools\Services\DatabaseBackupService;
use Throwable;

class RunAutomaticBackupsCommand extends Command
{
    protected $signature = 'database-tools:auto-backups';

    protected $description = 'Create the automatic database backups that are due.';

    public function handle(DatabaseBackupService $service): int
    {
        if (!config('database-tools.auto_backups', true) || !Schema::hasTable('database_backup_schedules')) {
            return self::SUCCESS;
        }

        $due = DatabaseBackupSchedule::query()
            ->with('database.server', 'database.host')
            ->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')
            ->get();

        foreach ($due as $schedule) {
            $database = $schedule->database;

            // Move on first, so a failing database is retried at its next slot instead of every few minutes.
            $schedule->next_run_at = $schedule->nextRunAfterNow();

            if (!$database || $database->server?->isSuspended()) {
                $schedule->save();

                continue;
            }

            try {
                $service->createBackup($database, automatic: true);
                $schedule->last_status = 'completed';
                $this->info("Backed up {$database->database}.");
            } catch (Throwable $exception) {
                $schedule->last_status = 'failed';
                report($exception);
                $this->error("Backup of {$database->database} failed.");
            }

            $schedule->last_run_at = now();
            $schedule->save();
        }

        return self::SUCCESS;
    }
}
