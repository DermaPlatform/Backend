<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The change the assistant last proposed and is waiting for the patient
     * to confirm. Booking, moving or cancelling only goes through when the
     * same change was proposed in an earlier turn.
     */
    public function up(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->json('pending_action')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->dropColumn('pending_action');
        });
    }
};
