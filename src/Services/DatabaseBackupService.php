<?php

namespace Laalaalaee\DatabaseTools\Services;

use App\Models\Database;
use App\Models\DatabaseHost;
use App\Models\User;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laalaalaee\DatabaseTools\Exceptions\DatabaseToolsException;
use Laalaalaee\DatabaseTools\Models\DatabaseBackup;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class DatabaseBackupService
{
    /** Where client tools usually live, for PHP-FPM setups that run without a PATH. */
    private const EXTRA_BIN_DIRS = ['/usr/local/bin', '/usr/bin', '/bin', '/usr/local/mysql/bin'];

    public function createBackup(Database $database, ?User $user = null, bool $automatic = false): DatabaseBackup
    {
        $binary = $this->binary('mysqldump_binary', ['mariadb-dump', 'mysqldump']);

        $tempDirectory = (new TemporaryDirectory())->create();
        $timestamp = now()->format('Ymd_His');
        $name = sprintf('%s-%s', $database->database, $timestamp);
        $fileName = Str::slug($name . '-' . Str::random(6)) . '.sql';
        $dumpPath = $tempDirectory->path($fileName);
        $disk = (string) config('database-tools.disk', 'local');
        $path = $this->buildStoragePath($database, $fileName);

        $backup = DatabaseBackup::query()->create([
            'database_id' => $database->id,
            'server_id' => $database->server_id,
            'created_by' => $user?->id,
            'automatic' => $automatic,
            'name' => $name,
            'file_name' => $fileName,
            'disk' => $disk,
            'path' => $path,
            'status' => 'running',
        ]);

        try {
            $timeout = (int) config('database-tools.backup_timeout', 300);
            $command = [
                $binary,
                '--defaults-extra-file=' . $this->writeCredentials($tempDirectory, $database->host),
                '--databases',
                $database->database,
                '--single-transaction',
                '--quick',
                '--routines',
                '--events',
                '--result-file=' . $dumpPath,
            ];

            try {
                $result = Process::timeout($timeout)->run($command);
            } catch (ProcessTimedOutException $exception) {
                throw new DatabaseToolsException("The backup took longer than {$timeout} seconds and was stopped.", previous: $exception);
            }

            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()) ?: 'Database dump failed.');
            }

            $stream = fopen($dumpPath, 'rb');
            if (!$stream) {
                throw new RuntimeException('Backup file could not be read.');
            }

            try {
                if (!Storage::disk($disk)->put($path, $stream)) {
                    throw new RuntimeException("Backup file could not be stored on the \"{$disk}\" disk.");
                }
            } finally {
                fclose($stream);
            }

            $backup->update([
                'bytes' => filesize($dumpPath) ?: 0,
                'checksum' => hash_file('sha256', $dumpPath) ?: null,
                'status' => 'completed',
                'error' => null,
            ]);

            $this->pruneOldBackups($database, $automatic);

            return $backup;
        } catch (Throwable $exception) {
            // Only admins can read this column, so the full details are kept here and in the log.
            $backup->update([
                'status' => 'failed',
                'error' => Str::limit($exception->getMessage(), 2000),
            ]);

            throw $exception;
        } finally {
            $tempDirectory->delete();
        }
    }

    public function restoreBackup(DatabaseBackup $backup): void
    {
        $binary = $this->binary('mysql_binary', ['mariadb', 'mysql']);
        $database = $backup->database;

        $tempDirectory = (new TemporaryDirectory())->create();
        $restorePath = $tempDirectory->path($backup->file_name);

        try {
            $stream = Storage::disk($backup->disk)->readStream($backup->path);
            if (!$stream) {
                throw new DatabaseToolsException('The backup file is missing. Please create a new backup.');
            }

            $output = fopen($restorePath, 'wb');
            stream_copy_to_stream($stream, $output);
            fclose($output);
            fclose($stream);

            $timeout = (int) config('database-tools.restore_timeout', 300);
            $command = [
                $binary,
                '--defaults-extra-file=' . $this->writeCredentials($tempDirectory, $database->host),
                // Skip any statement that targets another database.
                '--one-database',
                $database->database,
            ];

            $input = fopen($restorePath, 'rb');
            if (!$input) {
                throw new RuntimeException('Backup file could not be read.');
            }

            try {
                $result = Process::timeout($timeout)->input($input)->run($command);
            } catch (ProcessTimedOutException $exception) {
                throw new DatabaseToolsException("The restore took longer than {$timeout} seconds and was stopped. The database may be only partly restored.", previous: $exception);
            } finally {
                fclose($input);
            }

            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()) ?: 'Database restore failed.');
            }
        } finally {
            $tempDirectory->delete();
        }
    }

    public function deleteBackup(DatabaseBackup $backup): void
    {
        Storage::disk($backup->disk)->delete($backup->path);
        $backup->delete();
    }

    public function getBackupForDatabase(Database $database, int|string $backupId): DatabaseBackup
    {
        return DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->whereKey($backupId)
            ->firstOrFail();
    }

    public function getCompletedBackupForDatabase(Database $database, int|string $backupId): DatabaseBackup
    {
        return DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->where('status', 'completed')
            ->whereKey($backupId)
            ->firstOrFail();
    }

    public function getDownloadUrl(DatabaseBackup $backup): string
    {
        $disk = Storage::disk($backup->disk);

        if (method_exists($disk, 'temporaryUrl')) {
            try {
                return $disk->temporaryUrl($backup->path, now()->addMinutes(10));
            } catch (Throwable) {
                //
            }
        }

        return route('database-tools.backups.download', [
            'server' => $backup->server->uuid_short,
            'database' => $backup->database_id,
            'backup' => $backup->id,
        ]);
    }

    /**
     * The configured binary, or the first one found: MariaDB's own names first,
     * because MariaDB 11 warns that the mysql* names will be removed.
     *
     * @param  string[]  $candidates
     */
    private function binary(string $configKey, array $candidates): string
    {
        $configured = config("database-tools.{$configKey}");
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $finder = new ExecutableFinder();
        foreach ($candidates as $candidate) {
            if ($path = $finder->find($candidate, null, self::EXTRA_BIN_DIRS)) {
                return $path;
            }
        }

        throw new DatabaseToolsException('Database backups are not available yet: the panel server has no MySQL or MariaDB client tools installed. Please contact a panel admin.');
    }

    /**
     * Write the host login to a private option file, so the password never shows up
     * in the process list or the process environment. Works for MySQL and MariaDB clients.
     */
    private function writeCredentials(TemporaryDirectory $directory, DatabaseHost $host): string
    {
        $quote = fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';

        $contents = implode("\n", [
            '[client]',
            'user=' . $quote((string) $host->username),
            'password=' . $quote((string) $host->password),
            'host=' . $quote((string) $host->host),
            'port=' . (int) $host->port,
            '',
            // MariaDB 11.4+ clients otherwise refuse servers without TLS once a password is set.
            // MySQL clients never read this group.
            '[client-mariadb]',
            'disable-ssl-verify-server-cert',
            '',
        ]);

        $path = $directory->path('client.cnf');
        touch($path);
        chmod($path, 0600);

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Could not write the temporary database login file.');
        }

        return $path;
    }

    private function buildStoragePath(Database $database, string $fileName): string
    {
        $base = trim((string) config('database-tools.path', 'database-backups'), '/');

        return sprintf('%s/server-%d/%s/%s', $base, $database->server_id, $database->database, $fileName);
    }

    /** Manual and automatic backups have their own limit, so automatic ones never push out a manual one. */
    private function pruneOldBackups(Database $database, bool $automatic): void
    {
        $limit = (int) config($automatic ? 'database-tools.auto_keep' : 'database-tools.retention', 0);
        if ($limit <= 0) {
            return;
        }

        $backups = DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->where('automatic', $automatic)
            ->orderByDesc('created_at')
            ->skip($limit)
            ->take(PHP_INT_MAX)
            ->get();

        foreach ($backups as $backup) {
            $this->deleteBackup($backup);
        }
    }
}
