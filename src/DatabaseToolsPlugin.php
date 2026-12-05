<?php

namespace Laalaalaee\DatabaseTools;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Filament\Components\Tables\Columns\BytesColumn;
use App\Filament\Components\Tables\Columns\DateTimeColumn;
use App\Filament\Server\Resources\Databases\DatabaseResource;
use App\Models\Database;
use App\Services\Databases\DatabaseManagementService;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Schema;
use Laalaalaee\DatabaseTools\Exceptions\DatabaseToolsException;
use Laalaalaee\DatabaseTools\Models\DatabaseBackup;
use Laalaalaee\DatabaseTools\Models\DatabaseBackupSchedule;
use Laalaalaee\DatabaseTools\Services\DatabaseBackupService;
use Laalaalaee\DatabaseTools\Services\DatabaseSizeService;
use Throwable;

class DatabaseToolsPlugin implements Plugin
{
    public function getId(): string
    {
        return 'database-tools';
    }

    public function register(Panel $panel): void
    {
        DatabaseResource::modifyTable(function (Table $table) {
            return $table
                ->columns([
                    TextColumn::make('host')
                        ->label(trans('server/database.host'))
                        ->state(fn (Database $database) => $database->address())
                        ->badge(),
                    TextColumn::make('database')
                        ->label(trans('server/database.database')),
                    BytesColumn::make('size')
                        ->label('Size')
                        ->state(fn (Database $database, DatabaseSizeService $service) => $service->getSize($database)),
                    TextColumn::make('username')
                        ->label(trans('server/database.username')),
                    TextColumn::make('remote')
                        ->label(trans('server/database.remote')),
                    DateTimeColumn::make('created_at')
                        ->label(trans('server/database.created_at'))
                        ->sortable(),
                ])
                ->recordActions([
                    ActionGroup::make([
                        Action::make('database_backup')
                            // Pelican turns actions into icon buttons when "button style" is on; keep these as menu items.
                            ->grouped()
                            ->label('Create Backup')
                            ->icon(TablerIcon::DatabaseExport)
                            ->color('primary')
                            ->authorize(fn (Database $database) => user()?->can(SubuserPermission::DatabaseRead, $database->server))
                            ->action(function (Database $database, DatabaseBackupService $service) {
                                if (self::notInstalled()) {
                                    return;
                                }

                                try {
                                    $service->createBackup($database, user());

                                    Notification::make()
                                        ->title('Backup created')
                                        ->success()
                                        ->send();
                                } catch (Throwable $exception) {
                                    self::notifyFailure('Backup failed', $exception);
                                }
                            }),
                        Action::make('database_backup_schedule')
                            ->grouped()
                            ->label('Automatic Backups')
                            ->icon(TablerIcon::CalendarRepeat)
                            ->color('primary')
                            ->authorize(fn (Database $database) => user()?->can(SubuserPermission::DatabaseUpdate, $database->server))
                            ->modalHeading('Automatic Backups')
                            ->modalDescription(fn (Database $database) => self::scheduleSummary($database))
                            ->modalSubmitActionLabel('Save')
                            ->modalWidth(Width::Large)
                            ->fillForm(fn (Database $database) => [
                                'frequency' => self::scheduleFor($database)?->frequency ?? 'off',
                            ])
                            ->schema([
                                Select::make('frequency')
                                    ->label('Back up this database')
                                    ->options(DatabaseBackupSchedule::LABELS)
                                    ->helperText(fn () => sprintf(
                                        'Keeps the newest %d automatic backups. Manual backups are not affected.',
                                        (int) config('database-tools.auto_keep', 7),
                                    ))
                                    ->selectablePlaceholder(false)
                                    ->required(),
                            ])
                            ->action(function (array $data, Database $database) {
                                if (self::notInstalled()) {
                                    return;
                                }

                                $frequency = (string) $data['frequency'];
                                if (!isset(DatabaseBackupSchedule::FREQUENCIES[$frequency])) {
                                    DatabaseBackupSchedule::query()->where('database_id', $database->id)->delete();

                                    Notification::make()
                                        ->title('Automatic backups turned off')
                                        ->success()
                                        ->send();

                                    return;
                                }

                                $schedule = DatabaseBackupSchedule::query()->firstOrNew(['database_id' => $database->id]);
                                if ($schedule->frequency !== $frequency || !$schedule->next_run_at) {
                                    // The first backup runs on the scheduler's next pass, then repeats from there.
                                    $schedule->next_run_at = now();
                                }
                                $schedule->frequency = $frequency;
                                $schedule->save();

                                Notification::make()
                                    ->title('Automatic backups on')
                                    ->body(DatabaseBackupSchedule::LABELS[$frequency] . '. The first one runs within a few minutes.')
                                    ->success()
                                    ->send();
                            })
                            ->visible(fn () => self::autoBackupsAvailable()),
                        Action::make('database_backup_download')
                            ->grouped()
                            ->label('Download Backup')
                            ->icon(TablerIcon::Download)
                            ->color('primary')
                            ->authorize(fn (Database $database) => user()?->can(SubuserPermission::DatabaseRead, $database->server))
                            ->schema([
                                Select::make('backup_id')
                                    ->label('Backup')
                                    ->options(fn (Database $database) => self::completedBackupOptions($database))
                                    ->required(),
                            ])
                            ->action(function (array $data, Database $database, DatabaseBackupService $service) {
                                if (self::notInstalled()) {
                                    return;
                                }

                                $backup = $service->getCompletedBackupForDatabase($database, $data['backup_id']);

                                return redirect()->to($service->getDownloadUrl($backup));
                            })
                            ->visible(fn (Database $database) => self::hasCompletedBackups($database)),
                        Action::make('database_backup_restore')
                            ->grouped()
                            ->label('Restore Backup')
                            ->icon(TablerIcon::DatabaseImport)
                            ->color('warning')
                            ->requiresConfirmation()
                            ->modalDescription('The current data in this database is replaced with the backup you pick.')
                            ->authorize(fn (Database $database) => user()?->can(SubuserPermission::DatabaseUpdate, $database->server))
                            ->schema([
                                Select::make('backup_id')
                                    ->label('Backup')
                                    ->options(fn (Database $database) => self::completedBackupOptions($database))
                                    ->required(),
                            ])
                            ->action(function (array $data, Database $database, DatabaseBackupService $service) {
                                if (self::notInstalled()) {
                                    return;
                                }

                                $backup = $service->getCompletedBackupForDatabase($database, $data['backup_id']);

                                try {
                                    $service->restoreBackup($backup);

                                    Notification::make()
                                        ->title('Database restored')
                                        ->success()
                                        ->send();
                                } catch (Throwable $exception) {
                                    self::notifyFailure('Restore failed', $exception);
                                }
                            })
                            ->visible(fn (Database $database) => self::hasCompletedBackups($database)),
                        Action::make('database_backup_delete')
                            ->grouped()
                            ->label('Delete Backup')
                            ->icon(TablerIcon::Trash)
                            ->color('danger')
                            ->requiresConfirmation()
                            ->authorize(fn (Database $database) => user()?->can(SubuserPermission::DatabaseDelete, $database->server))
                            ->schema([
                                Select::make('backup_id')
                                    ->label('Backup')
                                    ->options(fn (Database $database) => self::allBackupOptions($database))
                                    ->required(),
                            ])
                            ->action(function (array $data, Database $database, DatabaseBackupService $service) {
                                if (self::notInstalled()) {
                                    return;
                                }

                                $backup = $service->getBackupForDatabase($database, $data['backup_id']);

                                $service->deleteBackup($backup);

                                Notification::make()
                                    ->title('Backup deleted')
                                    ->success()
                                    ->send();
                            })
                            ->visible(fn (Database $database) => self::databaseBackupsTableExists()
                                && DatabaseBackup::query()->where('database_id', $database->id)->exists()),
                    ]),
                    ViewAction::make()
                        ->modalHeading(fn (Database $database) => trans('server/database.viewing', ['database' => $database->database])),
                    DeleteAction::make()
                        ->successNotificationTitle(null)
                        ->using(function (Database $database, DatabaseManagementService $service) {
                            try {
                                $service->delete($database);

                                Notification::make()
                                    ->title(trans('server/database.delete_notification', ['database' => $database->database]))
                                    ->success()
                                    ->send();
                            } catch (Exception $exception) {
                                Notification::make()
                                    ->title(trans('server/database.delete_notification_fail', ['database' => $database->database]))
                                    ->danger()
                                    ->send();

                                report($exception);
                            }
                        }),
                ])
                ->poll('15s');
        });
    }

    public function boot(Panel $panel): void
    {
        //
    }

    /** @return array<int, string> */
    private static function completedBackupOptions(Database $database): array
    {
        if (!self::databaseBackupsTableExists()) {
            return [];
        }

        return DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->get()
            ->mapWithKeys(fn (DatabaseBackup $backup) => [$backup->id => $backup->label()])
            ->all();
    }

    /** @return array<int, string> */
    private static function allBackupOptions(Database $database): array
    {
        if (!self::databaseBackupsTableExists()) {
            return [];
        }

        return DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->orderByDesc('created_at')
            ->get()
            ->mapWithKeys(fn (DatabaseBackup $backup) => [$backup->id => $backup->label()])
            ->all();
    }

    private static function hasCompletedBackups(Database $database): bool
    {
        if (!self::databaseBackupsTableExists()) {
            return false;
        }

        return DatabaseBackup::query()
            ->where('database_id', $database->id)
            ->where('status', 'completed')
            ->exists();
    }

    private static function autoBackupsAvailable(): bool
    {
        return config('database-tools.auto_backups', true)
            && self::databaseBackupsTableExists()
            && Schema::hasTable('database_backup_schedules');
    }

    private static function scheduleFor(Database $database): ?DatabaseBackupSchedule
    {
        return DatabaseBackupSchedule::query()->where('database_id', $database->id)->first();
    }

    private static function scheduleSummary(Database $database): string
    {
        $schedule = self::scheduleFor($database);
        if (!$schedule) {
            return 'Back up this database on a schedule.';
        }

        $timezone = user()?->timezone ?: config('app.timezone');
        $format = fn ($time) => $time->copy()->timezone($timezone)->format('Y-m-d H:i');
        $parts = [];

        if ($schedule->last_run_at) {
            $parts[] = 'Last backup: ' . $format($schedule->last_run_at) . ($schedule->last_status === 'failed' ? ' (failed)' : '');
        }

        if ($schedule->next_run_at) {
            $parts[] = match (true) {
                $schedule->next_run_at->isFuture() => 'Next: ' . $format($schedule->next_run_at),
                $schedule->next_run_at->lt(now()->subMinutes(15)) => 'Next: waiting. The panel\'s task scheduler may not be running.',
                default => 'Next: within a few minutes',
            };
        }

        return implode(' · ', $parts);
    }

    private static function notInstalled(): bool
    {
        if (self::databaseBackupsTableExists()) {
            return false;
        }

        Notification::make()
            ->title('Database backups are not set up yet')
            ->body('Please contact a panel admin.')
            ->danger()
            ->send();

        return true;
    }

    /** Show a safe message: raw client errors contain the database host's admin user and address. */
    private static function notifyFailure(string $title, Throwable $exception): void
    {
        if ($exception instanceof DatabaseToolsException) {
            $body = $exception->getMessage();
        } else {
            $body = 'Something went wrong. A panel admin can find the details in the panel log.';
            report($exception);
        }

        Notification::make()
            ->title($title)
            ->body($body)
            ->danger()
            ->send();
    }

    private static ?bool $databaseBackupsTableExistsCache = null;

    private static function databaseBackupsTableExists(): bool
    {
        if (self::$databaseBackupsTableExistsCache === null) {
            self::$databaseBackupsTableExistsCache = Schema::hasTable('database_backups');
        }

        return self::$databaseBackupsTableExistsCache;
    }
}
