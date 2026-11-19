<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Task 456 template: a draft carries the expected result and a priority (6 by default, 9 when said to be urgent). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meeting_task_drafts', function (Blueprint $table) {
            $table->text('result')->nullable()->after('description');
            $table->unsignedTinyInteger('priority')->default(6)->after('result');
        });
    }

    public function down(): void
    {
        Schema::table('meeting_task_drafts', function (Blueprint $table) {
            $table->dropColumn(['result', 'priority']);
        });
    }
};
