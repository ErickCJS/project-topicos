<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            Schema::table('citizen_zone_assignments', function (Blueprint $table) {
                $table->unsignedBigInteger('active_citizen_id')
                    ->nullable()
                    ->virtualAs('IF(ended_at IS NULL, citizen_id, NULL)');

                $table->unique(
                    'active_citizen_id',
                    'citizen_zone_assignments_active_citizen_unique'
                );
            });

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX citizen_zone_assignments_active_citizen_unique
                 ON citizen_zone_assignments (citizen_id)
                 WHERE ended_at IS NULL'
            );

            return;
        }

        throw new RuntimeException(
            'Motor de base de datos no compatible.'
        );
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            Schema::table('citizen_zone_assignments', function (Blueprint $table) {
                $table->dropUnique(
                    'citizen_zone_assignments_active_citizen_unique'
                );
            });

            Schema::table('citizen_zone_assignments', function (Blueprint $table) {
                $table->dropColumn('active_citizen_id');
            });

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement(
                'DROP INDEX IF EXISTS citizen_zone_assignments_active_citizen_unique'
            );

            return;
        }

        throw new RuntimeException(
            'Motor de base de datos no compatible.'
        );
    }
};
