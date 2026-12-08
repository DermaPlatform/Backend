<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reminders are sent once each, so the time each went out is kept on the
     * row. A patient's own reschedules are counted against a ceiling.
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->dateTime('reminded_day_before_at')->nullable()->after('refund_required');
            $table->dateTime('reminded_soon_at')->nullable()->after('reminded_day_before_at');
            $table->unsignedTinyInteger('reschedule_count')->default(0)->after('reminded_soon_at');

            $table->index(['status', 'start_at']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropIndex(['status', 'start_at']);
            $table->dropColumn(['reminded_day_before_at', 'reminded_soon_at', 'reschedule_count']);
        });
    }
};
