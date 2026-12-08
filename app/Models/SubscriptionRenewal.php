<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Database\Factories\SubscriptionRenewalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor's proof of paying for more months on the platform.
 *
 * It follows the patients' receipt flow: the doctor uploads, the admin looks
 * and approves, and approving is what moves the subscription end date.
 */
class SubscriptionRenewal extends Model
{
    /** @use HasFactory<SubscriptionRenewalFactory> */
    use HasFactory;

    protected $fillable = [
        'doctor_id',
        'months',
        'receipt_path',
        'method',
        'reference',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'extended_to',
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
            'months' => 'integer',
            'status' => PaymentStatus::class,
            'reviewed_at' => 'datetime',
            'extended_to' => 'datetime',
        ];
    }
}
