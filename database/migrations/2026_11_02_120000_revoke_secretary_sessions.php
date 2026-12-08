<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/*
 * The secretary role is switched off and no portal admits it any more, but a
 * token minted before that still opens the clinic routes. Signing every
 * secretary out closes that door; the accounts themselves are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        User::query()
            ->where('role', UserRole::Secretary)
            ->each(fn (User $secretary) => $secretary->revokeAllSessions());
    }

    public function down(): void
    {
        // Revoked tokens cannot be restored; a secretary simply signs in again.
    }
};
