<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use Database\Factories\DoctorApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor asking to join the platform.
 *
 * Nothing is created until the admin approves. Approving opens the doctor
 * account and emails the doctor a link to choose their own password.
 */
class DoctorApplication extends Model
{
    /** @use HasFactory<DoctorApplicationFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'specialty',
        'clinic_name',
        'city',
        'message',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'doctor_id',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ApplicationStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }
}
