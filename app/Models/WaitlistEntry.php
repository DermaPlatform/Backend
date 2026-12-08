<?php

namespace App\Models;

use Database\Factories\WaitlistEntryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A patient waiting to hear that a slot opened with a doctor on a day.
 *
 * The date is the clinic's calendar date, not an instant: the patient asked
 * about "Sunday", whatever hours that covers.
 */
class WaitlistEntry extends Model
{
    /** @use HasFactory<WaitlistEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'doctor_id',
        'service_id',
        'date',
        'notified_at',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /**
     * Entries still waiting: not yet told, and for a day that has not passed.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('notified_at')
            ->whereDate('date', '>=', now(config('beauty.clinic_timezone'))->toDateString());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'notified_at' => 'datetime',
        ];
    }
}
