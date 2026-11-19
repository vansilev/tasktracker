<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Task 480: a meeting item can be ticked «done» without creating a tracker task. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meeting_task_drafts', function (Blueprint $table) {
            $table->foreignId('done_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('done_at')->nullable()->after('done_by');
        });
    }

    public function down(): void
    {
        Schema::table('meeting_task_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('done_by');
            $table->dropColumn('done_at');
        });
    }
};
