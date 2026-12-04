<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_group_helpers')) {
            return;
        }

        Schema::create('staff_group_helpers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_group_id')->constrained('staff_groups')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['staff_group_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        // Preserve existing assignments if this table predates the migration.
        if (Schema::hasTable('staff_group_helpers') && ! DB::table('staff_group_helpers')->exists()) {
            Schema::drop('staff_group_helpers');
        }
    }
};
