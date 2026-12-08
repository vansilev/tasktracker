<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 480 follow-up: a meeting can be deleted (softly, so it can be restored and the
 * import does not bring it back), and a meeting remembers the Fireflies copies of
 * itself recorded by another account, so they are not imported as new meetings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->json('twin_fireflies_ids')->nullable()->after('fireflies_id');
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropSoftDeletes();
            $table->dropColumn('twin_fireflies_ids');
        });
    }
};
