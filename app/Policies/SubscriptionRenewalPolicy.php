<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SubscriptionRenewal;
use App\Models\User;

/**
 * A renewal is between one doctor and the platform. The secretary runs the
 * doctor's clinic, not the doctor's account with us, so stays out.
 */
class SubscriptionRenewalPolicy
{
    public function view(User $user, SubscriptionRenewal $renewal): bool
    {
        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Doctor => $user->id === $renewal->doctor_id,
            default => false,
        };
    }
}
