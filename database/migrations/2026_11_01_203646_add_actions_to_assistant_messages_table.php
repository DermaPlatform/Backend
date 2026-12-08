<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Buttons shown under an assistant reply, such as "pay now" after the
     * assistant booked an appointment. The front end renders them; the text
     * never carries links.
     */
    public function up(): void
    {
        Schema::table('assistant_messages', function (Blueprint $table): void {
            $table->json('actions')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_messages', function (Blueprint $table): void {
            $table->dropColumn('actions');
        });
    }
};
