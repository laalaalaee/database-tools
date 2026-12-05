<?php

namespace Laalaalaee\DatabaseTools\Models;

use App\Models\Database;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $frequency
 * @property ?CarbonInterface $next_run_at
 * @property ?CarbonInterface $last_run_at
 * @property ?string $last_status
 */
class DatabaseBackupSchedule extends Model
{
    /** Frequency => hours between backups. */
    public const FREQUENCIES = [
        '6h' => 6,
        'daily' => 24,
        'weekly' => 168,
    ];

    public const LABELS = [
        'off' => 'Off',
        '6h' => 'Every 6 hours',
        'daily' => 'Every day',
        'weekly' => 'Every week',
    ];

    protected $fillable = [
        'database_id',
        'frequency',
        'next_run_at',
        'last_run_at',
        'last_status',
    ];

    protected function casts(): array
    {
        return [
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }

    /** The first run after now, keeping the same time of day as before so runs don't drift. */
    public function nextRunAfterNow(): CarbonInterface
    {
        $hours = self::FREQUENCIES[$this->frequency] ?? 24;
        $next = ($this->next_run_at ?? now())->copy();

        while ($next->lte(now())) {
            $next = $next->addHours($hours);
        }

        return $next;
    }
}
