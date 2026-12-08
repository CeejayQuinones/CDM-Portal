<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks which announcements and enrollment openings already went to phones, so the scheduled
 * push:send-announcements command sends each one once. Everything already published or opened when
 * this runs is marked as sent: the first deploy must not push old announcements to every phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campus_notices', function (Blueprint $table): void {
            $table->timestamp('push_sent_at')->nullable()->after('published_at');
        });
        Schema::table('enrollment_periods', function (Blueprint $table): void {
            $table->timestamp('opening_push_sent_at')->nullable()->after('closes_at');
        });

        DB::table('campus_notices')->where('status', 'published')->update(['push_sent_at' => now()]);
        DB::table('enrollment_periods')->where('opens_at', '<=', now())->update(['opening_push_sent_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('campus_notices', fn (Blueprint $table) => $table->dropColumn('push_sent_at'));
        Schema::table('enrollment_periods', fn (Blueprint $table) => $table->dropColumn('opening_push_sent_at'));
    }
};
