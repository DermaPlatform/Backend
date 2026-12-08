<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the doctor was last told their subscription is running out, so the
     * reminder goes out once per end date rather than every day.
     */
    public function up(): void
    {
        Schema::table('doctor_profiles', function (Blueprint $table): void {
            $table->dateTime('renewal_reminded_at')->nullable()->after('subscription_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('doctor_profiles', function (Blueprint $table): void {
            $table->dropColumn('renewal_reminded_at');
        });
    }
};
